<?php

namespace App\Console\Commands;

use App\Services\LlamaRouterReader;
use Illuminate\Console\Command;
use Throwable;

class CheckLlamaCompatibility extends Command
{
    protected $signature = 'control-center:check-llama {--require-model : Fail if the router has no configured model entries}';

    protected $description = 'Check the configured llama.cpp API using read-only requests';

    public function handle(LlamaRouterReader $router): int
    {
        try {
            $models = $router->snapshot();
        } catch (Throwable) {
            $this->error('llama.cpp API check failed. Verify LLAMA_ROUTER_URL and access from the application container.');

            return self::FAILURE;
        }

        if ($this->option('require-model') && $models === []) {
            $this->error('llama.cpp API responded, but its model catalog is empty. Configure at least one model in the router.');

            return self::FAILURE;
        }

        $loaded = count(array_filter($models, static fn (array $model): bool => ($model['status'] ?? null) === 'loaded'));
        $this->info('llama.cpp API is compatible from the application container.');
        $this->line('Catalog entries: '.count($models).'; currently loaded: '.$loaded.'. Model names and response bodies were not printed.');

        return self::SUCCESS;
    }
}
