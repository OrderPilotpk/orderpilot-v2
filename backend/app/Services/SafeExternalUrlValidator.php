<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

class SafeExternalUrlValidator
{
    private const MAX_REDIRECTS = 3;
    private const MAX_RESPONSE_BYTES = 5242880; // 5 MB
    private const TIMEOUT_SECONDS = 10;

    /**
     * Validate a URL against SSRF vulnerabilities.
     * Returns true if safe, throws InvalidArgumentException if unsafe.
     */
    public static function validate(string $url): bool
    {
        $parsed = parse_url($url);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new InvalidArgumentException("SSRF_BLOCKED: Invalid URL format.");
        }

        $scheme = strtolower($parsed['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException("SSRF_BLOCKED: Scheme '{$scheme}' is not allowed. Only HTTP and HTTPS are permitted.");
        }

        $host = strtolower($parsed['host']);

        // Check against known loopback / metadata hostnames
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || $host === 'metadata.google.internal' || $host === 'instance-data') {
            throw new InvalidArgumentException("SSRF_BLOCKED: Hostname '{$host}' is prohibited.");
        }

        // Resolve DNS to IP addresses
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($ips) && !filter_var($host, FILTER_VALIDATE_IP)) {
            $resolvedIps = [];
            foreach ($ips as $record) {
                if (!empty($record['ip'])) {
                    $resolvedIps[] = $record['ip'];
                }
                if (!empty($record['ipv6'])) {
                    $resolvedIps[] = $record['ipv6'];
                }
            }
            $ips = $resolvedIps;
        }

        if (empty($ips)) {
            // Fallback to gethostbynamel
            $records = @gethostbynamel($host);
            $ips = $records ?: (filter_var($host, FILTER_VALIDATE_IP) ? [$host] : []);
        }

        if (empty($ips)) {
            throw new InvalidArgumentException("SSRF_BLOCKED: Could not resolve IP for host '{$host}'.");
        }

        foreach ($ips as $ip) {
            self::validateIp($ip);
        }

        return true;
    }

    /**
     * Validate an IP address to ensure it is public and non-reserved.
     */
    public static function validateIp(string $ip): void
    {
        // Check IPv4 / IPv6 validation flags
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) {
            throw new InvalidArgumentException("SSRF_BLOCKED: IP address '{$ip}' belongs to a private, loopback, or reserved range.");
        }

        // Explicit check for cloud metadata IP 169.254.169.254 or link-local 169.254.x.x
        if (str_starts_with($ip, '169.254.')) {
            throw new InvalidArgumentException("SSRF_BLOCKED: Link-local/Cloud Metadata IP '{$ip}' is prohibited.");
        }

        // Explicit check for IPv6 loopback and link-local
        if ($ip === '::1' || str_starts_with(strtolower($ip), 'fe80:') || str_starts_with(strtolower($ip), 'fc00:') || str_starts_with(strtolower($ip), 'fd00:')) {
            throw new InvalidArgumentException("SSRF_BLOCKED: IPv6 address '{$ip}' is prohibited.");
        }
    }

    /**
     * Safely fetch a public URL with SSRF checks, redirect validation, and size bounding.
     */
    public static function safeFetch(string $url, int $redirectDepth = 0): array
    {
        if ($redirectDepth > self::MAX_REDIRECTS) {
            throw new RuntimeException("SSRF_BLOCKED: Exceeded maximum allowed redirects (" . self::MAX_REDIRECTS . ").");
        }

        self::validate($url);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, // Manual redirect validation
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'OrderPilot-KnowledgeIngest/2.0',
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException("CURL_ERROR: " . $error);
        }

        $headers = substr($response, 0, $headerSize);
        $body = substr($response, $headerSize);

        // Bounded response size check
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException("RESPONSE_TOO_LARGE: Response size exceeded limit of 5MB.");
        }

        // Handle redirects with re-validation
        if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
            if (preg_match('/^Location:\s*(.+)$/im', $headers, $matches)) {
                $location = trim($matches[1]);
                if (!str_starts_with($location, 'http://') && !str_starts_with($location, 'https://')) {
                    $parsed = parse_url($url);
                    $base = $parsed['scheme'] . '://' . $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
                    $location = rtrim($base, '/') . '/' . ltrim($location, '/');
                }

                // Re-validate redirect target before fetching
                return self::safeFetch($location, $redirectDepth + 1);
            }
        }

        return [
            'status' => $httpCode,
            'body' => $body,
            'url' => $url,
        ];
    }
}
