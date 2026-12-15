<?php

namespace App\Services;

use RuntimeException;

class LlamaRouterClient implements LlamaRouterReader
{
    private const SAFE_ARGUMENTS = [
        '--model', '--alias', '--port', '--ctx-size', '--n-predict', '--predict', '--batch-size', '--ubatch-size',
        '--parallel', '--device', '--tensor-split', '--split-mode', '--cache-type-k', '--cache-type-v',
        '--temperature', '--top-p', '--top-k', '--min-p', '--reasoning-budget', '--chat-template-kwargs',
    ];

    private const METRICS = [
        'llamacpp:requests_processing' => 'requests_processing',
        'llamacpp:requests_deferred' => 'requests_deferred',
        'llamacpp:prompt_tokens_total' => 'prompt_tokens_total',
        'llamacpp:prompt_tokens_cached_total' => 'prompt_tokens_cached_total',
        'llamacpp:prompt_seconds_total' => 'prompt_seconds_total',
        'llamacpp:tokens_predicted_total' => 'decode_tokens_total',
        'llamacpp:tokens_predicted_seconds_total' => 'decode_seconds_total',
    ];

    public function __construct(
        private readonly string $baseUrl,
        private readonly float $timeout = 2.0,
        private readonly ?string $visionBaseUrl = null,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function snapshot(): array
    {
        $catalog = $this->getJson('/v1/models');
        $rows = $catalog['data'] ?? null;
        if (! is_array($rows)) {
            throw new RuntimeException('router_catalog_invalid');
        }

        $models = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null)) {
                continue;
            }
            $modelId = trim($row['id']);
            if ($modelId === '' || strlen($modelId) > 191 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $modelId)) {
                continue;
            }
            $statusObject = is_array($row['status'] ?? null) ? $row['status'] : [];
            $sourceState = strtolower((string) ($statusObject['value'] ?? 'unknown'));
            $status = match ($sourceState) {
                'loaded', 'ready' => 'loaded',
                'loading', 'starting' => 'loading',
                'unloading', 'stopping' => 'unloading',
                'queued', 'waiting' => 'queued',
                'error', 'failed' => 'load_error',
                'unloaded', 'stopped' => 'unloaded',
                default => 'unknown',
            };
            $arguments = $this->safeArguments($statusObject['args'] ?? []);
            $config = $this->configuration($arguments);
            $catalogMetadata = self::parseCatalogMetadata($row);
            $runtime = [
                'active_slots' => null,
                'context_per_slot' => null,
                'active_prompt_tokens' => null,
                'active_prompt_tokens_processed' => null,
                'active_prompt_tokens_cached' => null,
                'active_decode_tokens' => null,
                'active_output_budget_tokens' => null,
                'prompt_tokens_total' => null,
                'prompt_tokens_cached_total' => null,
                'decode_tokens_total' => null,
                'requests_processing' => null,
                'requests_deferred' => null,
                'prompt_seconds_total' => null,
                'decode_seconds_total' => null,
            ];

            if ($status === 'loaded') {
                $runtime = array_merge($runtime, $this->loadedRuntime($modelId));
            }

            $models[] = [
                'model_id' => $modelId,
                'display_name' => substr((string) ($row['name'] ?? $modelId), 0, 191),
                'status' => $status,
                'source_state' => substr($sourceState, 0, 48),
                'configuration' => $config,
                'catalog_metadata' => $catalogMetadata,
                'sample' => $runtime,
            ];
        }

        if ($this->visionBaseUrl !== null && $this->visionBaseUrl !== '') {
            try {
                $visionCatalog = $this->getJsonFrom($this->visionBaseUrl, '/v1/models');
                $visionRows = $visionCatalog['data'] ?? null;
                if (is_array($visionRows)) {
                    foreach ($visionRows as $row) {
                        if (! is_array($row) || ! is_string($row['id'] ?? null)) {
                            continue;
                        }
                        $modelId = trim($row['id']);
                        if ($modelId === '' || strlen($modelId) > 191 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $modelId)) {
                            continue;
                        }
                        $slots = $this->getJsonFrom($this->visionBaseUrl, '/slots?model='.rawurlencode($modelId).'&autoload=false');
                        $health = $this->getJsonFrom($this->visionBaseUrl, '/health');
                        $status = self::visionStatus($health, $slots);
                        $runtime = array_merge(self::emptyRuntime(), self::parseActiveSlots($slots));
                        $models[] = [
                            'model_id' => $modelId,
                            'display_name' => substr((string) ($row['name'] ?? $modelId), 0, 191),
                            'status' => $status,
                            'source_state' => $status === 'loaded' ? 'ready' : 'unknown',
                            'configuration' => $this->configuration([]),
                            'catalog_metadata' => self::parseCatalogMetadata($row),
                            'sample' => $runtime,
                        ];
                    }
                }
            } catch (\Throwable) {
                // Vision is an independent optional source; its outage must not hide text-model telemetry.
            }
        }

        return $models;
    }

    public static function visionStatus(array $health, array $slotRows): string
    {
        if (! in_array($health['status'] ?? null, ['ok', 'healthy'], true)) {
            return 'unknown';
        }

        foreach ($slotRows as $slot) {
            if (is_array($slot) && self::nonNegativeInteger($slot['n_ctx'] ?? null) > 0) {
                return 'loaded';
            }
        }

        return 'unknown';
    }

    /** @return array<string, int|null> */
    private static function emptyRuntime(): array
    {
        return [
            'active_slots' => null, 'context_per_slot' => null,
            'active_prompt_tokens' => null, 'active_prompt_tokens_processed' => null,
            'active_prompt_tokens_cached' => null, 'active_decode_tokens' => null,
            'active_output_budget_tokens' => null, 'prompt_tokens_total' => null,
            'prompt_tokens_cached_total' => null, 'decode_tokens_total' => null,
            'requests_processing' => null, 'requests_deferred' => null,
            'prompt_seconds_total' => null, 'decode_seconds_total' => null,
        ];
    }

    /** @return array<string, int|float|null> */
    public static function parseMetrics(string $body): array
    {
        $values = [];
        foreach (self::METRICS as $name => $key) {
            $values[$key] = null;
        }
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (! preg_match('/^(llamacpp:[a-zA-Z0-9_:]+)(?:\{[^}]*\})?\s+([-+]?(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?)\s*$/', trim($line), $match)) {
                continue;
            }
            $key = self::METRICS[$match[1]] ?? null;
            if ($key === null) {
                continue;
            }
            $values[$key] = in_array($key, ['prompt_seconds_total', 'decode_seconds_total'], true)
                ? (float) $match[2]
                : max(0, (int) $match[2]);
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function loadedRuntime(string $modelId): array
    {
        $query = '?model='.rawurlencode($modelId).'&autoload=false';
        $slots = $this->getJson('/slots'.$query);
        $slotRows = is_array($slots) ? $slots : [];
        $slotMetrics = self::parseActiveSlots($slotRows);
        $metrics = self::parseMetrics($this->getText('/metrics'.$query));

        return array_merge($metrics, $slotMetrics);
    }

    /** @return array<string, int|null> */
    public static function parseActiveSlots(array $slotRows): array
    {
        $values = array_fill_keys([
            'active_prompt_tokens', 'active_prompt_tokens_processed', 'active_prompt_tokens_cached',
            'active_decode_tokens', 'active_output_budget_tokens',
        ], 0);
        $complete = array_fill_keys(array_keys($values), true);
        $contexts = [];
        $active = 0;

        foreach ($slotRows as $slot) {
            if (! is_array($slot)) {
                continue;
            }
            $context = self::nonNegativeInteger($slot['n_ctx'] ?? null);
            if ($context !== null && $context > 0) {
                $contexts[] = $context;
            }
            if (($slot['is_processing'] ?? false) !== true) {
                continue;
            }
            $active++;
            $nextTokenRows = is_array($slot['next_token'] ?? null) ? $slot['next_token'] : [];
            $nextToken = is_array($nextTokenRows[0] ?? null) ? $nextTokenRows[0] : [];
            $params = is_array($slot['params'] ?? null) ? $slot['params'] : [];
            $decoded = $slot['n_decoded'] ?? $nextToken['n_decoded'] ?? null;
            $budget = $slot['max_tokens'] ?? $params['n_predict'] ?? null;
            if ($budget === null) {
                $remaining = self::nonNegativeInteger($nextToken['n_remain'] ?? null);
                $decodedCount = self::nonNegativeInteger($decoded);
                $budget = $remaining !== null && $decodedCount !== null && $remaining <= PHP_INT_MAX - $decodedCount
                    ? $remaining + $decodedCount
                    : null;
            }
            $slotValues = [
                'active_prompt_tokens' => $slot['n_prompt_tokens'] ?? null,
                'active_prompt_tokens_processed' => $slot['n_prompt_tokens_processed'] ?? null,
                'active_prompt_tokens_cached' => $slot['n_prompt_tokens_cache'] ?? null,
                'active_decode_tokens' => $decoded,
                'active_output_budget_tokens' => $budget,
            ];
            foreach ($values as $target => $total) {
                $value = self::nonNegativeInteger($slotValues[$target] ?? null);
                if ($value === null || $value > PHP_INT_MAX - $values[$target]) {
                    $complete[$target] = false;

                    continue;
                }
                $values[$target] += $value;
            }
        }

        foreach ($values as $key => $value) {
            $values[$key] = $active === 0 ? 0 : ($complete[$key] ? $value : null);
        }

        return array_merge([
            'active_slots' => $active,
            'context_per_slot' => $contexts === [] ? null : min($contexts),
        ], $values);
    }

    private static function nonNegativeInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $filtered = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

            return $filtered === false ? null : $filtered;
        }
        if (is_float($value) && is_finite($value) && $value >= 0 && floor($value) === $value && $value <= PHP_INT_MAX) {
            return (int) $value;
        }

        return null;
    }

    /** @return array<string, string> */
    private function safeArguments(mixed $args): array
    {
        if (! is_array($args)) {
            return [];
        }
        $result = [];
        for ($i = 0; $i < count($args); $i++) {
            $key = is_string($args[$i] ?? null) ? $args[$i] : '';
            if (! in_array($key, self::SAFE_ARGUMENTS, true)) {
                continue;
            }
            $value = $args[$i + 1] ?? null;
            if (! is_scalar($value)) {
                continue;
            }
            $result[$key] = substr((string) $value, 0, 512);
            $i++;
        }

        return $result;
    }

    /** @param array<string, string> $args @return array<string, mixed> */
    private function configuration(array $args): array
    {
        $template = json_decode($args['--chat-template-kwargs'] ?? '', true);
        $reasoningEffort = is_array($template) ? ($template['reasoning_effort'] ?? null) : null;
        $deviceList = isset($args['--device']) ? array_values(array_filter(explode(',', $args['--device']))) : [];
        $tensorSplit = isset($args['--tensor-split'])
            ? array_map('floatval', array_filter(explode(',', $args['--tensor-split']), 'is_numeric'))
            : [];

        return [
            'model_path' => $args['--model'] ?? null,
            'port' => $this->boundedInt($args['--port'] ?? null, 1, 65535),
            'context_configured' => $this->boundedInt($args['--ctx-size'] ?? null, 1, 2_147_483_647),
            'max_output_configured' => $this->boundedInt($args['--n-predict'] ?? $args['--predict'] ?? null, 1, 2_147_483_647),
            'batch_size' => $this->boundedInt($args['--batch-size'] ?? null, 1, 1_000_000),
            'ubatch_size' => $this->boundedInt($args['--ubatch-size'] ?? null, 1, 1_000_000),
            'parallel_slots' => $this->boundedInt($args['--parallel'] ?? null, 1, 65535),
            'cache_type_k' => $args['--cache-type-k'] ?? null,
            'cache_type_v' => $args['--cache-type-v'] ?? null,
            'devices' => $deviceList,
            'tensor_split' => $tensorSplit,
            'split_mode' => $args['--split-mode'] ?? null,
            'temperature' => $args['--temperature'] ?? null,
            'top_p' => $args['--top-p'] ?? null,
            'top_k' => $args['--top-k'] ?? null,
            'min_p' => $args['--min-p'] ?? null,
            'reasoning_effort' => in_array($reasoningEffort, ['low', 'medium', 'high'], true) ? $reasoningEffort : null,
            'reasoning_budget' => $this->boundedInt($args['--reasoning-budget'] ?? null, 0, 2_147_483_647),
        ];
    }

    /**
     * Read only the documented, scalar GGUF metadata fields exposed by the
     * model catalog. These values are optional and are never inferred from IDs.
     *
     * @return array<string, int|string|array|null>
     */
    public static function parseCatalogMetadata(array $row): array
    {
        $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
        $architecture = is_array($row['architecture'] ?? null) ? $row['architecture'] : [];
        $architectureName = $meta['general.architecture'] ?? $meta['architecture'] ?? null;
        $modalities = static function (mixed $value): array {
            if (! is_array($value)) {
                return [];
            }

            return array_values(array_unique(array_filter(
                $value,
                static fn ($item): bool => is_string($item) && in_array($item, ['text', 'image', 'audio', 'video'], true),
            )));
        };

        return [
            'metadata_source' => $meta === [] ? null : 'llama.cpp /v1/models meta',
            'model_architecture' => is_string($architectureName) && preg_match('/^[A-Za-z0-9._+-]{1,48}$/', $architectureName) === 1
                ? $architectureName : null,
            'input_modalities' => $modalities($architecture['input_modalities'] ?? null),
            'output_modalities' => $modalities($architecture['output_modalities'] ?? null),
            'context_length_catalog' => self::nonNegativeInteger($row['context_length'] ?? null),
            'native_context' => self::nonNegativeInteger($meta['n_ctx_train'] ?? null),
            'parameter_count' => self::nonNegativeInteger($meta['n_params'] ?? null),
            'model_size_bytes' => self::nonNegativeInteger($meta['size'] ?? null),
            'quantization' => is_string($meta['ftype'] ?? null) && preg_match('/^[A-Za-z0-9._+-]{1,48}$/', $meta['ftype']) === 1
                ? $meta['ftype'] : null,
        ];
    }

    private function boundedInt(?string $value, int $min, int $max): ?int
    {
        if ($value === null || ! ctype_digit($value)) {
            return null;
        }
        $number = (int) $value;

        return $number >= $min && $number <= $max ? $number : null;
    }

    private function getJson(string $path): array
    {
        return $this->getJsonFrom($this->baseUrl, $path);
    }

    private function getJsonFrom(string $baseUrl, string $path): array
    {
        $data = json_decode($this->getTextFrom($baseUrl, $path), true);
        if (! is_array($data)) {
            throw new RuntimeException('router_json_invalid');
        }

        return $data;
    }

    private function getText(string $path): string
    {
        return $this->getTextFrom($this->baseUrl, $path);
    }

    private function getTextFrom(string $baseUrl, string $path): string
    {
        $url = rtrim($baseUrl, '/').$path;
        $context = stream_context_create(['http' => [
            'method' => 'GET', 'timeout' => $this->timeout, 'ignore_errors' => true,
            'header' => "Accept: application/json, text/plain\r\nConnection: close\r\n",
        ]]);
        $body = @file_get_contents($url, false, $context);
        $statusLine = $http_response_header[0] ?? '';
        if ($body === false || ! preg_match('/\s200\s/', $statusLine)) {
            throw new RuntimeException('router_http_unavailable');
        }

        return $body;
    }
}
