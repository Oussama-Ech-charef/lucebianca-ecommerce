<?php

namespace App\Core;

/** Resolve proxy chains from the trusted edge, never from attacker-supplied left hops. */
final class ClientIpResolver
{
    public static function resolve(Request $request): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (filter_var($remote, FILTER_VALIDATE_IP) === false) {
            return '0.0.0.0';
        }
        $forwarded = $request->header('X-Forwarded-For');
        if (!self::trusted($remote) || !is_string($forwarded)) {
            return $remote;
        }
        $chain = array_map('trim', explode(',', $forwarded));
        foreach ($chain as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                return $remote;
            }
        }
        $chain[] = $remote;
        foreach (array_reverse($chain) as $address) {
            if (!self::trusted($address)) {
                return $address;
            }
        }
        return $chain[0];
    }

    private static function trusted(string $address): bool
    {
        foreach (array_filter(array_map('trim', explode(',', (string) Env::get('TRUSTED_PROXIES', '')))) as $entry) {
            if ($entry === $address) {
                return true;
            }
            if (!str_contains($entry, '/')) {
                continue;
            }
            [$subnet, $bits] = explode('/', $entry, 2);
            if (!ctype_digit($bits) || filter_var($subnet, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $network = inet_pton($subnet);
            $ip = inet_pton($address);
            $length = (int) $bits;
            if (strlen($network) !== strlen($ip) || $length > strlen($ip) * 8) {
                continue;
            }
            $bytes = intdiv($length, 8);
            $remainder = $length % 8;
            if (substr($network, 0, $bytes) === substr($ip, 0, $bytes)
                && ($remainder === 0 || ((ord($network[$bytes]) ^ ord($ip[$bytes])) & (255 << (8 - $remainder))) === 0)) {
                return true;
            }
        }
        return false;
    }
}
