<?php
declare(strict_types=1);

namespace LeadOps\Security;

use LeadOps\Core\Sanitizer as CoreSanitizer;

final class Sanitizer
{
    public static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function cleanString(?string $value, int $maxLength = 255): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value));
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);
        if (mb_strlen($clean, 'UTF-8') > $maxLength) {
            return mb_substr($clean, 0, $maxLength, 'UTF-8');
        }
        return $clean;
    }

    public static function cleanMultiline(?string $value, int $maxLength = 8000): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value));
        if (mb_strlen($clean, 'UTF-8') > $maxLength) {
            return mb_substr($clean, 0, $maxLength, 'UTF-8');
        }
        return $clean;
    }

    /**
     * @param list<string> $allowedHosts
     */
    public static function validateExternalMediaUrl(?string $url, array $allowedHosts = []): ?string
    {
        if ($url === null) {
            return null;
        }
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }
        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        if ($allowedHosts !== []) {
            $matched = false;
            foreach ($allowedHosts as $allowed) {
                $allowed = strtolower(trim($allowed));
                if ($allowed === '') {
                    continue;
                }
                if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return null;
            }
        }
        return $trimmed;
    }

    /**
     * Ensure external hostname resolves only to public non-reserved IP addresses.
     */
    public static function isPublicHostIp(string $host): bool
    {
        $host = strtolower(trim($host));
        if ($host === '' || $host === 'localhost') {
            return false;
        }
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, $flags) !== false;
        }
        $ips = @gethostbynamel($host);
        if (is_array($ips) && $ips !== []) {
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
                    return false;
                }
            }
            return true;
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa) && $aaaa !== []) {
                foreach ($aaaa as $rec) {
                    $ip6 = (string) ($rec['ipv6'] ?? '');
                    if ($ip6 === '' || filter_var($ip6, FILTER_VALIDATE_IP, $flags) === false) {
                        return false;
                    }
                }
                return true;
            }
        }
        return false;
    }

    /**
     * Neutralize Excel / Calc CSV formula injection.
     */
    public static function csvCell(string $value): string
    {
        $trimmed = ltrim($value, " \x00");
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        if ($value !== '' && in_array($value[0], ["\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    /**
     * @param mixed $data
     */
    public static function jsonForScript($data): string
    {
        return (string) json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
        );
    }

    public static function digitsOnly(?string $value): string
    {
        return (string) preg_replace('/[^0-9]/', '', (string) $value);
    }
}
