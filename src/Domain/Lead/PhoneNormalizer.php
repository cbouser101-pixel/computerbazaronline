<?php
declare(strict_types=1);

namespace LeadOps\Domain\Lead;

final class PhoneNormalizer
{
    public static function toE164(string $raw): ?string
    {
        $cleaned = (string) preg_replace('/[^0-9+]/', '', trim($raw));
        if ($cleaned === '') {
            return null;
        }
        if (str_starts_with($cleaned, '00')) {
            $cleaned = '+' . substr($cleaned, 2);
        }

        if ($cleaned[0] !== '+') {
            $digits = ltrim($cleaned, '0');
            if ($digits === '') {
                return null;
            }
            if (preg_match('/^[6-9]\d{9}$/', $digits)) {
                return '+91' . $digits;
            }
            if (preg_match('/^91([6-9]\d{9})$/', $digits, $m)) {
                return '+91' . $m[1];
            }
            if (preg_match('/^9191([6-9]\d{9})$/', $digits, $m)) {
                return '+91' . $m[1];
            }
            return null;
        }

        $digits = (string) preg_replace('/[^0-9]/', '', substr($cleaned, 1));
        if ($digits === '' || $digits[0] === '0') {
            return null;
        }
        if (preg_match('/^9191([6-9]\d{9})$/', $digits, $m)) {
            return '+91' . $m[1];
        }
        if (str_starts_with($digits, '91')) {
            return preg_match('/^91([6-9]\d{9})$/', $digits, $m) ? '+91' . $m[1] : null;
        }

        $e164 = '+' . $digits;
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $e164)) {
            return null;
        }
        return $e164;
    }

    public static function last10Digits(string $phone): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $phone);
        return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
    }

    public static function whatsappDigits(string $phone): string
    {
        $e164 = self::toE164($phone);
        if ($e164 !== null) {
            return substr($e164, 1);
        }
        return (string) preg_replace('/[^0-9]/', '', $phone);
    }
}
