<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class JournalEventController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $allowedUnits = (array) config('telemetry.journal_units', []);
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'severity' => ['nullable', 'in:warning,error,critical'],
            'unit' => ['nullable', 'string', 'max:160', 'in:'.implode(',', $allowedUnits)],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : CarbonImmutable::now('UTC');
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : $to->subDay();
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        $query = DB::table('journal_events')->where('server_id', $server?->id ?? '')->whereBetween('occurred_at', [
            $from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u'),
        ]);
        if (isset($validated['severity'])) {
            $query->where('severity', $validated['severity']);
        }
        if (isset($validated['unit'])) {
            $query->where('source_unit', $validated['unit']);
        }
        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.trim($validated['q']).'%';
            $query->where(static function ($builder) use ($term): void {
                $builder->where('source_unit', 'like', $term)
                    ->orWhere('event_code', 'like', $term)
                    ->orWhere('message_id', 'like', $term);
            });
        }
        $rows = $query->orderByDesc('occurred_at')->limit((int) ($validated['limit'] ?? 200))->get([
            'occurred_at', 'observed_at', 'source_unit', 'priority', 'severity', 'event_code', 'message_id', 'errno',
        ]);
        $events = $rows->map(fn (object $row): array => $this->normalizeEvent($row))->all();

        return response()->json([
            'success' => true,
            'data' => $events,
            'meta' => [
                'from_utc' => $from->toIso8601String(),
                'to_utc' => $to->toIso8601String(),
                'count' => count($events),
                'search' => $validated['q'] ?? null,
                'search_fields' => ['source_unit', 'event_code', 'message_id'],
                'source' => 'systemd-journal, нормализованные журналы контейнеров и события ядра',
                'message_payload_included' => false,
                'coverage' => 'Сохраняются только warning/error/critical метаданные из фиксированного списка служб и девяти контейнеров; исходный текст не хранится.',
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $allowedUnits = (array) config('telemetry.journal_units', []);
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'severity' => ['nullable', 'in:warning,error,critical'],
            'unit' => ['nullable', 'string', 'max:160', 'in:'.implode(',', $allowedUnits)],
            'q' => ['nullable', 'string', 'max:100'],
            'format' => ['required', 'in:csv,json'],
        ]);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : CarbonImmutable::now('UTC');
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : $to->subDay();
        $serverId = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->value('id');
        $query = DB::table('journal_events')->where('server_id', $serverId ?? '')->whereBetween('occurred_at', [
            $from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u'),
        ]);
        if (isset($validated['severity'])) {
            $query->where('severity', $validated['severity']);
        }
        if (isset($validated['unit'])) {
            $query->where('source_unit', $validated['unit']);
        }
        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.trim($validated['q']).'%';
            $query->where(static function ($builder) use ($term): void {
                $builder->where('source_unit', 'like', $term)
                    ->orWhere('event_code', 'like', $term)
                    ->orWhere('message_id', 'like', $term);
            });
        }
        $query->select([
            'id', 'occurred_at', 'observed_at', 'source_unit', 'priority', 'severity', 'event_code', 'message_id', 'errno',
        ])->orderBy('id');
        $format = $validated['format'];
        $filename = 'journal-events-'.$from->format('Ymd-His').'-'.$to->format('Ymd-His').'.'.$format;

        return response()->streamDownload(function () use ($query, $format): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                return;
            }
            $columns = ['occurred_at', 'observed_at', 'source_unit', 'priority', 'severity', 'event_code', 'message', 'message_id', 'errno'];
            if ($format === 'csv') {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, $columns, ';', '"', '\\');
                $query->chunkById(500, function ($rows) use ($output): void {
                    foreach ($rows as $row) {
                        fputcsv($output, array_map($this->safeCsvCell(...), array_values($this->normalizeEvent($row))), ';', '"', '\\');
                    }
                });
            } else {
                fwrite($output, '[');
                $first = true;
                $query->chunkById(500, function ($rows) use ($output, &$first): void {
                    foreach ($rows as $row) {
                        if (! $first) {
                            fwrite($output, ',');
                        }
                        fwrite($output, json_encode($this->normalizeEvent($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                        $first = false;
                    }
                });
                fwrite($output, ']');
            }
            fclose($output);
        }, $filename, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, int|string|null> */
    private function normalizeEvent(object $row): array
    {
        $priority = (int) $row->priority;
        $label = match ($priority) {
            0 => 'emergency', 1 => 'alert', 2 => 'critical', 3 => 'error', 4 => 'warning', default => 'unknown',
        };
        $message = "Журнал зарегистрировал уровень {$label} (priority {$priority}). Содержимое записи не сохраняется.";
        if (str_starts_with((string) $row->source_unit, 'docker:')) {
            $container = substr((string) $row->source_unit, 7);
            if (preg_match('/\A[a-zA-Z0-9_.-]{1,120}\z/', $container)) {
                $kind = match ($row->event_code) {
                    'container.critical' => 'критическую ошибку',
                    'container.error' => 'ошибку',
                    'container.warning' => 'предупреждение',
                    default => 'событие повышенной важности',
                };
                $message = "Контейнер {$container} сообщил {$kind}; исходная строка удалена после классификации.";
            }
        } elseif ($row->source_unit === 'kernel' && preg_match('/\Anvidia\.xid\.(\d{1,3})@([0-9a-f:.]+)\z/', (string) $row->event_code, $match)) {
            $message = "Обнаружено событие NVIDIA Xid {$match[1]} на PCI BDF {$match[2]}. Исходный текст ядра не сохраняется.";
        } elseif ($row->source_unit === 'kernel' && preg_match('/\Apcie\.aer\.([a-z-]+)@([0-9a-f:.]+)\z/', (string) $row->event_code, $match)) {
            $message = "Обнаружено PCIe AER ({$match[1]}) на сообщённом BDF {$match[2]}. Исходный текст ядра не сохраняется.";
        } elseif ($row->source_unit === 'kernel' && $row->event_code === 'kernel.oom_kill') {
            $message = 'Ядро зарегистрировало завершение процесса OOM Killer. Исходный текст ядра не сохраняется.';
        }

        return [
            'occurred_at' => CarbonImmutable::parse($row->occurred_at, 'UTC')->toIso8601String(),
            'observed_at' => CarbonImmutable::parse($row->observed_at, 'UTC')->toIso8601String(),
            'source_unit' => $row->source_unit,
            'priority' => $priority,
            'severity' => $row->severity,
            'event_code' => $row->event_code,
            'message' => $message,
            'message_id' => $row->message_id,
            'errno' => $row->errno === null ? null : (int) $row->errno,
        ];
    }

    private function safeCsvCell(int|string|null $value): int|string|null
    {
        return is_string($value) && preg_match('/\A[\x00-\x20]*[=+@-]/u', $value) === 1 ? "'".$value : $value;
    }
}
