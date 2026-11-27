<?php
declare(strict_types=1);

namespace LeadOps\Core;

final class Logger
{
    private string $logDir;
    private const REDACT_KEYS = ['password', 'password_hash', 'api_key', 'token', 'secret', 'authorization', 'vozon_api_key', 'csrf_token'];

    public function __construct(string $logDir)
    {
        $this->logDir = rtrim($logDir, '\\/');
        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0750, true);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARN', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context): void
    {
        $safeContext = $this->redact($context);
        $record = [
            'ts' => Clock::utcNow(),
            'level' => $level,
            'msg' => $message,
            'ctx' => $safeContext,
        ];
        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        $file = $this->logDir . DIRECTORY_SEPARATOR . 'app-' . gmdate('Y-m-d') . '.log';
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function redact(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $keyLower = strtolower((string) $k);
            $shouldRedact = false;
            foreach (self::REDACT_KEYS as $needle) {
                if (str_contains($keyLower, $needle)) {
                    $shouldRedact = true;
                    break;
                }
            }
            if ($shouldRedact) {
                $out[$k] = '[REDACTED]';
            } elseif (is_array($v)) {
                $out[$k] = $this->redact($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
