<?php

if (!defined('ABSPATH')) {
    exit;
}

class HesabfaPerformanceMonitor
{
    private array $timers = [];
    private array $measurements = [];

    private const HISTORY_OPTION = 'hesabfa_performance_history';
    private const HISTORY_LIMIT = 30;

    public static function getCurrentStats(): array
    {
        $now = microtime(true);
        $requestStart = filter_input(INPUT_SERVER, 'REQUEST_TIME_FLOAT', FILTER_VALIDATE_FLOAT);

        return [
            'execution_time_ms' => round(
                ($now - ($requestStart ?: $now)) * 1000,
                2
            ),
            'memory_mb' => round(
                memory_get_usage(true) / 1024 / 1024,
                2
            ),
            'peak_memory_mb' => round(
                memory_get_peak_usage(true) / 1024 / 1024,
                2
            ),
        ];
    }

    public function start(string $name, array $context = []): void
    {
        $this->timers[$name] = [
            'start' => microtime(true),
            'memory' => memory_get_usage(true),
            'context' => $context,
        ];
    }

    public function end(string $name, array $context = []): array
    {
        if (!isset($this->timers[$name])) {
            return [];
        }

        $timer = $this->timers[$name];

        $result = array_merge($timer['context'], $context, [
            'name' => $name,
            'time_ms' => round(
                (microtime(true) - $timer['start']) * 1000,
                2
            ),
            'memory_mb' => round(
                (memory_get_usage(true) - $timer['memory']) / 1024 / 1024,
                2
            ),
            'peak_memory_mb' => round(
                memory_get_peak_usage(true) / 1024 / 1024,
                2
            ),
        ]);

        $this->measurements[] = $result;

        unset($this->timers[$name]);

        self::recordMeasurement($result);

        return $result;
    }

    public function getMeasurements(): array
    {
        return $this->measurements;
    }

    private static function recordMeasurement(array $result): void
    {
        $history = get_option(self::HISTORY_OPTION, []);
        if (!is_array($history)) {
            $history = [];
        }

        $result['time'] = current_time('mysql');

        $history[] = $result;

        if (count($history) > self::HISTORY_LIMIT) {
            $history = array_slice($history, -self::HISTORY_LIMIT);
        }

        update_option(self::HISTORY_OPTION, $history, false);
    }

    public static function getHistory(): array
    {
        $history = get_option(self::HISTORY_OPTION, []);
        if (!is_array($history)) {
            return [];
        }

        return array_reverse($history);
    }

    public static function clearHistory(): void
    {
        delete_option(self::HISTORY_OPTION);
    }

    public static function deleteOlderThan(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }

        $history = get_option(self::HISTORY_OPTION, []);
        if (!is_array($history) || empty($history)) {
            return 0;
        }

        $cutoff = gmdate('Y-m-d H:i:s', current_time('timestamp') - $days * DAY_IN_SECONDS);
        $kept = array_values(array_filter($history, function ($entry) use ($cutoff) {
            return is_array($entry) && !empty($entry['time']) && (string) $entry['time'] >= $cutoff;
        }));

        $removed = count($history) - count($kept);
        if ($removed > 0) {
            if ($kept) {
                update_option(self::HISTORY_OPTION, $kept, false);
            } else {
                delete_option(self::HISTORY_OPTION);
            }
        }

        return $removed;
    }

    public function getCurrentMemory(): array
    {
        return [
            'memory_mb' => round(
                memory_get_usage(true) / 1024 / 1024,
                2
            ),
            'peak_memory_mb' => round(
                memory_get_peak_usage(true) / 1024 / 1024,
                2
            ),
        ];
    }
}
