<?php
declare(strict_types=1);

namespace LeadOps\Http\Middleware;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;

final class MiddlewareStack
{
    public static function requireAuth(Container $c, ?string $permission = null): callable
    {
        return static function (Request $req, callable $next) use ($c, $permission): Response {
            $user = $c->auth->user();
            if ($user === null) {
                if ($req->wantsJson()) {
                    return Response::json(['success' => false, 'error' => 'Authentication required.'], 401);
                }
                return Response::redirect('/login');
            }
            if ($permission !== null && !RbacPolicy::can($user, $permission)) {
                if ($req->wantsJson()) {
                    return Response::json(['success' => false, 'error' => 'Forbidden: insufficient permissions.'], 403);
                }
                return Response::html($c->view->render('errors/403', [
                    'pageTitle' => 'Access Denied',
                    'user' => $user,
                    'departments' => $c->deptRepo->allEnabledWithCounts(),
                    'cspNonce' => $c->cspNonce,
                ]), 403);
            }
            if (session_status() === PHP_SESSION_ACTIVE
                && in_array($req->method(), ['GET', 'HEAD'], true)
                && empty($_SESSION['flash_msg'])
                && empty($_SESSION['flash_err'])
            ) {
                CsrfGuard::token();
                session_write_close();
            }
            return $next($req);
        };
    }

    public static function requireCsrf(Container $c): callable
    {
        return static function (Request $req, callable $next) use ($c): Response {
            if (!in_array($req->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                return $next($req);
            }
            if (!CsrfGuard::validateRequest($req)) {
                if ($req->wantsJson()) {
                    return Response::json(['success' => false, 'error' => 'Invalid or expired security token.'], 403);
                }
                $_SESSION['flash_err'] = 'Security token expired or invalid. Please retry your request.';
                $fallback = $req->path() === '/login' ? '/login' : '/';
                return Response::redirect($fallback);
            }
            return $next($req);
        };
    }

    public static function fetchMetadataGuard(): callable
    {
        return static function (Request $req, callable $next): Response {
            $site = strtolower($req->header('Sec-Fetch-Site'));
            $mode = strtolower($req->header('Sec-Fetch-Mode'));
            $dest = strtolower($req->header('Sec-Fetch-Dest'));

            if ($site !== '' && !in_array($site, ['same-origin', 'same-site', 'none'], true)) {
                $isSafeNavigation = $site === 'cross-site' && $mode === 'navigate' && $req->method() === 'GET' && !in_array($dest, ['object', 'embed'], true);
                if (!$isSafeNavigation) {
                    return Response::json(['success' => false, 'error' => 'Cross-site request blocked.'], 403)
                        ->withHeader('Vary', 'Sec-Fetch-Dest, Sec-Fetch-Mode, Sec-Fetch-Site');
                }
            }
            $response = $next($req);
            return $response->withHeader('Vary', 'Sec-Fetch-Dest, Sec-Fetch-Mode, Sec-Fetch-Site');
        };
    }

    public static function requireApiKey(Container $c, string $scope = 'leads:ingest'): callable
    {
        return static function (Request $req, callable $next) use ($c, $scope): Response {
            $rawKey = $req->header('X-Api-Key');
            if ($rawKey === '') {
                $authHeader = $req->header('Authorization');
                if (stripos($authHeader, 'Bearer ') === 0) {
                    $rawKey = trim(substr($authHeader, 7));
                }
            }
            $keyRecord = $c->apiKeyRepo->verify($rawKey, $scope);
            if ($keyRecord === null) {
                return Response::json(['success' => false, 'error' => 'Unauthorized: valid API key with scope ' . $scope . ' is required.'], 401);
            }
            $limit = max(300, (int) ($keyRecord['rate_limit_per_min'] ?? $c->securityConfig->get('api_rate_limit.max_requests_per_minute', 300)));
            if (!$c->rateLimiter->allowApiHit('api_key', (string) $keyRecord['id'] . '|' . $req->ip(), $limit)) {
                return Response::json(['success' => false, 'error' => 'Rate limit exceeded.'], 429);
            }
            $_REQUEST['_api_key_record'] = $keyRecord;
            return $next($req);
        };
    }

    public static function requireWorkerOrAdmin(Container $c): callable
    {
        return static function (Request $req, callable $next) use ($c): Response {
            $expected = (string) $c->appConfig->get('worker.token', '');
            $provided = $req->header('X-LeadOps-Worker-Token');
            if ($provided === '') {
                $authHeader = $req->header('Authorization');
                if (stripos($authHeader, 'Bearer ') === 0) {
                    $provided = trim(substr($authHeader, 7));
                }
            }
            if ($expected !== '' && $provided !== '' && hash_equals($expected, $provided)) {
                return $next($req);
            }
            $user = $c->auth->user();
            if ($user !== null && RbacPolicy::can($user, 'campaigns.manage')) {
                if (!CsrfGuard::validateRequest($req)) {
                    return Response::json(['success' => false, 'error' => 'Invalid CSRF token.'], 403);
                }
                return $next($req);
            }
            return Response::json(['success' => false, 'error' => 'Unauthorized worker or operator call.'], 401);
        };
    }
}
