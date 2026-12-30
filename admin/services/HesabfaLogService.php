<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfaLogService
{
    const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    private static $logDir = null;

    public static function isValidDate($date): bool
    {
        return is_string($date) && preg_match(self::DATE_PATTERN, $date) === 1;
    }

    public static function today(): string
    {
        return wp_date('Y-m-d');
    }

    public static function getLogDir(): string
    {
        if (self::$logDir !== null) {
            return self::$logDir;
        }

        $upload = wp_upload_dir(null, false);
        if (!empty($upload['error']) || empty($upload['basedir'])) {
            return '';
        }

        $key = get_option('hesabfa_log_dir_key');
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9]{16,}$/', $key)) {
            $key = wp_generate_password(20, false, false);
            update_option('hesabfa_log_dir_key', $key, false);
        }

        $dir = trailingslashit($upload['basedir']) . 'hesabfa-logs-' . $key;

        if (is_link($dir) || (!is_dir($dir) && !wp_mkdir_p($dir))) {
            return '';
        }
        self::protectDir($dir);

        self::$logDir = $dir;
        return $dir;
    }

    private static function protectDir(string $dir): void
    {
        $filesystem = self::localFilesystem();
        $files = array(
            'index.php'  => "<?php\n// Silence is golden.\n",
            '.htaccess'  => "# Hesabfa logs - no web access\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
        );
        foreach ($files as $name => $content) {
            $path = $dir . '/' . $name;
            if (!$filesystem->exists($path)) {
                $filesystem->put_contents($path, $content, 0644);
            }
        }
    }

    public static function getLogFilePath($date = null): string
    {
        $date = $date === null ? self::today() : (string) $date;
        if (!self::isValidDate($date)) {
            return '';
        }
        $dir = self::getLogDir();
        return $dir === '' ? '' : $dir . '/hesabfa-' . $date . '.txt';
    }

    public static function getLogDates(): array
    {
        $dir = self::getLogDir();
        if ($dir === '') {
            return array();
        }
        $dates = array();
        foreach ((array) glob($dir . '/hesabfa-*.txt') as $file) {
            if (preg_match('/hesabfa-(\d{4}-\d{2}-\d{2})\.txt$/', (string) $file, $m)) {
                $dates[] = $m[1];
            }
        }
        rsort($dates);
        return $dates;
    }

    private static function append(string $text): void
    {
        $fileName = self::getLogFilePath();
        if ($fileName === '' || is_link($fileName) || !self::localFilesystem()->is_writable(is_file($fileName) ? $fileName : dirname($fileName))) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem has no locked append operation for concurrent log writers.
        @file_put_contents($fileName, PHP_EOL . mb_convert_encoding($text, 'UTF-8'), FILE_APPEND | LOCK_EX);
    }

    private static function prefix(): string
    {
        $currentUser = wp_get_current_user();
        $dateTime = new DateTimeImmutable('now', wp_timezone());
        return $dateTime->format('[Y-m-d H:i:s] ') . $currentUser->user_login . "(" . $currentUser->user_email . ")  ";
    }

    public static function exception(string $context, Throwable $error): void
    {
        self::writeLogStr($context . ' failed (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ')');
    }

    public static function writeLogStr($str)
    {
        self::log([$str]);
    }

    public static function writeLogObj($obj)
    {
        self::log([$obj]);
    }

    public static function log($params)
    {
        try {
            $prefix = self::prefix();
            $lines = [];
            foreach ((array) $params as $message) {
                if ($message instanceof Throwable) {
                    $message = get_class($message) . ' at ' . basename($message->getFile()) . ':' . $message->getLine();
                } elseif (is_array($message) || is_object($message)) {
                    $message = wp_json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } elseif (is_bool($message)) {
                    $message = $message ? 'true' : 'false';
                }
                $lines[] = $prefix . $message;
            }
            self::append(implode(PHP_EOL, $lines));
        } catch (Throwable $e) {
            // Report only the exception type. A broken logger must not interrupt a store operation.
            static $reporting = false;
            if (!$reporting && function_exists('wc_get_logger')) {
                $reporting = true;
                try {
                    wc_get_logger()->error('Hesabfa log unavailable: ' . get_class($e), ['source' => 'hesabfa']);
                } catch (Throwable $unavailable) {
                    // Neither logger is available.
                } finally {
                    $reporting = false;
                }
            }
        }
    }

    public static function readLog($path)
    {
        $path = (string) $path;
        $dir = self::getLogDir();
        if ($dir === '' || $path === '' || strpos(wp_normalize_path($path), wp_normalize_path($dir) . '/') !== 0) {
            return '';
        }
        $realPath = realpath($path);
        $realDir = realpath($dir);
        if ($realPath === false || $realDir === false || dirname($realPath) !== $realDir || !is_file($realPath)) {
            return '';
        }

        $contents = self::localFilesystem()->get_contents($realPath);
        return is_string($contents) ? $contents : '';
    }

    public static function clearLog()
    {
        $fileName = self::getLogFilePath();
        if ($fileName !== '' && is_file($fileName) && !is_link($fileName) && self::localFilesystem()->is_writable($fileName)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Use the same lock as append() when truncating a local log.
            file_put_contents($fileName, '', LOCK_EX);
        }
    }

    public static function deleteLog($date): bool
    {
        $file = self::getLogFilePath($date);
        return $file !== '' && wp_delete_file_from_directory($file, dirname($file));
    }

    public static function deleteAllLogs(): int
    {
        $deleted = 0;
        foreach (self::getLogDates() as $date) {
            if (self::deleteLog($date)) $deleted++;
        }
        return $deleted;
    }

    public static function deleteLogsBetween($from, $to): int
    {
        if (!self::isValidDate($from) || !self::isValidDate($to)) {
            return 0;
        }
        $deleted = 0;
        foreach (self::getLogDates() as $date) {
            if ($date >= $from && $date <= $to && self::deleteLog($date)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    public static function deleteLogsOlderThan(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }

        $cutoff = (new DateTimeImmutable("-{$days} days", wp_timezone()))->format('Y-m-d');
        $deleted = 0;
        foreach (self::getLogDates() as $date) {
            if ($date < $cutoff && self::deleteLog($date)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    private static function localFilesystem(): WP_Filesystem_Direct
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

        return new WP_Filesystem_Direct(null);
    }

    public static function removeLogDir(): void
    {
        $upload = wp_upload_dir(null, false);
        $key = get_option('hesabfa_log_dir_key');
        if (!empty($upload['error']) || empty($upload['basedir']) || !is_string($key) || !preg_match('/^[A-Za-z0-9]{16,}$/D', $key)) {
            return;
        }
        $dir = trailingslashit($upload['basedir']) . 'hesabfa-logs-' . $key;
        if (is_link($dir) || !is_dir($dir) || !is_readable($dir)) {
            return;
        }

        foreach (new DirectoryIterator($dir) as $file) {
            $name = $file->getFilename();
            if ($file->isFile() && !$file->isLink() && preg_match('/^hesabfa-\d{4}-\d{2}-\d{2}\.txt$/D', $name)) {
                wp_delete_file_from_directory($file->getPathname(), $dir);
            }
        }

        $entries = scandir($dir);
        $protectionFiles = array('index.php', '.htaccess', 'web.config');
        if ($entries === false || array_diff($entries, array_merge(array('.', '..'), $protectionFiles))) {
            return;
        }
        foreach ($protectionFiles as $name) {
            wp_delete_file_from_directory($dir . '/' . $name, $dir);
        }
        self::localFilesystem()->rmdir($dir);
    }
}
