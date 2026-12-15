<?php

namespace Tests\Unit;

use App\Services\LlamaRouterClient;
use PHPUnit\Framework\TestCase;

class LlamaRouterClientTest extends TestCase
{
    public function test_it_parses_only_whitelisted_llama_metrics_without_labels_or_prompts(): void
    {
        $metrics = LlamaRouterClient::parseMetrics(<<<'METRICS'
# HELP llamacpp:prompt_tokens_total Prompt tokens.
llamacpp:prompt_tokens_total 321
llamacpp:prompt_tokens_cached_total{model="qwen3"} 18
llamacpp:tokens_predicted_total 77
llamacpp:prompt_seconds_total 1.25
llamacpp:unknown_metric 900
some_prompt_body{value="private"} 1
METRICS);

        self::assertSame(321, $metrics['prompt_tokens_total']);
        self::assertSame(18, $metrics['prompt_tokens_cached_total']);
        self::assertSame(77, $metrics['decode_tokens_total']);
        self::assertSame(1.25, $metrics['prompt_seconds_total']);
        self::assertNull($metrics['decode_seconds_total']);
        self::assertCount(7, $metrics);
        self::assertArrayNotHasKey('private', $metrics);
    }

    public function test_it_aggregates_only_numeric_counters_from_active_slots(): void
    {
        $metrics = LlamaRouterClient::parseActiveSlots([
            [
                'id' => 0, 'id_task' => 9123, 'is_processing' => true, 'n_ctx' => 131072,
                'n_prompt_tokens' => 9000, 'n_prompt_tokens_processed' => 8600,
                'n_prompt_tokens_cache' => 400,
                'next_token' => [['n_decoded' => 120, 'n_remain' => 3976]],
                'prompt' => 'PRIVATE PROMPT MUST NOT ESCAPE', 'params' => ['n_predict' => 4096, 'private' => 'value'],
            ],
            [
                'id' => 1, 'is_processing' => false, 'n_ctx' => 131072,
                'n_prompt_tokens' => 500, 'next_token' => [['n_decoded' => 300]],
            ],
        ]);

        self::assertSame(1, $metrics['active_slots']);
        self::assertSame(131072, $metrics['context_per_slot']);
        self::assertSame(9000, $metrics['active_prompt_tokens']);
        self::assertSame(8600, $metrics['active_prompt_tokens_processed']);
        self::assertSame(400, $metrics['active_prompt_tokens_cached']);
        self::assertSame(120, $metrics['active_decode_tokens']);
        self::assertSame(4096, $metrics['active_output_budget_tokens']);
        self::assertArrayNotHasKey('id_task', $metrics);
        self::assertArrayNotHasKey('prompt', $metrics);
    }

    public function test_active_slot_counters_are_null_when_a_busy_slot_omits_a_field(): void
    {
        $metrics = LlamaRouterClient::parseActiveSlots([
            ['is_processing' => true, 'n_ctx' => 8192, 'n_prompt_tokens' => 100, 'next_token' => [['n_remain' => -1]]],
        ]);

        self::assertSame(1, $metrics['active_slots']);
        self::assertSame(100, $metrics['active_prompt_tokens']);
        self::assertNull($metrics['active_prompt_tokens_processed']);
        self::assertNull($metrics['active_decode_tokens']);
        self::assertNull($metrics['active_output_budget_tokens']);
    }

    public function test_unbounded_generation_budget_is_not_reported_as_zero(): void
    {
        $metrics = LlamaRouterClient::parseActiveSlots([
            [
                'is_processing' => true,
                'params' => ['n_predict' => -1],
                'next_token' => [['n_decoded' => 8, 'n_remain' => -1]],
            ],
        ]);

        self::assertSame(8, $metrics['active_decode_tokens']);
        self::assertNull($metrics['active_output_budget_tokens']);
    }

    public function test_catalog_metadata_is_allowlisted_and_keeps_model_and_catalog_context_distinct(): void
    {
        $metadata = LlamaRouterClient::parseCatalogMetadata([
            'context_length' => 131072,
            'architecture' => ['input_modalities' => ['text', 'image', 'unknown'], 'output_modalities' => ['text']],
            'meta' => [
                'n_ctx_train' => 1048576, 'n_params' => 56376690560,
                'size' => 54131170816, 'ftype' => 'Q6_K',
                'general.architecture' => 'qwen2',
                'private_path' => '/secret/model.gguf', 'api_key' => 'secret',
            ],
            'status' => ['preset' => 'private launch configuration'],
        ]);

        self::assertSame(131072, $metadata['context_length_catalog']);
        self::assertSame(1048576, $metadata['native_context']);
        self::assertSame(56376690560, $metadata['parameter_count']);
        self::assertSame(54131170816, $metadata['model_size_bytes']);
        self::assertSame('Q6_K', $metadata['quantization']);
        self::assertSame('qwen2', $metadata['model_architecture']);
        self::assertSame(['text', 'image'], $metadata['input_modalities']);
        self::assertSame(['text'], $metadata['output_modalities']);
        self::assertSame('llama.cpp /v1/models meta', $metadata['metadata_source']);
        self::assertStringNotContainsString('secret', json_encode($metadata, JSON_THROW_ON_ERROR));

        $missing = LlamaRouterClient::parseCatalogMetadata(['id' => 'model-without-meta']);
        self::assertNull($missing['metadata_source']);
        self::assertNull($missing['native_context']);
        self::assertNull($missing['quantization']);
        self::assertSame([], $missing['input_modalities']);
    }

    public function test_vision_model_is_loaded_only_when_backend_health_and_real_slot_context_are_available(): void
    {
        self::assertSame('loaded', LlamaRouterClient::visionStatus(
            ['status' => 'ok'],
            [['id' => 0, 'is_processing' => false, 'n_ctx' => 8192]],
        ));
        self::assertSame('unknown', LlamaRouterClient::visionStatus(
            ['status' => 'degraded'],
            [['id' => 0, 'n_ctx' => 8192]],
        ));
        self::assertSame('unknown', LlamaRouterClient::visionStatus(
            ['status' => 'ok'],
            [['id' => 0, 'n_ctx' => 0]],
        ));
    }
}
