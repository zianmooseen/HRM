<?php

namespace App\Support;

final class DeploymentNetwork
{
    public static function frontendOrigin(?string $url, bool $development): ?string
    {
        if (! $url || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (! in_array($scheme, $development ? ['http', 'https'] : ['https'], true)
            || $host === '' || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }

        if (! $development && (in_array(trim($host, '[]'), ['localhost', '0.0.0.0', '::', '::1'], true)
            || str_ends_with($host, '.localhost') || str_starts_with($host, '127.'))) {
            return null;
        }

        $port = $parts['port'] ?? null;

        return $scheme.'://'.$host.($port !== null && $port !== ($scheme === 'https' ? 443 : 80) ? ':'.$port : '');
    }

    public static function validProxy(string $entry): bool
    {
        [$address, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
        if (! filter_var($address, FILTER_VALIDATE_IP)) {
            return false;
        }

        return $prefix === null || (ctype_digit($prefix) && (int) $prefix > 0
            && (int) $prefix <= (str_contains($address, ':') ? 128 : 32));
    }
}
