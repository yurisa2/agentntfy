<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

/**
 * Client IP for rate limiting: REMOTE_ADDR, unless REMOTE_ADDR is a trusted
 * proxy (CIDR in TRUSTED_PROXIES), in which case the first valid address in
 * CLIENT_IP_HEADER (e.g. CF-Connecting-IP) is used. Untrusted peers can't spoof it.
 */
class ClientIp
{
    /** @param string[] $trustedProxies CIDRs or single addresses (IPv4/IPv6) */
    public static function resolve(array $server, array $trustedProxies, string $header): string
    {
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($header === '' || $remote === '' || !self::inAny($remote, $trustedProxies)) {
            return $remote;
        }
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
        $raw = (string) ($server[$key] ?? '');
        $first = trim(explode(',', $raw)[0]);
        if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP) !== false) {
            return $first;
        }
        return $remote;
    }

    /** @param string[] $cidrs */
    public static function inAny(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (self::inCidr($ip, trim((string) $cidr))) {
                return true;
            }
        }
        return false;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        if ($cidr === '') {
            return false;
        }
        $parts = explode('/', $cidr, 2);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($parts[0]);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        $bits = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : $maxBits;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        if (strncmp($ipBin, $netBin, $fullBytes) !== 0) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
    }
}
