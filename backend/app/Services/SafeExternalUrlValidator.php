<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

class SafeExternalUrlValidator
{
    public const MAX_REDIRECTS = 3;

    public const MAX_RESPONSE_BYTES = 5242880; // 5 MB

    public const TIMEOUT_SECONDS = 10;

    /**
     * Validate a URL against SSRF vulnerabilities and return resolved connection details for DNS pinning.
     *
     * @return array{host: string, port: int, pinned_ip: string, url: string}
     *
     * @throws InvalidArgumentException
     */
    public static function validateAndResolve(string $url): array
    {
        $parsed = parse_url($url);
        if (! $parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new InvalidArgumentException('SSRF_BLOCKED: Invalid URL format.');
        }

        $scheme = strtolower($parsed['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException("SSRF_BLOCKED: Scheme '{$scheme}' is not allowed. Only HTTP and HTTPS are permitted.");
        }

        $host = strtolower($parsed['host']);
        $port = $parsed['port'] ?? ($scheme === 'https' ? 443 : 80);

        // 1. Check prohibited loopback / cloud metadata hostnames
        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || $host === 'metadata.google.internal'
            || $host === 'instance-data'
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.local')
        ) {
            throw new InvalidArgumentException("SSRF_BLOCKED: Hostname '{$host}' is prohibited.");
        }

        // 2. Resolve DNS to all candidate IP addresses
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($ips) && ! filter_var($host, FILTER_VALIDATE_IP)) {
            $resolvedIps = [];
            foreach ($ips as $record) {
                if (! empty($record['ip'])) {
                    $resolvedIps[] = $record['ip'];
                }
                if (! empty($record['ipv6'])) {
                    $resolvedIps[] = $record['ipv6'];
                }
            }
            $ips = $resolvedIps;
        }

        if (empty($ips)) {
            $records = @gethostbynamel($host);
            $ips = $records ?: (filter_var($host, FILTER_VALIDATE_IP) ? [$host] : []);
        }

        if (empty($ips)) {
            throw new InvalidArgumentException("SSRF_BLOCKED: Could not resolve IP for host '{$host}'.");
        }

        // 3. Every resolved IP must pass strict public address validation
        foreach ($ips as $ip) {
            self::validateIp($ip);
        }

        return [
            'host' => $host,
            'port' => $port,
            'pinned_ip' => $ips[0],
            'url' => $url,
        ];
    }

    /**
     * Backward-compatible validation helper.
     */
    public static function validate(string $url): bool
    {
        self::validateAndResolve($url);

        return true;
    }

    /**
     * Validate an IP address to ensure it is strictly public, non-reserved, and non-loopback.
     */
    public static function validateIp(string $ip): void
    {
        $ip = trim($ip);

        // Check for IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:0001)
        if (preg_match('/^(?:::ffff:|(?:0+:){5}ffff:)(.+)$/i', $ip, $matches)) {
            $embedded = $matches[1];
            if (preg_match('/^[0-9a-f]{1,4}:[0-9a-f]{1,4}$/i', $embedded)) {
                $parts = explode(':', $embedded);
                $p1 = hexdec($parts[0]);
                $p2 = hexdec($parts[1]);
                $embedded = sprintf('%d.%d.%d.%d', ($p1 >> 8) & 0xFF, $p1 & 0xFF, ($p2 >> 8) & 0xFF, $p2 & 0xFF);
            }
            self::validateIp($embedded);

            return;
        }

        // Format validation
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException("SSRF_BLOCKED: Invalid IP address '{$ip}'.");
        }

        // Standard filter flags: private & reserved ranges
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new InvalidArgumentException("SSRF_BLOCKED: IP address '{$ip}' belongs to a private, loopback, or reserved range.");
        }

        // Explicit IPv4 range checks
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Invalid IPv4 address '{$ip}'.");
            }
            $unsigned = sprintf('%u', $long);

            // 0.0.0.0/8 (Current network)
            if ($ip === '0.0.0.0' || str_starts_with($ip, '0.')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: IPv4 address '{$ip}' belongs to 0.0.0.0/8 range.");
            }

            // 127.0.0.0/8 (Loopback)
            if (str_starts_with($ip, '127.')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Loopback IP '{$ip}' is prohibited.");
            }

            // 10.0.0.0/8 (RFC1918)
            if (str_starts_with($ip, '10.')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Private RFC1918 IP '{$ip}' is prohibited.");
            }

            // 100.64.0.0/10 (CGNAT / Shared Address Space: 100.64.0.0 to 100.127.255.255)
            // 100.64.0.0 = 1681915904, 100.127.255.255 = 1686110207
            if ($unsigned >= 1681915904 && $unsigned <= 1686110207) {
                throw new InvalidArgumentException("SSRF_BLOCKED: IPv4 address '{$ip}' belongs to CGNAT 100.64.0.0/10 range.");
            }

            // 169.254.0.0/16 (Link-local / Cloud Metadata)
            if (str_starts_with($ip, '169.254.')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Link-local/Cloud Metadata IP '{$ip}' is prohibited.");
            }

            // 172.16.0.0/12 (RFC1918: 172.16.0.0 - 172.31.255.255)
            // 172.16.0.0 = 2886729728, 172.31.255.255 = 2887778303
            if ($unsigned >= 2886729728 && $unsigned <= 2887778303) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Private RFC1918 IP '{$ip}' is prohibited.");
            }

            // 192.168.0.0/16 (RFC1918)
            if (str_starts_with($ip, '192.168.')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Private RFC1918 IP '{$ip}' is prohibited.");
            }

            // 192.0.2.0/24 (TEST-NET-1: 3221225984 - 3221226239)
            if (str_starts_with($ip, '192.0.2.')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Documentation/Reserved IP '{$ip}' is prohibited.");
            }

            // 198.51.100.0/24 (TEST-NET-2)
            if (str_starts_with($ip, '198.51.100.')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Documentation/Reserved IP '{$ip}' is prohibited.");
            }

            // 203.0.113.0/24 (TEST-NET-3)
            if (str_starts_with($ip, '203.0.113.')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Documentation/Reserved IP '{$ip}' is prohibited.");
            }

            // 224.0.0.0/4 (Multicast: 224.0.0.0 - 239.255.255.255) and 240.0.0.0/4 (Reserved: 240.0.0.0 - 255.255.255.255)
            $firstOctet = (int) explode('.', $ip)[0];
            if ($firstOctet >= 224) {
                throw new InvalidArgumentException("SSRF_BLOCKED: Multicast or reserved IP '{$ip}' is prohibited.");
            }
        }

        // Explicit IPv6 checks
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $lower = strtolower($ip);

            // ::1 / loopback
            if ($lower === '::1' || $lower === '0:0:0:0:0:0:0:1') {
                throw new InvalidArgumentException("SSRF_BLOCKED: IPv6 loopback address '{$ip}' is prohibited.");
            }

            // :: / unspecified
            if ($lower === '::' || $lower === '0:0:0:0:0:0:0:0') {
                throw new InvalidArgumentException("SSRF_BLOCKED: IPv6 unspecified address '{$ip}' is prohibited.");
            }

            // fe80::/10 (Link-local)
            if (str_starts_with($lower, 'fe8') || str_starts_with($lower, 'fe9') || str_starts_with($lower, 'fea') || str_starts_with($lower, 'feb')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: IPv6 link-local address '{$ip}' is prohibited.");
            }

            // fc00::/7 (Unique local / private: fc00.. and fd00..)
            if (str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd')) {
                throw new InvalidArgumentException("SSRF_BLOCKED: IPv6 unique-local private address '{$ip}' is prohibited.");
            }
        }
    }

    /**
     * Safely fetch a public URL with SSRF checks, DNS pinning (preventing DNS rebinding TOCTOU attacks),
     * manual redirect re-validation, and size bounding.
     *
     * @return array{status: int, body: string, url: string, content_type: string}
     */
    public static function safeFetch(string $url, int $redirectDepth = 0): array
    {
        if ($redirectDepth > self::MAX_REDIRECTS) {
            throw new RuntimeException('SSRF_BLOCKED: Exceeded maximum allowed redirects ('.self::MAX_REDIRECTS.').');
        }

        // Validate and resolve IP address
        $resolved = self::validateAndResolve($url);
        $host = $resolved['host'];
        $port = $resolved['port'];
        $pinnedIp = $resolved['pinned_ip'];

        // Pin the validated resolved IP via CURLOPT_RESOLVE to defeat DNS rebinding attacks.
        // Full TLS hostname verification remains active (SNI and Certificate Subject matching $host).
        $resolveEntry = filter_var($pinnedIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? "{$host}:{$port}:[{$pinnedIp}]"
            : "{$host}:{$port}:{$pinnedIp}";

        $downloadAborted = false;
        $maxBytes = self::MAX_RESPONSE_BYTES;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, // Manual redirect validation prevents SSRF via 3xx hops
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'OrderPilot-KnowledgeIngest/2.0',
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$resolveEntry],
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => function ($ch, $downloadTotal, $downloadNow) use (&$downloadAborted, $maxBytes) {
                if ($downloadNow > $maxBytes) {
                    $downloadAborted = true;

                    return 1; // Aborts curl transfer immediately
                }

                return 0;
            },
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($downloadAborted) {
            throw new RuntimeException('RESPONSE_TOO_LARGE: Response size exceeded limit of 5MB.');
        }

        if ($response === false) {
            throw new RuntimeException('CURL_ERROR: '.$error);
        }

        $headers = substr($response, 0, $headerSize);
        $body = substr($response, $headerSize);

        // Bounded response size check
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('RESPONSE_TOO_LARGE: Response size exceeded limit of 5MB.');
        }

        // Handle redirects with independent re-validation and re-pinning
        if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
            if (preg_match('/^Location:\s*(.+)$/im', $headers, $matches)) {
                $location = trim($matches[1]);
                if (! str_starts_with($location, 'http://') && ! str_starts_with($location, 'https://')) {
                    $parsed = parse_url($url);
                    $base = $parsed['scheme'].'://'.$parsed['host'].(isset($parsed['port']) ? ':'.$parsed['port'] : '');
                    $location = rtrim($base, '/').'/'.ltrim($location, '/');
                }

                // Re-validate and re-pin redirect target before following
                return self::safeFetch($location, $redirectDepth + 1);
            }
        }

        return [
            'status' => $httpCode,
            'body' => $body,
            'url' => $url,
            'content_type' => $contentType ?: 'text/html',
        ];
    }
}
