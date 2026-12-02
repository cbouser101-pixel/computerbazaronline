<?php
declare(strict_types=1);

namespace LeadOps\Core;

final class Request
{
    private string $method;
    private string $path;
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, mixed> */
    private array $post;
    /** @var array<string, mixed> */
    private array $files;
    /** @var array<string, mixed> */
    private array $server;
    private string $rawBody;
    /** @var list<string> */
    private array $trustedProxies;
    /** @var array<string, string> */
    private array $params = [];

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @param array<string, mixed> $server
     * @param list<string> $trustedProxies
     */
    public function __construct(
        string $method,
        string $path,
        array $query,
        array $post,
        array $files,
        array $server,
        string $rawBody = '',
        array $trustedProxies = []
    ) {
        $this->method = strtoupper($method);
        $this->path = self::normalizePath($path);
        $this->query = $query;
        $this->post = $post;
        $this->files = $files;
        $this->server = $server;
        $this->rawBody = $rawBody;
        $this->trustedProxies = $trustedProxies;
    }

    /**
     * @param list<string> $trustedProxies
     */
    public static function fromGlobals(array $trustedProxies = []): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $rawPath = parse_url($uri, PHP_URL_PATH);
        $path = is_string($rawPath) ? $rawPath : '/';
        $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $path = self::stripBasePath($path, $scriptName);
        $rawBody = (string) (@file_get_contents('php://input') ?: '');
        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $_GET,
            $_POST,
            $_FILES,
            $_SERVER,
            $rawBody,
            $trustedProxies
        );
    }

    private static function stripBasePath(string $path, string $scriptName): string
    {
        $candidates = [];
        if ($scriptName !== '') {
            $normalizedScript = '/' . ltrim(str_replace('\\', '/', $scriptName), '/');
            $candidates[] = $normalizedScript;
            $scriptDir = str_replace('\\', '/', dirname($normalizedScript));
            if ($scriptDir !== '/' && $scriptDir !== '.') {
                $candidates[] = rtrim($scriptDir, '/');
                if (str_ends_with($scriptDir, '/public')) {
                    $appBase = str_replace('\\', '/', dirname($scriptDir));
                    if ($appBase !== '/' && $appBase !== '.') {
                        $candidates[] = rtrim($appBase, '/');
                    }
                }
            }
        }
        $candidates[] = '/public';

        usort($candidates, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach (array_unique($candidates) as $prefix) {
            if ($prefix === '' || $prefix === '/') {
                continue;
            }
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                $stripped = substr($path, strlen($prefix));
                return $stripped === '' ? '/' : $stripped;
            }
        }

        return $path;
    }

    private static function normalizePath(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    /**
     * @param array<string, string> $params
     */
    public function setParams(array $params): void
    {
        $this->params = $params;
    }

    public function param(string $key, string $default = ''): string
    {
        return $this->params[$key] ?? $default;
    }

    public function query(string $key, string $default = ''): string
    {
        $v = $this->query[$key] ?? null;
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function allQuery(): array
    {
        return $this->query;
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function post(string $key, $default = '')
    {
        return $this->post[$key] ?? $default;
    }

    public function postString(string $key, string $default = ''): string
    {
        $v = $this->post[$key] ?? null;
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function allPost(): array
    {
        return $this->post;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function file(string $key): ?array
    {
        $f = $this->files[$key] ?? null;
        return is_array($f) ? $f : null;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        if ($this->rawBody === '') {
            return null;
        }
        $decoded = json_decode($this->rawBody, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function header(string $name): string
    {
        $upper = strtoupper(str_replace('-', '_', $name));
        if (isset($this->server['HTTP_' . $upper])) {
            return trim((string) $this->server['HTTP_' . $upper]);
        }
        if (isset($this->server['REDIRECT_HTTP_' . $upper])) {
            return trim((string) $this->server['REDIRECT_HTTP_' . $upper]);
        }
        if (isset($this->server[$upper])) {
            return trim((string) $this->server[$upper]);
        }
        return '';
    }

    public function ip(): string
    {
        $remote = trim((string) ($this->server['REMOTE_ADDR'] ?? '127.0.0.1'));
        if ($this->isFromTrustedProxy($remote)) {
            $xff = $this->header('X-Forwarded-For');
            if ($xff !== '') {
                $parts = array_map('trim', explode(',', $xff));
                if (!empty($parts[0]) && filter_var($parts[0], FILTER_VALIDATE_IP)) {
                    return $parts[0];
                }
            }
        }
        return $remote !== '' ? $remote : '127.0.0.1';
    }

    public function isHttps(): bool
    {
        $https = (string) ($this->server['HTTPS'] ?? '');
        if ($https !== '' && strtolower($https) !== 'off') {
            return true;
        }
        if ((int) ($this->server['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        $remote = trim((string) ($this->server['REMOTE_ADDR'] ?? ''));
        if ($this->isFromTrustedProxy($remote)) {
            return strtolower($this->header('X-Forwarded-Proto')) === 'https';
        }
        return false;
    }

    public function wantsJson(): bool
    {
        $accept = strtolower($this->header('Accept'));
        $xhr = strtolower($this->header('X-Requested-With'));
        $contentType = strtolower($this->header('Content-Type'));
        $auth = $this->header('Authorization');
        return str_contains($accept, 'application/json')
            || $xhr === 'xmlhttprequest'
            || str_contains($contentType, 'application/json')
            || stripos($auth, 'Bearer ') === 0
            || $this->header('X-Api-Key') !== ''
            || $this->header('X-LeadOps-Worker-Token') !== ''
            || $this->header('X-Webhook-Secret') !== ''
            || str_starts_with($this->path, '/api/')
            || in_array($this->path, ['/api', '/health', '/auto_call_worker.php'], true);
    }

    private function isFromTrustedProxy(string $ip): bool
    {
        return $ip !== '' && in_array($ip, $this->trustedProxies, true);
    }
}
