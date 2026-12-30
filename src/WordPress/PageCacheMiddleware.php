<?php

declare(strict_types=1);

namespace AtlasCache\WordPress;

use AtlasCache\Cache\CacheKeyGenerator;
use AtlasCache\Config\SettingsRepository;
use AtlasCache\Debug\Logger;
use AtlasCache\Request\RequestPolicy;
use AtlasCache\Request\ResponsePolicy;
use AtlasCache\Storage\CacheStorageInterface;
use AtlasCache\Support\ClockInterface;
use Throwable;

final class PageCacheMiddleware
{
    private SettingsRepository $settings;
    private CacheKeyGenerator $cacheKeyGenerator;
    private CacheStorageInterface $storage;
    private RequestPolicy $requestPolicy;
    private ResponsePolicy $responsePolicy;
    private Logger $logger;
    private ClockInterface $clock;
    private bool $bufferStarted = false;

    public function __construct(
        SettingsRepository $settings,
        CacheKeyGenerator $cacheKeyGenerator,
        CacheStorageInterface $storage,
        RequestPolicy $requestPolicy,
        ResponsePolicy $responsePolicy,
        Logger $logger,
        ClockInterface $clock
    ) {
        $this->settings = $settings;
        $this->cacheKeyGenerator = $cacheKeyGenerator;
        $this->storage = $storage;
        $this->requestPolicy = $requestPolicy;
        $this->responsePolicy = $responsePolicy;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    public function maybeStartBuffer(): void
    {
        if (!$this->settings->isEnabled()) {
            return;
        }

        if ($this->bufferStarted || is_admin() || wp_doing_ajax() || wp_is_json_request()) {
            return;
        }

        if (defined('REST_REQUEST') && REST_REQUEST) {
            return;
        }

        if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
            return;
        }

        if (defined('DOING_CRON') && DOING_CRON) {
            return;
        }

        if (is_preview()) {
            return;
        }

        if (is_singular()) {
            $post = get_queried_object();
            if (!$post instanceof \WP_Post || $post->post_password !== '' || !is_post_publicly_viewable($post)) {
                $this->debugHeader('BYPASS', 'ProtectedContent');
                return;
            }
        }

        $settings = $this->settings->all();
        $excludedPostTypes = $settings['excluded_post_types'];
        if ($excludedPostTypes !== [] && (is_singular($excludedPostTypes)
            || is_post_type_archive($excludedPostTypes)
            || (in_array('post', $excludedPostTypes, true) && is_home()))) {
            $this->debugHeader('BYPASS', 'ExcludedPostType');
            return;
        }
        $taxonomy = '';
        if (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            $taxonomy = $term instanceof \WP_Term ? $term->taxonomy : '';
            if ($taxonomy === '' || in_array($taxonomy, $settings['excluded_taxonomies'], true)) {
                $this->debugHeader('BYPASS', 'ExcludedTaxonomy');
                return;
            }
        }
        $reason = $this->requestPolicy->bypassReason($settings, $_SERVER, $_COOKIE, false, $this->allowedHosts());
        if ($reason !== null) {
            $this->debugHeader('BYPASS', $reason);
            $this->maybeLog('bypass', $reason . ' ' . $this->currentUri());
            return;
        }

        $this->bufferStarted = true;
        ob_start(function (string $html) use ($settings, $taxonomy): string {
            return $this->storeResponse($html, $settings, $taxonomy);
        });
    }

    public function shutdown(): void
    {
        // The output buffer callback performs the actual write when PHP flushes buffers.
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function storeResponse(string $html, array $settings, string $taxonomy): string
    {
        $responseHeaders = headers_list();
        $reason = $this->responsePolicy->bypassReason($this->statusCode(), $responseHeaders, $html);
        if ($reason !== null) {
            $detail = '';
            if ($reason === 'PrivateHeaders') {
                $detail = $this->privateCacheControlValue($responseHeaders);
                if ($detail !== '' && $this->requestPolicy->isRefreshRequest($settings, $_SERVER) && !headers_sent()) {
                    header('X-Atlas-Cache-Blocked-By: ' . $detail);
                }
            }
            $this->debugHeader('BYPASS', $reason);
            $this->maybeLog('bypass', $reason . ($detail !== '' ? ' Cache-Control=' . $detail : '') . ' ' . $this->currentUri(), $settings);
            return $html;
        }

        try {
            $host = (string) ($_SERVER['HTTP_HOST'] ?? parse_url(home_url('/'), PHP_URL_HOST) ?: 'localhost');
            $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            if ($path === '') {
                $path = '/';
            }
            $language = $this->language();
            $key = $this->cacheKeyGenerator->generate($host, $path, $language, 'public');
            $now = $this->clock->now();
            $dropInStatus = $this->responseHeader('X-Atlas-Cache');
            $dropInReason = $this->responseHeader('X-Atlas-Cache-Reason');

            $url = home_url($path);
            $metadata = [
                'url' => $url,
                'host' => $host,
                'path' => $path,
                'language' => $language,
                'variant' => 'public',
                'generated_at' => gmdate('c', $now),
                'status' => $this->statusCode(),
                'content_type' => 'text/html',
                'post_type' => $this->currentPostType(),
                'taxonomy' => $taxonomy,
                'hash' => 'sha256:' . hash('sha256', $html),
                'cache_key' => $key->debugKey(),
                'version' => ATLAS_CACHE_VERSION,
            ];

            $this->storage->write($key, $html, $metadata);
            $this->debugHeader('MISS', 'Stored');
            $this->debugDropInHeaders($dropInStatus, $dropInReason, $settings);
            $this->maybeLog('store', 'url=' . $url . ' key=' . $key->debugKey() . $this->formatDropInLog($dropInStatus, $dropInReason), $settings);

            if ($this->frontendDebugActive($settings)) {
                $html .= "\n<!-- Atlas Cache: MISS; stored=" . esc_html(gmdate('c', $now)) . '; key=' . esc_html($key->debugKey()) . " -->";
            }
        } catch (Throwable $exception) {
            $this->debugHeader('BYPASS', 'StorageError');
            $this->maybeLog('error', $exception->getMessage(), $settings);
        }

        return $html;
    }

    private function currentPostType(): string
    {
        if (is_home()) {
            return 'post';
        }

        if (is_singular()) {
            $postType = get_post_type(get_queried_object_id());
            return is_string($postType) ? $postType : '';
        }

        if (is_post_type_archive()) {
            $object = get_queried_object();
            return $object instanceof \WP_Post_Type ? $object->name : '';
        }

        return '';
    }

    /**
     * Hosts the cache is allowed to key entries under. Matches RuntimeConfigWriter's
     * allowed_hosts so the buffered/write path and the advanced-cache.php read path treat
     * an unrecognised Host header the same way.
     *
     * @return list<string>
     */
    private function allowedHosts(): array
    {
        $hosts = [
            $this->hostFromUrl(home_url('/')),
            $this->hostFromUrl(site_url('/')),
        ];

        return array_values(array_unique(array_filter($hosts, static fn (string $host): bool => $host !== '')));
    }

    private function hostFromUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    private function statusCode(): int
    {
        $status = http_response_code();

        return is_int($status) ? $status : 200;
    }

    private function currentUri(): string
    {
        return (string) ($_SERVER['REQUEST_URI'] ?? '/');
    }

    private function language(): string
    {
        // The drop-in cannot call Polylang before WordPress bootstraps.
        // Keep the first implementation consistent; language-specific URL paths
        // still produce separate cache files through the path part of the key.
        return 'default';
    }

    /**
     * @param array<string, mixed>|null $settings
     */
    private function maybeLog(string $event, string $message, ?array $settings = null): void
    {
        $settings = $settings ?? $this->settings->all();
        if (!empty($settings['debug_log'])) {
            $this->logger->log($event, $message);
        }
    }

    private function debugHeader(string $status, string $reason): void
    {
        if (headers_sent()) {
            return;
        }

        header('X-Atlas-Cache: ' . $status);

        $settings = $this->settings->all();
        if (!empty($settings['debug_headers'])) {
            header('X-Atlas-Cache-Reason: ' . $reason);
        }
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function debugDropInHeaders(string $status, string $reason, array $settings): void
    {
        if (headers_sent() || empty($settings['debug_headers']) || $status === '') {
            return;
        }

        header('X-Atlas-Cache-Dropin: ' . $status);
        if ($reason !== '') {
            header('X-Atlas-Cache-Dropin-Reason: ' . $reason);
        }
    }

    private function formatDropInLog(string $status, string $reason): string
    {
        if ($status === '') {
            return '';
        }

        return ' dropin=' . $status . ($reason !== '' ? '/' . $reason : '');
    }

    private function responseHeader(string $name): string
    {
        $needle = strtolower($name) . ':';
        foreach (headers_list() as $header) {
            $header = (string) $header;
            if (strpos(strtolower($header), $needle) === 0) {
                return trim(substr($header, strlen($needle)));
            }
        }

        return '';
    }

    /** @param list<string> $headers */
    private function privateCacheControlValue(array $headers): string
    {
        foreach ($headers as $header) {
            $lower = strtolower($header);
            if (strpos($lower, 'cache-control:') !== 0) {
                continue;
            }

            if (strpos($lower, 'private') !== false || strpos($lower, 'no-store') !== false) {
                $value = trim(substr($header, strlen('cache-control:')));
                $value = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value));

                return mb_substr($value, 0, 160);
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function frontendDebugActive(array $settings): bool
    {
        if (empty($settings['frontend_debug_enabled']) || empty($settings['frontend_debug_enabled_at'])) {
            return false;
        }

        $expiresAt = (int) $settings['frontend_debug_enabled_at'] + ((int) $settings['frontend_debug_expires_after_days'] * DAY_IN_SECONDS);

        return $expiresAt > time();
    }
}
