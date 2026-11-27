<?php
declare(strict_types=1);

namespace LeadOps\Security;

use LeadOps\Core\Request;
use LeadOps\Core\Response;

final class SecurityHeaders
{
    public static function generateNonce(): string
    {
        return base64_encode(random_bytes(16));
    }

    public static function apply(Request $request, Response $response, string $nonce, bool $isLogout = false): Response
    {
        $csp = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-" . $nonce . "' 'strict-dynamic' 'report-sample'",
            "style-src 'self'",
            "img-src 'self' data:",
            "media-src 'self'",
            "font-src 'self'",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'none'",
            "frame-ancestors 'none'",
            "form-action 'self'",
        ]);

        $response = $response
            ->withHeader('Content-Security-Policy', $csp)
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(), geolocation=(), microphone=()')
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups')
            ->withHeader('Cross-Origin-Resource-Policy', 'same-origin');

        if ($request->isHttps()) {
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if ($isLogout) {
            $response = $response->withHeader('Clear-Site-Data', '"cookies", "storage", "cache"');
        }
        return $response;
    }
}
