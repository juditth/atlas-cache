<?php

declare(strict_types=1);

namespace AtlasCache\Request;

final class RequestPolicy
{
    /** Compile a full-path glob. Only * is special and it can span multiple path segments. */
    public static function wildcardRegex(string $pattern): string
    {
        $parts = explode('*', rtrim($pattern, '/'));
        $regex = '~\A' . preg_quote(array_shift($parts), '~');
        $suffix = array_pop($parts);
        foreach ($parts as $part) {
            if ($part !== '') {
                // Commit to the earliest match so multiple stars cannot cause nested backtracking.
                $regex .= '(?>.*?' . preg_quote($part, '~') . ')';
            }
        }

        return $regex . '.*' . preg_quote($suffix, '~') . '/?\z~i';
    }

    /** Match saved rules only. Keep in sync with the standalone drop-in.
     * @param list<string> $patterns
     */
    public static function isExcludedUrl(string $uri, array $patterns): bool
    {
        $path = rtrim((string) parse_url($uri, PHP_URL_PATH), '/') . '/';
        foreach ($patterns as $pattern) {
            if ($pattern === '') {
                continue;
            }
            if (str_contains($pattern, '*')) {
                if (preg_match(self::wildcardRegex($pattern), $path) !== 0) {
                    return true;
                }
            } elseif (str_starts_with($pattern, 'page_id=') && ctype_digit(substr($pattern, 8))) {
                if (preg_match('~[?&]page_id=0*' . substr($pattern, 8) . '(?:&|$)~i', $uri)) {
                    return true;
                }
            } elseif (str_starts_with($pattern, '=/')) {
                if (strcasecmp($path, substr($pattern, 1)) === 0) {
                    return true;
                }
            } elseif (stripos($uri, $pattern) !== false || (str_ends_with($pattern, '/') && stripos($path, $pattern) !== false)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, string> $server
     * @param array<string, mixed> $cookies
     * @param list<string> $allowedHosts
     */
    public function bypassReason(array $settings, array $server, array $cookies, bool $wordpressAdmin = false, array $allowedHosts = []): ?string
    {
        if (empty($settings['enabled'])) {
            return 'Disabled';
        }

        if ($allowedHosts !== [] && !$this->hostAllowed((string) ($server['HTTP_HOST'] ?? ''), $allowedHosts)) {
            return 'HostMismatch';
        }

        if (self::isExcludedUrl((string) ($server['REQUEST_URI'] ?? '/'), $settings['excluded_url_patterns'] ?? [])) {
            return 'ExcludedUrl';
        }

        // A Markdown representation must never receive the cached HTML response.
        if (stripos((string) ($server['HTTP_ACCEPT'] ?? ''), 'markdown') !== false) {
            return 'Markdown';
        }

        if ($this->isRefreshRequest($settings, $server)) {
            return null;
        }

        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return 'PostRequest';
        }

        if ($wordpressAdmin || $this->pathStartsWith((string) ($server['REQUEST_URI'] ?? '/'), ['/wp-admin', '/wp-login.php'])) {
            return 'Admin';
        }

        if (isset($server['HTTP_X_REQUESTED_WITH']) && strtolower((string) $server['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            return 'Ajax';
        }

        if (!$this->queryStringAllowed((string) ($server['QUERY_STRING'] ?? ''), $settings['query_string_whitelist'] ?? [])) {
            return 'QueryString';
        }

        foreach ($cookies as $name => $value) {
            $name = (string) $name;
            foreach (($settings['sensitive_cookies'] ?? []) as $prefix) {
                $prefix = (string) $prefix;
                if ($prefix !== '' && strpos($name, $prefix) === 0) {
                    return strpos($name, 'wordpress_logged_in_') === 0 ? 'LoggedIn' : 'SensitiveCookie';
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $server
     */
    public function isRefreshRequest(array $settings, array $server): bool
    {
        $token = (string) ($settings['refresh_token'] ?? '');
        $requestToken = isset($server['HTTP_X_ATLAS_CACHE_REFRESH_TOKEN'])
            ? (string) wp_unslash($server['HTTP_X_ATLAS_CACHE_REFRESH_TOKEN'])
            : '';

        return $token !== '' && $requestToken !== '' && hash_equals($token, $requestToken);
    }

    /**
     * @param list<string> $allowedHosts
     */
    private function hostAllowed(string $host, array $allowedHosts): bool
    {
        $host = strtolower($host);
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;

        return in_array($host, $allowedHosts, true);
    }

    /**
     * @param list<string> $prefixes
     */
    private function pathStartsWith(string $uri, array $prefixes): bool
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';

        foreach ($prefixes as $prefix) {
            if (stripos($path, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $whitelist
     */
    private function queryStringAllowed(string $queryString, $whitelist): bool
    {
        if ($queryString === '') {
            return true;
        }

        if (!is_array($whitelist) || $whitelist === []) {
            return false;
        }

        parse_str($queryString, $query);
        foreach (array_keys($query) as $key) {
            if (!in_array((string) $key, $whitelist, true)) {
                return false;
            }
        }

        return true;
    }
}
