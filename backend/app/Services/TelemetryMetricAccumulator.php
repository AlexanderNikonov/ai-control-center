<?php

namespace App\Services;

/** Mergeable statistics used by the telemetry rollup tiers. */
final class TelemetryMetricAccumulator
{
    public static function gauge(array &$metrics, string $name, mixed $raw): void
    {
        if (! is_numeric($raw)) {
            return;
        }

        $value = (float) $raw;
        $stat = $metrics[$name] ?? ['count' => 0, 'min' => $value, 'max' => $value, 'sum' => 0.0];
        $stat['count']++;
        $stat['min'] = min((float) $stat['min'], $value);
        $stat['max'] = max((float) $stat['max'], $value);
        $stat['sum'] = (float) $stat['sum'] + $value;
        $metrics[$name] = $stat;
    }

    /** Counters retain endpoints and reset-aware delta; they are never averaged. */
    public static function counter(array &$metrics, string $name, mixed $raw): void
    {
        if (! is_numeric($raw)) {
            return;
        }

        $value = (float) $raw;
        if (! isset($metrics[$name])) {
            $metrics[$name] = ['count' => 1, 'first' => $value, 'last' => $value, 'delta' => 0.0, 'resets' => 0];

            return;
        }

        $stat = $metrics[$name];
        if ($value >= (float) $stat['last']) {
            $stat['delta'] += $value - (float) $stat['last'];
        } else {
            $stat['resets']++;
        }
        $stat['count']++;
        $stat['last'] = $value;
        $metrics[$name] = $stat;
    }

    /** Merge a lower-tier rollup while preserving weighted averages and counter deltas. */
    public static function merge(array &$target, array $incoming): void
    {
        foreach ($incoming as $name => $stat) {
            if (! is_array($stat) || ! isset($stat['count'])) {
                continue;
            }
            if (array_key_exists('sum', $stat)) {
                if (! isset($target[$name])) {
                    $target[$name] = $stat;

                    continue;
                }
                $current = $target[$name];
                $current['count'] += (int) $stat['count'];
                $current['sum'] += (float) $stat['sum'];
                $current['min'] = min((float) $current['min'], (float) $stat['min']);
                $current['max'] = max((float) $current['max'], (float) $stat['max']);
                $target[$name] = $current;

                continue;
            }
            if (! array_key_exists('first', $stat) || ! array_key_exists('last', $stat)) {
                continue;
            }
            if (! isset($target[$name])) {
                $target[$name] = $stat;

                continue;
            }

            $current = $target[$name];
            $bridge = (float) $stat['first'] - (float) $current['last'];
            if ($bridge >= 0) {
                $current['delta'] += $bridge;
            } else {
                $current['resets']++;
            }
            $current['delta'] += (float) $stat['delta'];
            $current['count'] += (int) $stat['count'];
            $current['last'] = (float) $stat['last'];
            $current['resets'] += (int) ($stat['resets'] ?? 0);
            $target[$name] = $current;
        }
    }
}
