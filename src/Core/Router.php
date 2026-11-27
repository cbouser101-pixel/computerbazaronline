<?php
declare(strict_types=1);

namespace LeadOps\Core;

final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, handler: callable, middleware: list<callable>}> */
    private array $routes = [];

    /**
     * @param list<callable> $middleware
     */
    public function add(string $method, string $pattern, callable $handler, array $middleware = []): void
    {
        $normalized = '/' . trim($pattern, '/');
        if ($normalized === '//') {
            $normalized = '/';
        }
        $regex = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', static function (array $m): string {
            return '(?P<' . $m[1] . '>[^/]+)';
        }, $normalized);
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $normalized,
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    /**
     * @param list<callable> $middleware
     */
    public function get(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('GET', $pattern, $handler, $middleware);
    }

    /**
     * @param list<callable> $middleware
     */
    public function post(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->add('POST', $pattern, $handler, $middleware);
    }

    public function dispatch(Request $request): Response
    {
        $method = $request->method();
        $path = $request->path();
        $pathAllowedMethods = [];

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            $pathAllowedMethods[] = $route['method'];
            if ($route['method'] !== $method) {
                continue;
            }
            $params = [];
            foreach ($matches as $k => $v) {
                if (is_string($k)) {
                    $params[$k] = rawurldecode($v);
                }
            }
            $request->setParams($params);

            $runner = static fn (Request $req): Response => ($route['handler'])($req);
            foreach (array_reverse($route['middleware']) as $mw) {
                $next = $runner;
                $runner = static fn (Request $req): Response => $mw($req, $next);
            }
            return $runner($request);
        }

        if ($pathAllowedMethods !== []) {
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => 'Method not allowed.'], 405);
            }
            return Response::html('<h1>405 Method Not Allowed</h1>', 405);
        }

        if ($request->wantsJson()) {
            return Response::json(['success' => false, 'error' => 'Endpoint not found.'], 404);
        }
        return Response::html('<h1>404 Not Found</h1><p><a href="/">Return to Dashboard</a></p>', 404);
    }
}
