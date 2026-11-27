<?php
declare(strict_types=1);

namespace LeadOps\Core;

final class Env
{
    /** @var array<string, string> */
    private static array $values = [];
    private static bool $loaded = false;

    public static function load(string $envFile): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;
        if (!is_file($envFile)) {
            return;
        }
        $lines = @file($envFile, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return;
        }
        foreach ($lines as $rawLine) {
            $line = preg_replace('/^\xEF\xBB\xBF/', '', trim($rawLine));
            if ($line === null || $line === '' || $line[0] === '#') {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = substr($line, 7);
            }
            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eqPos));
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }
            if (getenv($key) !== false) {
                continue;
            }
            $val = trim(substr($line, $eqPos + 1));
            $len = strlen($val);
            if ($len >= 2 && ($val[0] === '"' || $val[0] === "'") && $val[$len - 1] === $val[0]) {
                $quote = $val[0];
                $val = substr($val, 1, -1);
                if ($quote === '"') {
                    $val = stripcslashes($val);
                }
            } else {
                $commentPos = strpos($val, ' #');
                if ($commentPos !== false) {
                    $val = rtrim(substr($val, 0, $commentPos));
                }
            }
            self::$values[$key] = $val;
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        $envVal = getenv($key);
        if ($envVal !== false) {
            return (string) $envVal;
        }
        return self::$values[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $raw = strtolower(trim(self::get($key, $default ? 'true' : 'false')));
        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    public static function reset(): void
    {
        self::$values = [];
        self::$loaded = false;
    }
}
