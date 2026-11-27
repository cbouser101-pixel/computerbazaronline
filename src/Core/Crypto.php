<?php
declare(strict_types=1);

namespace LeadOps\Core;

use RuntimeException;

final class Crypto
{
    private string $key;

    public function __construct(string $rawKey)
    {
        if (str_starts_with($rawKey, 'base64:')) {
            $decoded = base64_decode(substr($rawKey, 7), true);
            $this->key = $decoded !== false && strlen($decoded) === 32 ? $decoded : hash('sha256', $rawKey, true);
        } elseif ($rawKey !== '') {
            $this->key = hash('sha256', $rawKey, true);
        } else {
            $this->key = '';
        }
    }

    public function isConfigured(): bool
    {
        return strlen($this->key) === 32;
    }

    public function encrypt(string $plaintext): string
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('APP_KEY is not configured; cannot encrypt secrets.');
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Failed to encrypt value.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $encoded): string
    {
        if (!str_starts_with($encoded, 'v1:')) {
            return $encoded;
        }
        if (!$this->isConfigured()) {
            throw new RuntimeException('APP_KEY is missing; cannot decrypt stored secret.');
        }
        $raw = base64_decode(substr($encoded, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Malformed encrypted secret.');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new RuntimeException('Decryption authentication failed.');
        }
        return $plaintext;
    }
}
