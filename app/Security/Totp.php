<?php
declare(strict_types=1);

namespace Saip\Security;

/** Time-based one-time passwords (RFC 6238: HMAC-SHA1, 6 digits, 30 seconds), compatible with the common authenticator apps. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        $raw = random_bytes(20); $bits = ''; foreach (str_split($raw) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $out = ''; foreach (str_split($bits, 5) as $chunk) $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        return $out;
    }

    private static function decode(string $b32): string
    {
        $bits = ''; foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32))) as $c) $bits .= str_pad(decbin((int)strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        $out = ''; foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
        return $out;
    }

    public static function code(string $secret, int $step): string
    {
        $h = hash_hmac('sha1', pack('J', $step), self::decode($secret), true); $o = ord($h[19]) & 0x0f;
        $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** @return int|null the matched time step (to refuse a replay), null when wrong. Accepts one step either side for clock drift. */
    public static function verify(string $secret, string $code, ?int $after = null, ?int $now = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code); if (!preg_match('/^\d{6}$/', $code)) return null;
        $step = intdiv($now ?? time(), 30);
        foreach ([0, -1, 1] as $d) { $s = $step + $d; if (($after === null || $s > $after) && hash_equals(self::code($secret, $s), $code)) return $s; }
        return null;
    }

    public static function uri(string $secret, string $account, string $issuer = 'Argus'): string
    {
        return 'otpauth://totp/' . rawurlencode("$issuer:$account") . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }
}
