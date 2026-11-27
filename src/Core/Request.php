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
        $path = parse_url($uri, PHP_URL_PATH);
        $rawBody = (string) (@file_get_contents('php://input') ?: '');
        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            is_string($path) ? $path : '/',
            $_GET,
            $_POST,
            $_FILES,
            $_SERVER,
            $rawBody,
            $trustedProxies
        );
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
        return str_contains($accept, 'application/json')
            || $xhr === 'xmlhttprequest'
            || str_starts_with($this->path, '/api/');
    }

    private function isFromTrustedProxy(string $ip): bool
    {
        return $ip !== '' && in_array($ip, $this->trustedProxies, true);
    }
}
