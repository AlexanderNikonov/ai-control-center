<?php

namespace App\Console\Commands;

use App\Models\SystemMetric;
use Illuminate\Console\Command;

class MetricsShowCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'metrics:show {--latest : Show only latest metrics} {--hours=24 : Hours of history}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Show system metrics';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if ($this->option('latest')) {
            $metrics = SystemMetric::latest()->first();
            if ($metrics) {
                $this->info('Latest System Metrics:');
                $this->line(json_encode($metrics, JSON_PRETTY_PRINT));
            } else {
                $this->warn('No metrics found.');
            }
        } else {
            $hours = $this->option('hours');
            $metrics = SystemMetric::where('created_at', '>=', now()->subHours($hours))
                ->orderBy('created_at', 'desc')
                ->get();

            if ($metrics->isEmpty()) {
                $this->warn('No metrics found for the last '.$hours.' hours.');

                return 0;
            }

            $this->info('System Metrics (Last '.$hours.' hours):');
            foreach ($metrics as $metric) {
                $this->line('- '.$metric->created_at->format('Y-m-d H:i:s').
                    ' | CPU: '.$metric->cpu_usage.'%'.
                    ' | Memory: '.round($metric->memory_used / 1024 / 1024, 2).'/'.
                    round($metric->memory_total / 1024 / 1024, 2).' MB'.
                    ' | Disk: '.round($metric->disk_used / 1024 / 1024, 2).'/'.
                    round($metric->disk_total / 1024 / 1024, 2).' MB'.
                    ' | Load: '.$metric->load_1.'/'.$metric->load_5.'/'.$metric->load_15);
            }
        }

        return 0;
    }
}
