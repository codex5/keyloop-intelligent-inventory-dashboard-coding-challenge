<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;

/**
 * Prometheus counters and histograms.
 *
 * Each series is one field of a hash ("name{label="value"}" => number). With the redis
 * store every API replica and PHP-FPM worker adds to the same hash, so one scrape gives
 * totals for the whole service. The memory store keeps them in the PHP process.
 */
class Metrics
{
    /** Latency buckets in seconds. */
    public const BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5];

    private const HELP = [
        'http_requests_total' => ['counter', 'HTTP requests by method, route template and status'],
        'http_request_duration_seconds' => ['histogram', 'HTTP request latency in seconds'],
        'auth_logins_total' => ['counter', 'Login attempts by result'],
        'inventory_actions_logged_total' => ['counter', 'Actions logged on aging vehicles, by status'],
        'dms_import_runs_total' => ['counter', 'DMS stock import runs by result'],
        'dms_vehicles_imported_total' => ['counter', 'Vehicles written by the DMS import, by change'],
    ];

    /** @var array<string, float> */
    private array $memory = [];

    public function __construct(private readonly string $store, private readonly string $redisKey) {}

    public function increment(string $name, array $labels = [], float $by = 1): void
    {
        $this->add(self::series($name, $labels), $by);
    }

    public function observe(string $name, array $labels, float $seconds): void
    {
        foreach (self::BUCKETS as $le) {
            if ($seconds <= $le) {
                $this->add(self::series($name.'_bucket', $labels + ['le' => (string) $le]), 1);
            }
        }
        $this->add(self::series($name.'_bucket', $labels + ['le' => '+Inf']), 1);
        $this->add(self::series($name.'_sum', $labels), $seconds);
        $this->add(self::series($name.'_count', $labels), 1);
    }

    /** @return array<string, float> */
    public function all(): array
    {
        if ($this->store === 'redis') {
            return array_map('floatval', Redis::hgetall($this->redisKey) ?: []);
        }

        return $this->memory;
    }

    /**
     * Prometheus text format: the stored series, plus gauges computed at scrape time.
     *
     * @param  array<string, array{0: string, 1: array<string, float>}>  $gauges  name => [help, series => value]
     */
    public function render(array $gauges = []): string
    {
        $byMetric = [];
        foreach ($this->all() as $series => $value) {
            $base = preg_replace('/(_bucket|_sum|_count)$/', '', strstr($series, '{', true) ?: $series);
            $byMetric[$base][$series] = $value;
        }
        ksort($byMetric);

        $out = [];
        foreach ($byMetric as $name => $series) {
            [$type, $help] = self::HELP[$name] ?? ['untyped', $name];
            $out[] = "# HELP {$name} {$help}";
            $out[] = "# TYPE {$name} {$type}";
            ksort($series);
            foreach ($series as $s => $v) {
                $out[] = $s.' '.self::number($v);
            }
        }
        foreach ($gauges as $name => [$help, $series]) {
            $out[] = "# HELP {$name} {$help}";
            $out[] = "# TYPE {$name} gauge";
            foreach ($series as $s => $v) {
                $out[] = $s.' '.self::number($v);
            }
        }

        return implode("\n", $out)."\n";
    }

    public static function series(string $name, array $labels = []): string
    {
        if ($labels === []) {
            return $name;
        }
        $parts = [];
        foreach ($labels as $k => $v) {
            $parts[] = $k.'="'.addcslashes((string) $v, "\\\"\n").'"';
        }

        return $name.'{'.implode(',', $parts).'}';
    }

    private function add(string $series, float $by): void
    {
        if ($this->store === 'redis') {
            try {
                Redis::hincrbyfloat($this->redisKey, $series, $by);
            } catch (\Throwable) {
                // Metrics must never break a request.
            }

            return;
        }
        $this->memory[$series] = ($this->memory[$series] ?? 0) + $by;
    }

    private static function number(float $v): string
    {
        return floor($v) == $v && abs($v) < 1e15 ? (string) (int) $v : (string) $v;
    }
}
