<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/** A bounded JSONL write-ahead queue on the persistent application volume. */
final class TelemetrySpool
{
    public function __construct(
        private readonly string $directory,
        private readonly int $maxBytes = 16_777_216,
    ) {
        if ($maxBytes < 4096) {
            throw new RuntimeException('Telemetry spool limit must be at least 4096 bytes.');
        }

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Telemetry spool directory could not be created.');
        }
    }

    public function serverId(): string
    {
        $path = $this->directory.'/server-id';
        $lock = fopen($this->directory.'/server-id.lock', 'c');
        if (! is_resource($lock) || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Telemetry server identity lock is unavailable.');
        }

        try {
            $existing = is_file($path) ? trim((string) file_get_contents($path)) : '';
            if (preg_match('/^[0-9a-f-]{36}$/i', $existing) === 1) {
                return strtolower($existing);
            }

            $id = (string) Str::uuid();
            $this->atomicWrite($path, $id."\n");

            return $id;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Return the number of individual measurements dropped to enforce the cap. */
    public function append(array $record): int
    {
        if (! $this->hasValidSampledAt($record['sampled_at'] ?? null)) {
            return $this->measurementCount($record);
        }

        $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        $path = $this->queuePath();
        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        if (strlen($line) > $this->maxBytes) {
            return $this->measurementCount($record);
        }

        if (strlen($existing) + strlen($line) <= $this->maxBytes) {
            $handle = fopen($path, 'ab');
            if (! is_resource($handle)) {
                throw new RuntimeException('Telemetry spool file could not be opened.');
            }
            try {
                if (! flock($handle, LOCK_EX) || fwrite($handle, $line) !== strlen($line)) {
                    throw new RuntimeException('Telemetry spool append failed.');
                }
                fflush($handle);
                if (function_exists('fsync')) {
                    fsync($handle);
                }
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            @chmod($path, 0600);

            return 0;
        }

        $lines = $existing === '' ? [] : explode("\n", rtrim($existing, "\n"));
        $dropped = 0;
        $keptBytes = strlen($line);
        $kept = [];
        for ($index = count($lines) - 1; $index >= 0; $index--) {
            $candidate = $lines[$index]."\n";
            if ($keptBytes + strlen($candidate) > $this->maxBytes) {
                try {
                    $decoded = json_decode($lines[$index], true, 64, JSON_THROW_ON_ERROR);
                    $dropped += is_array($decoded) ? $this->measurementCount($decoded) : 1;
                } catch (JsonException) {
                    $dropped++;
                }

                continue;
            }
            array_unshift($kept, $candidate);
            $keptBytes += strlen($candidate);
        }
        $this->atomicWrite($path, implode('', $kept).$line);

        return $dropped;
    }

    /** @return array{records: list<array>, consumed_bytes: int, invalid_records: int} */
    public function readBatch(int $limit): array
    {
        $path = $this->queuePath();
        if (! is_file($path) || $limit < 1) {
            return ['records' => [], 'consumed_bytes' => 0, 'invalid_records' => 0];
        }

        $handle = fopen($path, 'rb');
        if (! is_resource($handle)) {
            throw new RuntimeException('Telemetry spool file could not be read.');
        }
        $records = [];
        $consumed = 0;
        $invalid = 0;
        try {
            while (count($records) + $invalid < $limit && ($line = fgets($handle)) !== false) {
                $consumed += strlen($line);
                try {
                    $decoded = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                    if (! is_array($decoded) || ! isset($decoded['type'], $decoded['server_id'])
                        || ! $this->hasValidSampledAt($decoded['sampled_at'] ?? null)) {
                        $invalid++;

                        continue;
                    }
                    $records[] = $decoded;
                } catch (JsonException) {
                    $invalid++;
                }
            }
        } finally {
            fclose($handle);
        }

        return ['records' => $records, 'consumed_bytes' => $consumed, 'invalid_records' => $invalid];
    }

    public function acknowledge(int $consumedBytes): void
    {
        if ($consumedBytes <= 0 || ! is_file($this->queuePath())) {
            return;
        }

        $contents = (string) file_get_contents($this->queuePath());
        $this->atomicWrite($this->queuePath(), substr($contents, $consumedBytes));
    }

    /** @return array{queued_snapshots: int, queued_bytes: int} */
    public function stats(): array
    {
        $path = $this->queuePath();
        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        return [
            'queued_snapshots' => $contents === '' ? 0 : substr_count($contents, "\n"),
            'queued_bytes' => strlen($contents),
        ];
    }

    public function status(): array
    {
        $path = $this->directory.'/status.json';
        if (! is_file($path)) {
            return [];
        }
        try {
            $status = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);

            return is_array($status) ? $status : [];
        } catch (JsonException) {
            return [];
        }
    }

    public function updateStatus(array $changes): array
    {
        $status = array_merge($this->status(), $changes);
        $this->atomicWrite($this->directory.'/status.json', json_encode($status, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n");

        return $status;
    }

    private function queuePath(): string
    {
        return $this->directory.'/queue.jsonl';
    }

    private function measurementCount(array $record): int
    {
        $type = $record['type'] ?? null;
        $data = $record['data'] ?? null;

        return match ($type) {
            'gpus', 'services', 'gpu_processes' => is_array($data) ? max(1, count($data)) : 1,
            'journal' => is_array($data) && is_array($data['entries'] ?? null) ? max(1, count($data['entries'])) : 1,
            default => 1,
        };
    }

    private function hasValidSampledAt(mixed $value): bool
    {
        if (! is_string($value) || $value === '' || strlen($value) > 40) {
            return false;
        }

        $formats = [
            '!Y-m-d H:i:s.u',
            '!Y-m-d H:i:s',
            '!Y-m-d\\TH:i:s.u\\Z',
            '!Y-m-d\\TH:i:s\\Z',
        ];
        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                && $date->format(substr($format, 1)) === $value) {
                return true;
            }
        }

        return false;
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $temporary = tempnam($this->directory, '.telemetry-');
        if ($temporary === false) {
            throw new RuntimeException('Temporary telemetry file could not be created.');
        }
        try {
            $handle = fopen($temporary, 'wb');
            if (! is_resource($handle)) {
                throw new RuntimeException('Temporary telemetry file could not be opened.');
            }
            try {
                if (fwrite($handle, $contents) !== strlen($contents)) {
                    throw new RuntimeException('Temporary telemetry file write failed.');
                }
                fflush($handle);
                if (function_exists('fsync')) {
                    fsync($handle);
                }
            } finally {
                fclose($handle);
            }
            chmod($temporary, 0600);
            if (! rename($temporary, $path)) {
                throw new RuntimeException('Telemetry queue update could not be committed.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
