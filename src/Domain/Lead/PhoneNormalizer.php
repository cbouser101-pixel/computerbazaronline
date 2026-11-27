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
            if (strlen($digits) === 10) {
                $cleaned = '+91' . $digits;
            } elseif (strlen($digits) === 12 && str_starts_with($digits, '91')) {
                $cleaned = '+' . $digits;
            } else {
                $cleaned = '+' . $digits;
            }
        } else {
            $cleaned = '+' . preg_replace('/[^0-9]/', '', substr($cleaned, 1));
        }

        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $cleaned)) {
            return null;
        }
        return $cleaned;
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
