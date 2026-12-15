<?php

namespace App\Providers;

use App\Services\HostAgentClient;
use App\Services\HostAgentReader;
use App\Services\LlamaRouterClient;
use App\Services\LlamaRouterReader;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(HostAgentReader::class, HostAgentClient::class);
        $this->app->bind(LlamaRouterReader::class, fn (): LlamaRouterClient => new LlamaRouterClient(
            (string) config('services.llama_router.url'),
            (float) config('services.llama_router.timeout', 2.0),
            (string) config('services.llama_router.vision_url', ''),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (['llm-request-export', 'journal-event-export', 'telemetry-history-export', 'admin-retention', 'telemetry-read'] as $limiterName) {
            RateLimiter::for($limiterName, static function (Request $request) use ($limiterName): Limit {
                $identity = $request->user()?->getAuthIdentifier();
                $identity ??= 'ip:'.$request->ip();

                $attempts = $limiterName === 'telemetry-read' ? 300 : 10;

                return Limit::perMinute($attempts)->by($limiterName.':'.$identity);
            });
        }
    }
}
