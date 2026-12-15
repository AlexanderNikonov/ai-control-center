<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class AlertEvaluatorLoggingTest extends TestCase
{
    public function test_evaluator_logs_only_exception_class_and_not_exception_text(): void
    {
        DB::shouldReceive('table')->once()
            ->andThrow(new RuntimeException('Authorization: Bearer secret-user-prompt'));
        Log::shouldReceive('error')->once()->with('Alert evaluator failed.', [
            'exception_class' => RuntimeException::class,
        ]);

        self::assertSame(1, Artisan::call('alerts:evaluate', ['--once' => true]));
        self::assertStringNotContainsString('secret-user-prompt', Artisan::output());
        self::assertStringNotContainsString('Authorization: Bearer', Artisan::output());
    }
}
