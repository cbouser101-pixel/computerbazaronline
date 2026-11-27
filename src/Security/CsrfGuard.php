<?php
declare(strict_types=1);

namespace LeadOps\Security;

use LeadOps\Core\Request;

final class CsrfGuard
{
    private const SESSION_KEY = '_leadops_csrf_token';

    public static function token(): string
    {
        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::SESSION_KEY];
    }

    public static function rotate(): string
    {
        $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        return $_SESSION[self::SESSION_KEY];
    }

    public static function validateRequest(Request $request): bool
    {
        $sessionToken = $_SESSION[self::SESSION_KEY] ?? '';
        if (!is_string($sessionToken) || $sessionToken === '') {
            return false;
        }
        $provided = $request->header('X-CSRF-Token');
        if ($provided === '') {
            $provided = $request->postString('_csrf', '');
        }
        if ($provided === '') {
            $provided = $request->postString('csrf_token', '');
        }
        return $provided !== '' && hash_equals($sessionToken, $provided);
    }
}
