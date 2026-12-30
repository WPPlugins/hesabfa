<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Loader
{
    private $hooks = [];

    public function add_action($hook, $component, $callback, $priority = 10, $accepted_args = 1)
    {
        $this->hooks[] = [$hook, [$component, $callback], $priority, $accepted_args, false];
    }

    public function add_filter($hook, $component, $callback, $priority = 10, $accepted_args = 1)
    {
        $this->hooks[] = [$hook, [$component, $callback], $priority, $accepted_args, true];
    }

    public static function guard($callback, bool $filter = false): Closure
    {
        return static function (...$args) use ($callback, $filter) {
            try {
                return $callback(...$args);
            } catch (Throwable $error) {
                $name = is_array($callback) ? $callback[1] : current_filter();
                hesabfaLogService::exception((string) $name, $error);
                if ($name === 'hesabfa_guard_admin_ajax') {
                    wp_die(esc_html__('Security check failed', 'hesabfa'), '', ['response' => 403]);
                }
                if (strpos((string) current_filter(), 'wp_ajax_hesabfa_') === 0) {
                    wp_send_json(['error' => true, 'message' => __('Operation failed. Please check the Hesabfa log.', 'hesabfa')], 500);
                }
                if ($filter) {
                    return $args[0] ?? null;
                }
                if (is_admin() && strpos((string) current_filter(), 'hesabfa_') === 0) {
                    hesabfa_Html_output::notice(__('Operation failed. Please check the Hesabfa log.', 'hesabfa'), 'error');
                }
                return null;
            }
        };
    }

    public function run()
    {
        foreach ($this->hooks as [$hook, $callback, $priority, $args, $filter]) {
            if ($filter) {
                add_filter($hook, self::guard($callback, true), $priority, $args);
            } else {
                add_action($hook, self::guard($callback), $priority, $args);
            }
        }
        $this->hooks = [];
    }
}
