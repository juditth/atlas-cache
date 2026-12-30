<?php

declare(strict_types=1);

namespace AtlasCache\Admin;

use AtlasCache\Cache\CacheKeyGenerator;
use AtlasCache\Config\RuntimeConfigWriter;
use AtlasCache\Config\BrowserCacheGroups;
use AtlasCache\Config\SettingsRepository;
use AtlasCache\Debug\Logger;
use AtlasCache\DropIn\DropInInstaller;
use AtlasCache\Queue\QueueRepository;
use AtlasCache\Queue\QueueWorker;
use AtlasCache\Storage\CacheStorageInterface;
use AtlasCache\WordPress\CacheWarmupPriorityResolver;
use AtlasCache\WordPress\CompressionProbe;
use AtlasCache\WordPress\HtaccessBrowserCacheRules;
use AtlasCache\WordPress\SitemapUrlCollector;
use AtlasCache\WordPress\WpConfigEditor;
use RuntimeException;

final class AdminMenu
{
    private SettingsRepository $settings;
    private CacheStorageInterface $storage;
    private RuntimeConfigWriter $runtimeConfigWriter;
    private DropInInstaller $dropInInstaller;
    private QueueRepository $queue;
    private QueueWorker $worker;
    private Logger $logger;
    private CacheWarmupPriorityResolver $priorityResolver;
    private HtaccessBrowserCacheRules $htaccessRules;
    private CompressionProbe $compressionProbe;
    private SitemapUrlCollector $sitemapUrlCollector;
    private WpConfigEditor $wpConfigEditor;
    private CacheKeyGenerator $cacheKeyGenerator;

    public function __construct(
        SettingsRepository $settings,
        CacheStorageInterface $storage,
        RuntimeConfigWriter $runtimeConfigWriter,
        DropInInstaller $dropInInstaller,
        QueueRepository $queue,
        QueueWorker $worker,
        Logger $logger,
        CacheWarmupPriorityResolver $priorityResolver,
        HtaccessBrowserCacheRules $htaccessRules,
        SitemapUrlCollector $sitemapUrlCollector,
        WpConfigEditor $wpConfigEditor,
        CompressionProbe $compressionProbe,
        CacheKeyGenerator $cacheKeyGenerator
    ) {
        $this->settings = $settings;
        $this->storage = $storage;
        $this->runtimeConfigWriter = $runtimeConfigWriter;
        $this->dropInInstaller = $dropInInstaller;
        $this->queue = $queue;
        $this->worker = $worker;
        $this->logger = $logger;
        $this->priorityResolver = $priorityResolver;
        $this->htaccessRules = $htaccessRules;
        $this->compressionProbe = $compressionProbe;
        $this->cacheKeyGenerator = $cacheKeyGenerator;
        $this->sitemapUrlCollector = $sitemapUrlCollector;
        $this->wpConfigEditor = $wpConfigEditor;
    }

    public function register(): void
    {
        add_menu_page('Atlas Cache', 'Atlas Cache', 'manage_options', 'atlas-cache-tools', [$this, 'tools'], 'dashicons-performance', 58);
        add_submenu_page('atlas-cache-tools', __('Tools', 'atlas-cache'), __('Tools', 'atlas-cache'), 'manage_options', 'atlas-cache-tools', [$this, 'tools']);
        add_submenu_page('atlas-cache-tools', __('Settings', 'atlas-cache'), __('Settings', 'atlas-cache'), 'manage_options', 'atlas-cache-settings', [$this, 'settings']);
        add_submenu_page('atlas-cache-tools', __('Cache rules', 'atlas-cache'), __('Cache rules', 'atlas-cache'), 'manage_options', 'atlas-cache-rules', [$this, 'rules']);
        add_submenu_page('atlas-cache-tools', __('Queue', 'atlas-cache'), __('Queue', 'atlas-cache'), 'manage_options', 'atlas-cache-queue', [$this, 'queue']);
        add_submenu_page('atlas-cache-tools', __('Log', 'atlas-cache'), __('Log', 'atlas-cache'), 'manage_options', 'atlas-cache-log', [$this, 'log']);
        add_submenu_page('atlas-cache-tools', __('Diagnostics', 'atlas-cache'), __('Diagnostics', 'atlas-cache'), 'manage_options', 'atlas-cache-diagnostics', [$this, 'diagnostics']);

        // WordPress requires the parent slug to be registered first; display Tools before Diagnostics.
        global $submenu;
        // WordPress does not create these submenu entries without manage_options.
        if (!is_array($submenu['atlas-cache-tools'] ?? null) || count($submenu['atlas-cache-tools']) < 2) {
            return;
        }
        $toolsItem = array_shift($submenu['atlas-cache-tools']);
        array_splice($submenu['atlas-cache-tools'], -1, 0, [$toolsItem]);
    }

    public function enqueueAssets(string $hook): void
    {
        if (strpos($hook, 'atlas-cache') === false) {
            return;
        }

        wp_enqueue_style(
            'atlas-cache-ui',
            ATLAS_CACHE_URL . 'assets/atlas-admin.css',
            ['dashicons'],
            (string) filemtime(ATLAS_CACHE_DIR . 'assets/atlas-admin.css')
        );
        wp_enqueue_style(
            'atlas-cache-admin',
            ATLAS_CACHE_URL . 'assets/admin.css',
            [],
            (string) filemtime(ATLAS_CACHE_DIR . 'assets/admin.css')
        );
    }

    public function registerAdminBar(\WP_Admin_Bar $adminBar): void
    {
        if (!current_user_can('manage_options') || !is_admin_bar_showing()) {
            return;
        }

        $adminBar->add_node([
            'id' => 'atlas-cache',
            'title' => 'Atlas Cache',
            'href' => admin_url('admin.php?page=atlas-cache-tools'),
        ]);

        $cacheEnabled = $this->settings->isEnabled();
        $currentUrl = $cacheEnabled ? $this->currentCacheTargetUrl() : '';
        if ($currentUrl !== '') {
            $adminBar->add_node([
                'id' => 'atlas-cache-revalidate-page',
                'parent' => 'atlas-cache',
                'title' => __('Revalidate page', 'atlas-cache'),
                'href' => $this->toolbarActionUrl('revalidate-page', $currentUrl, $this->currentRequestUrl()),
            ]);
            $adminBar->add_node([
                'id' => 'atlas-cache-purge-page',
                'parent' => 'atlas-cache',
                'title' => __('Purge page', 'atlas-cache'),
                'href' => $this->toolbarActionUrl('purge-page', $currentUrl, $this->currentRequestUrl()),
            ]);
        }

        if ($cacheEnabled) {
            $adminBar->add_node([
                'id' => 'atlas-cache-revalidate-site',
                'parent' => 'atlas-cache',
                'title' => __('Revalidate site', 'atlas-cache'),
                'href' => $this->toolbarActionUrl('revalidate-site', '', $this->currentRequestUrl()),
            ]);
        }
        $adminBar->add_node([
            'id' => 'atlas-cache-purge-all',
            'parent' => 'atlas-cache',
            'title' => __('Purge site', 'atlas-cache'),
            'href' => $this->toolbarActionUrl('purge-all', '', $this->currentRequestUrl()),
            'meta' => [
                'onclick' => 'return confirm(' . wp_json_encode(__('Purge all site cache now and queue a rebuild if cache is enabled?', 'atlas-cache'), JSON_HEX_TAG | JSON_HEX_QUOT) . ');',
            ],
        ]);
        $adminBar->add_node([
            'id' => 'atlas-cache-queue',
            'parent' => 'atlas-cache',
            'title' => __('Queue', 'atlas-cache'),
            'href' => admin_url('admin.php?page=atlas-cache-queue'),
        ]);
        $adminBar->add_node([
            'id' => 'atlas-cache-settings',
            'parent' => 'atlas-cache',
            'title' => __('Settings', 'atlas-cache'),
            'href' => admin_url('admin.php?page=atlas-cache-settings'),
        ]);
    }

    public function handleToolbarAction(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to run Atlas Cache actions.', 'atlas-cache'));
        }

        check_admin_referer('atlas_cache_toolbar');

        $tool = isset($_GET['atlas_cache_tool']) ? sanitize_key((string) wp_unslash($_GET['atlas_cache_tool'])) : '';
        $url = isset($_GET['atlas_cache_url']) ? esc_url_raw((string) wp_unslash($_GET['atlas_cache_url'])) : '';
        if ($url !== '' && !$this->isCacheablePublicUrl($url)) {
            $url = '';
        }

        if ($url !== '' && $tool === 'revalidate-page' && $this->settings->isEnabled()) {
            $this->queue->enqueueUrl($url, 1, 'revalidate');
            $this->logger->log('revalidate', 'Queued page revalidate: ' . $url);
        }

        if ($url !== '' && $tool === 'purge-page' && $this->settings->isEnabled()) {
            try {
                $this->purgePage($url);
            } catch (RuntimeException $exception) {
                wp_die(esc_html('Page purge failed: ' . $exception->getMessage()));
            }
        }

        if ($tool === 'revalidate-site') {
            $this->queueSitemapRevalidation('Toolbar sitemap revalidate');
        }

        if ($tool === 'purge-all') {
            try {
                $this->purgeSite();
            } catch (RuntimeException $exception) {
                wp_die(esc_html('Site purge failed: ' . $exception->getMessage()));
            }
        }

        $redirect = isset($_GET['atlas_cache_redirect']) ? esc_url_raw((string) wp_unslash($_GET['atlas_cache_redirect'])) : '';
        wp_safe_redirect($redirect !== '' ? $redirect : admin_url('admin.php?page=atlas-cache-tools'));
        exit;
    }

    public function handleActions(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['atlas_cache_save_settings'])) {
            check_admin_referer('atlas_cache_save_settings');
            $this->saveSettings();
            wp_safe_redirect(add_query_arg('atlas-cache-updated', '1', wp_get_referer() ?: admin_url('admin.php?page=atlas-cache-settings')));
            exit;
        }

        if (isset($_POST['atlas_cache_save_browser_cache'])) {
            check_admin_referer('atlas_cache_save_browser_cache');
            $saved = $this->saveBrowserCacheSettings();
            wp_safe_redirect(add_query_arg(
                $saved ? 'atlas-cache-updated' : 'atlas-cache-browser-error',
                '1',
                admin_url('admin.php?page=atlas-cache-settings&tab=browser-cache')
            ));
            exit;
        }

        if (isset($_POST['atlas_cache_save_rules'])) {
            check_admin_referer('atlas_cache_save_rules');
            $this->saveRules();
            wp_safe_redirect(add_query_arg('atlas-cache-updated', '1', wp_get_referer() ?: admin_url('admin.php?page=atlas-cache-rules')));
            exit;
        }

        if (isset($_POST['atlas_cache_tool'])) {
            check_admin_referer('atlas_cache_tools');
            $this->runTool((string) $_POST['atlas_cache_tool']);
            wp_safe_redirect(add_query_arg(['atlas-cache-updated' => '1', 'atlas-cache-tool' => '1'], wp_get_referer() ?: admin_url('admin.php?page=atlas-cache-tools')));
            exit;
        }
    }

    public function settings(): void
    {
        $settings = $this->settings->all();
        $this->header(__('Control how public pages and static files are cached.', 'atlas-cache'));
        $this->notice();
        $tab = isset($_GET['tab']) && sanitize_key((string) $_GET['tab']) === 'browser-cache' ? 'browser-cache' : 'general';
        echo '<nav class="aa-nav" aria-label="' . esc_attr__('Settings tabs', 'atlas-cache') . '">';
        echo '<a' . ($tab === 'general' ? ' aria-current="page"' : '') . ' href="' . esc_url(admin_url('admin.php?page=atlas-cache-settings')) . '">' . esc_html__('General', 'atlas-cache') . '</a>';
        echo '<a' . ($tab === 'browser-cache' ? ' aria-current="page"' : '') . ' href="' . esc_url(admin_url('admin.php?page=atlas-cache-settings&tab=browser-cache')) . '">' . esc_html__('Browser cache', 'atlas-cache') . '</a>';
        echo '</nav>';
        if ($tab === 'browser-cache') {
            $this->browserCacheSettings($settings);
            $this->footer();
            return;
        }
        echo '<form method="post" class="atlas-cache-form">';
        wp_nonce_field('atlas_cache_save_settings');
        echo '<input type="hidden" name="atlas_cache_save_settings" value="1">';
        echo '<details class="aa-section" open><summary><span class="dashicons dashicons-performance" aria-hidden="true"></span>' . esc_html__('Page cache', 'atlas-cache') . '</summary><div class="aa-body">';
        $this->checkbox('enabled', __('Enable cache', 'atlas-cache'), $settings, false, __('Store public HTML and serve it to visitors who are signed out.', 'atlas-cache'));
        $this->number('ttl', __('Cache lifetime (seconds)', 'atlas-cache'), $settings, 60, 31536000, __('How long a cached page stays fresh.', 'atlas-cache'));
        $this->checkbox('stale_while_revalidate', __('Serve pages during refresh', 'atlas-cache'), $settings, false, __('Show the last cached version while a new one is generated.', 'atlas-cache'));
        echo '</div></details>';
        echo '<details class="aa-section"><summary><span class="dashicons dashicons-update" aria-hidden="true"></span>' . esc_html__('Background updates', 'atlas-cache') . '</summary><div class="aa-body">';
        $this->number('site_revalidation_days', __('Refresh interval (days)', 'atlas-cache'), $settings, 1, 365, __('Queue all public pages for a refresh at this interval.', 'atlas-cache'));
        $this->number('worker_batch_size', __('URLs per run', 'atlas-cache'), $settings, 1, 50, __('How many queued URLs the worker may process in one run.', 'atlas-cache'));
        $this->number('content_change_debounce_minutes', __('Delay after edits (minutes)', 'atlas-cache'), $settings, 0, 1440, __('Wait this long after the last edit before refreshing the page.', 'atlas-cache'));
        echo '</div></details>';
        $this->renderPostTypePriorityTable($settings);
        echo '<details class="aa-section"><summary><span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>' . esc_html__('Diagnostics and logs', 'atlas-cache') . '</summary><div class="aa-body">';
        $this->checkbox('debug_headers', __('Debug HTTP headers', 'atlas-cache'), $settings, false, __('The basic X-Atlas-Cache status header is always sent. Enable this to add detailed reason, key and age headers.', 'atlas-cache'));
        $this->renderCacheStatusLegend();
        $this->checkbox('frontend_debug_enabled', __('Frontend debug comment', 'atlas-cache'), $settings, false, __('Adds a diagnostic HTML comment to public pages. Use temporarily only.', 'atlas-cache'));
        $this->number('frontend_debug_expires_after_days', __('Auto-disable frontend debug after days', 'atlas-cache'), $settings, 1, 365, __('Public HTML debug output turns itself off after this time. Default is 14 days.', 'atlas-cache'));
        $this->checkbox('debug_log', __('File debug log', 'atlas-cache'), $settings, false, sprintf(
            /* translators: %s is the absolute directory path for daily cache logs. */
            __('Writes STORE, BYPASS, PURGE and REVALIDATE events to daily log files in %s', 'atlas-cache'),
            $this->logger->directory()
        ));
        $this->number('debug_log_retention_days', __('Delete logs older than days', 'atlas-cache'), $settings, 1, 365, __('Older log files are deleted during scheduled cleanup.', 'atlas-cache'));
        echo '</div></details>';
        submit_button();
        echo '</form>';
        $this->footer();
    }

    /** @param array<string, mixed> $settings */
    private function browserCacheSettings(array $settings): void
    {
        echo '<form method="post" class="atlas-cache-panel atlas-cache-form">';
        wp_nonce_field('atlas_cache_save_browser_cache');
        echo '<input type="hidden" name="atlas_cache_save_browser_cache" value="1">';
        echo '<h2>' . esc_html__('Static file browser cache', 'atlas-cache') . '</h2>';
        echo '<p>' . esc_html__('Set how long browsers may reuse each file type. Zero adds no Atlas Cache rule for that type; existing server settings can still apply. HTML page caching is controlled by TTL on the General tab.', 'atlas-cache') . '</p>';
        echo '<p>' . esc_html__('These rules apply through the Atlas Cache block in an existing .htaccess file on Apache or LiteSpeed. Install the block under Tools. nginx does not use .htaccess.', 'atlas-cache') . '</p>';
        echo '<p>' . esc_html__('On Apache, Atlas Cache also adds a gzip fallback if the homepage does not already report compression. If the check fails, gzip rules are not added.', 'atlas-cache') . '</p>';
        echo '<div class="atlas-cache-resource-grid">';
        $days = BrowserCacheGroups::normalize($settings['browser_cache_days'] ?? []);
        $labels = [
            'stylesheets' => [__('Stylesheets', 'atlas-cache'), __('CSS files.', 'atlas-cache')],
            'javascript' => [__('JavaScript', 'atlas-cache'), __('Scripts and WebAssembly.', 'atlas-cache')],
            'images' => [__('Images', 'atlas-cache'), __('Photos, graphics and icons.', 'atlas-cache')],
            'fonts' => [__('Fonts', 'atlas-cache'), __('Web fonts.', 'atlas-cache')],
            'media' => [__('Audio and video', 'atlas-cache'), __('Playable media files.', 'atlas-cache')],
            'documents' => [__('Documents', 'atlas-cache'), __('Downloads such as PDF and office files.', 'atlas-cache')],
        ];
        foreach (BrowserCacheGroups::all() as $key => $group) {
            echo '<div class="atlas-cache-resource-card">';
            echo '<label class="atlas-cache-label" for="atlas-cache-' . esc_attr($key) . '">' . esc_html($labels[$key][0]) . '</label>';
            echo '<p class="description">' . esc_html($labels[$key][1]) . '</p>';
            echo '<p><code>' . esc_html(str_replace('|', ', ', $group['extensions'])) . '</code></p>';
            echo '<input id="atlas-cache-' . esc_attr($key) . '" type="number" class="small-text" name="browser_cache_days[' . esc_attr($key) . ']" value="' . esc_attr((string) $days[$key]) . '" min="0" max="365" step="1"> ' . esc_html__('days', 'atlas-cache');
            echo '</div>';
        }
        echo '</div>';
        submit_button();
        echo '</form>';
    }

    private function saveBrowserCacheSettings(): bool
    {
        $settings = $this->settings->all();
        $raw = isset($_POST['browser_cache_days']) && is_array($_POST['browser_cache_days'])
            ? wp_unslash($_POST['browser_cache_days'])
            : [];
        $settings['browser_cache_days'] = BrowserCacheGroups::normalize($raw);
        $this->settings->save($settings);
        if ($this->htaccessRules->isInstalled()) {
            try {
                $this->htaccessRules->install($settings['browser_cache_days'], $this->shouldUseGzipFallback());
                delete_transient('atlas_cache_compression_status');
            } catch (RuntimeException $exception) {
                update_option('atlas_cache_diagnostics', ['last_error' => $exception->getMessage()], false);
                return false;
            }
        }

        return true;
    }

    public function rules(): void
    {
        $settings = $this->settings->all();
        $this->header(__('Cache rules', 'atlas-cache'));
        $this->notice();
        echo '<form method="post" class="atlas-cache-panel atlas-cache-form">';
        wp_nonce_field('atlas_cache_save_rules');
        echo '<input type="hidden" name="atlas_cache_save_rules" value="1">';
        $this->textarea('excluded_url_patterns', __('Excluded URL patterns', 'atlas-cache'), $settings, __('One rule per line. Use * for any part of a path, including slashes, e.g. */archive/*. Rules without * match as before. Sitemap and WooCommerce rules are added once at installation. Update them here if the URLs change.', 'atlas-cache'));
        $this->textarea('sensitive_cookies', __('Sensitive cookies', 'atlas-cache'), $settings, __('Cookie prefixes that force BYPASS, such as login, cart and session cookies.', 'atlas-cache'));
        $this->textarea('query_string_whitelist', __('Allowed query parameters', 'atlas-cache'), $settings, __('By default, query strings bypass cache. Add only parameters that are explicitly safe to cache.', 'atlas-cache'));
        submit_button(__('Save rules', 'atlas-cache'));
        echo '</form>';
        $this->footer();
    }

    public function queue(): void
    {
        $this->header(__('Queue', 'atlas-cache'));
        $this->notice();
        $counts = $this->queue->countsByStatus();
        echo '<div class="atlas-cache-grid">';
        $this->card(__('Pending items', 'atlas-cache'), (string) ($counts['pending'] ?? 0));
        $this->card(__('Done items', 'atlas-cache'), (string) ($counts['done'] ?? 0));
        $this->card(__('Failed items', 'atlas-cache'), (string) ($counts['failed'] ?? 0));
        echo '</div>';
        echo '<div class="atlas-cache-panel">';
        $this->renderQueueSummary();
        $this->renderQueueTable();
        echo '</div>';
        $this->footer();
    }

    public function log(): void
    {
        $this->header(__('Log', 'atlas-cache'));
        echo '<div class="atlas-cache-panel">';
        echo '<p>' . esc_html__('Logs are stored in wp-content/cache/atlas-cache/logs/ and are deleted automatically according to the retention setting.', 'atlas-cache') . '</p>';
        $this->renderLogViewer();
        echo '</div>';
        $this->footer();
    }

    public function tools(): void
    {
        $this->header(__('Tools', 'atlas-cache'));
        $this->notice();
        $this->renderStatusCards();
        echo '<form method="post" class="atlas-cache-tools">';
        wp_nonce_field('atlas_cache_tools');
        $this->toolButton('queue-revalidate-all', __('Revalidate site', 'atlas-cache'), __('Queues URLs found in the sitemap for background revalidation. Existing cache remains available until the worker stores the new version.', 'atlas-cache'), 'primary');
        $this->toolButton('purge-all', __('Purge site', 'atlas-cache'), __('Immediately deletes all site cache files, then queues sitemap URLs for rebuilding. When cache is disabled, files are only deleted.', 'atlas-cache'), 'primary', __('Purge all site cache now and queue a rebuild if cache is enabled?', 'atlas-cache'));
        $this->toolButton('run-worker', __('Run worker now', 'atlas-cache'), __('Processes pending queue items immediately, using the configured URLs-per-run limit. Revalidate jobs use an internal request.', 'atlas-cache'), 'secondary');
        $this->htaccessToolButtons();
        $this->advancedCacheToolButtons();
        echo '</form>';
        $this->footer();
    }

    private function renderStatusCards(): void
    {
        $settings = $this->settings->all();
        $stats = $this->storage->stats();
        echo '<div class="atlas-cache-grid">';
        $cacheEnabled = !empty($settings['enabled']);
        $wpCacheEnabled = $this->wpConfigEditor->isCacheEnabled();
        $this->card('Cache', $cacheEnabled ? __('Enabled', 'atlas-cache') : __('Disabled', 'atlas-cache'), $cacheEnabled ? 'disable-cache' : 'enable-cache', $cacheEnabled ? __('Disable cache', 'atlas-cache') : __('Enable cache', 'atlas-cache'));
        $dropInCurrent = $this->dropInInstaller->isCurrent();
        $dropInAction = $dropInCurrent ? 'disable-dropin' : ($cacheEnabled ? 'install-dropin' : 'enable-cache');
        $dropInLabel = $dropInCurrent ? __('Disable advanced-cache.php', 'atlas-cache') : ($cacheEnabled ? __('Install advanced-cache.php', 'atlas-cache') : __('Enable cache', 'atlas-cache'));
        $this->card('advanced-cache.php', $this->dropInStatus(), $dropInAction, $dropInLabel);
        $wpCacheAction = $wpCacheEnabled ? 'disable-wp-cache' : ($cacheEnabled ? 'enable-wp-cache' : 'enable-cache');
        $wpCacheLabel = $wpCacheEnabled ? __('Disable WP_CACHE', 'atlas-cache') : ($cacheEnabled ? __('Enable WP_CACHE', 'atlas-cache') : __('Enable cache', 'atlas-cache'));
        $this->card('WP_CACHE', $wpCacheEnabled ? __('Enabled', 'atlas-cache') : __('Disabled', 'atlas-cache'), $wpCacheAction, $wpCacheLabel);
        $this->card(__('Cache size', 'atlas-cache'), esc_html(size_format((int) $stats['size'])));
        $this->card(__('Cache files', 'atlas-cache'), (string) (int) $stats['files']);
        $this->card(__('Queue', 'atlas-cache'), (string) $this->queue->countPending());
        echo '</div>';
    }

    public function diagnostics(): void
    {
        $this->header(__('Diagnostics', 'atlas-cache'));
        $diagnostics = get_option('atlas_cache_diagnostics', []);
        $pageCachePlugins = $this->detectKnownPageCachePlugins();
        $formPlugins = $this->detectKnownFormPlugins();
        $localServer = PHP_SAPI === 'cli-server';
        $externalCacheHeaders = $localServer ? null : $this->detectExternalCacheHeaders();
        $compression = $localServer ? __('Local PHP server cannot check itself.', 'atlas-cache') : $this->detectCompression();
        echo '<table class="widefat striped"><tbody>';
        $this->row('WP_CACHE', (defined('WP_CACHE') && WP_CACHE) ? __('Enabled', 'atlas-cache') : __('Disabled - WordPress will not load advanced-cache.php until WP_CACHE is true.', 'atlas-cache'));
        $this->row('wp-config.php', $this->wpConfigStatus());
        $this->row('advanced-cache.php', $this->dropInStatus());
        $this->row(__('advanced-cache.php owner', 'atlas-cache'), $this->dropInInstaller->isOwnedByAtlas() ? 'Atlas Cache' : __('Another plugin or unknown', 'atlas-cache'));
        $this->row(__('.htaccess browser cache', 'atlas-cache'), $this->htaccessRules->status());
        $this->row(__('Atlas Cache gzip fallback', 'atlas-cache'), $this->htaccessRules->hasGzipFallback() ? __('Installed in the Atlas Cache .htaccess block.', 'atlas-cache') : __('Not installed.', 'atlas-cache'));
        $this->row(__('HTML compression', 'atlas-cache'), $compression);
        $this->row(__('Cache directory', 'atlas-cache'), is_writable(WP_CONTENT_DIR . '/cache/atlas-cache') ? __('Writable', 'atlas-cache') : __('Not writable', 'atlas-cache'));
        $this->row(__('Update endpoint', 'atlas-cache'), $this->updateEndpointStatus());
        if (is_array($diagnostics) && !empty($diagnostics['last_error'])) {
            $this->row(__('Last error', 'atlas-cache'), (string) $diagnostics['last_error']);
        }
        echo '</tbody></table>';

        $this->renderCacheStatusLegend();

        echo '<h2>' . esc_html__('Compatibility checks', 'atlas-cache') . '</h2>';
        echo '<table class="widefat striped"><tbody>';
        if ($pageCachePlugins !== []) {
            $this->row(__('Page cache conflict', 'atlas-cache'), __('Warning: another page-cache plugin is active: ', 'atlas-cache') . implode(', ', $pageCachePlugins) . __('. Only one plugin should own advanced-cache.php. Atlas Cache does not overwrite another plugin’s file.', 'atlas-cache'));
        } else {
            $this->row(__('Page cache conflict', 'atlas-cache'), __('OK - no known active page-cache plugin detected.', 'atlas-cache'));
        }

        if ($externalCacheHeaders === null) {
            $this->row(__('Server or proxy cache', 'atlas-cache'), __('Local PHP server cannot check itself.', 'atlas-cache'));
        } elseif ($externalCacheHeaders !== []) {
            $this->row(__('Server or proxy cache', 'atlas-cache'), __('Warning: cache-like response headers were detected on the homepage: ', 'atlas-cache') . implode(', ', $externalCacheHeaders) . __('. Atlas Cache only manages its own HTML files and will not purge this outer layer.', 'atlas-cache'));
        } else {
            $this->row(__('Server or proxy cache', 'atlas-cache'), __('OK - no known external cache headers detected on the homepage.', 'atlas-cache'));
        }

        if ($formPlugins !== []) {
            $this->row(__('Forms', 'atlas-cache'), __('Warning: active form plugin detected: ', 'atlas-cache') . implode(', ', $formPlugins) . __('. Exclude pages with forms unless the specific form is known to be cache-safe.', 'atlas-cache'));
        } else {
            $this->row(__('Forms', 'atlas-cache'), __('OK - no known active form plugin detected.', 'atlas-cache'));
        }

        if ($this->isPluginActiveByBasename('woocommerce/woocommerce.php') || class_exists('WooCommerce')) {
            $this->row('WooCommerce', __('Warning: WooCommerce is active. Atlas Cache bypasses common cart, checkout, account and session cookies, but stores should use one WooCommerce-safe page cache setup only.', 'atlas-cache'));
        } else {
            $this->row('WooCommerce', __('OK - WooCommerce is not active.', 'atlas-cache'));
        }
        echo '</tbody></table>';
        $this->footer();
    }

    private function saveSettings(): void
    {
        $current = $this->settings->all();
        $frontendDebugWasEnabled = !empty($current['frontend_debug_enabled']);
        $frontendDebugEnabled = !empty($_POST['frontend_debug_enabled']);

        $settings = [
            'enabled' => !empty($_POST['enabled']),
            'ttl' => (int) ($_POST['ttl'] ?? $current['ttl']),
            'site_revalidation_days' => (int) ($_POST['site_revalidation_days'] ?? $current['site_revalidation_days']),
            'browser_cache_days' => $current['browser_cache_days'],
            'stale_while_revalidate' => !empty($_POST['stale_while_revalidate']),
            'worker_batch_size' => (int) ($_POST['worker_batch_size'] ?? $current['worker_batch_size']),
            'content_change_debounce_minutes' => (int) ($_POST['content_change_debounce_minutes'] ?? $current['content_change_debounce_minutes']),
            'debug_headers' => !empty($_POST['debug_headers']),
            'frontend_debug_enabled' => $frontendDebugEnabled,
            'frontend_debug_enabled_at' => $frontendDebugEnabled && !$frontendDebugWasEnabled ? time() : (int) $current['frontend_debug_enabled_at'],
            'frontend_debug_expires_after_days' => (int) ($_POST['frontend_debug_expires_after_days'] ?? $current['frontend_debug_expires_after_days']),
            'debug_log' => !empty($_POST['debug_log']),
            'debug_log_retention_days' => (int) ($_POST['debug_log_retention_days'] ?? $current['debug_log_retention_days']),
            'refresh_token' => (string) $current['refresh_token'],
            'post_type_priorities' => $this->postedPostTypePriorities($current['post_type_priorities'] ?? []),
            'excluded_post_types' => $this->postedExclusions('excluded_post_types', $this->priorityResolver->postTypes()),
            'excluded_taxonomies' => $this->postedExclusions('excluded_taxonomies', $this->priorityResolver->taxonomies()),
            'taxonomy_priorities' => $this->postedTaxonomyPriorities($current['taxonomy_priorities'] ?? []),
            'excluded_url_patterns' => $this->postedLines('excluded_url_patterns', $current['excluded_url_patterns']),
            'sensitive_cookies' => $this->postedLines('sensitive_cookies', $current['sensitive_cookies']),
            'query_string_whitelist' => $this->postedLines('query_string_whitelist', $current['query_string_whitelist']),
        ];

        if (!$frontendDebugEnabled) {
            $settings['frontend_debug_enabled_at'] = 0;
        }

        $this->settings->save($settings);
        $savedSettings = $this->settings->all();

        if ($current['excluded_post_types'] !== $savedSettings['excluded_post_types']
            || $current['excluded_taxonomies'] !== $savedSettings['excluded_taxonomies']) {
            $this->storage->purgeAll();
            if (!empty($current['enabled']) && !empty($savedSettings['enabled'])) {
                $this->queueSitemapRevalidation('Settings content type exclusions changed');
            }
        }

        if (empty($current['enabled']) && !empty($savedSettings['enabled'])) {
            $this->queueSitemapRevalidation('Settings enabled cache');
        }
    }

    private function saveRules(): void
    {
        $settings = $this->settings->all();
        $settings['excluded_url_patterns'] = $this->postedLines('excluded_url_patterns', $settings['excluded_url_patterns']);
        $settings['sensitive_cookies'] = $this->postedLines('sensitive_cookies', $settings['sensitive_cookies']);
        $settings['query_string_whitelist'] = $this->postedLines('query_string_whitelist', $settings['query_string_whitelist']);

        $this->settings->save($settings);
    }

    private function runTool(string $tool): void
    {
        try {
            if ($tool === 'enable-cache' || $tool === 'disable-cache') {
                $settings = $this->settings->all();
                $wasEnabled = !empty($settings['enabled']);
                $settings['enabled'] = $tool === 'enable-cache';
                $this->settings->save($settings);
                $isEnabled = $this->settings->isEnabled();
                if (!$wasEnabled && $isEnabled) {
                    $this->queueSitemapRevalidation('Tools enabled cache');
                }
                $diagnostics = get_option('atlas_cache_diagnostics', []);
                $error = is_array($diagnostics) ? (string) ($diagnostics['last_error'] ?? '') : '';
                if ($isEnabled !== ($tool === 'enable-cache') && $error === '') {
                    $error = __('Cache state could not be changed. Check diagnostics.', 'atlas-cache');
                }
                update_option('atlas_cache_diagnostics', [
                    'last_error' => $isEnabled === ($tool === 'enable-cache') ? '' : $error,
                    'last_tool_message' => $isEnabled === ($tool === 'enable-cache') ? ($isEnabled ? __('Cache was enabled.', 'atlas-cache') : __('Cache was disabled.', 'atlas-cache')) : __('Cache state could not be changed. Check diagnostics.', 'atlas-cache'),
                ], false);
                return;
            }

            if ($tool === 'disable-wp-cache') {
                $settings = $this->settings->all();
                $settings['enabled'] = false;
                $this->settings->save($settings);
                $this->wpConfigEditor->disableCacheExplicitly();
                update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('Cache and WP_CACHE were disabled.', 'atlas-cache')], false);
                return;
            }

            if ($tool === 'disable-dropin') {
                $settings = $this->settings->all();
                $settings['enabled'] = false;
                $this->settings->save($settings);
                $this->dropInInstaller->uninstall();
                update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('Cache was disabled and Atlas Cache advanced-cache.php was removed.', 'atlas-cache')], false);
                return;
            }

            if ($tool === 'purge-all') {
                $this->purgeSite();
                return;
            }

            if ($tool === 'queue-revalidate-all') {
                $this->queueSitemapRevalidation('Manual sitemap revalidate');
                return;
            }

            if ($tool === 'run-worker') {
                if (!$this->dropInInstaller->isCurrent()) {
                    update_option('atlas_cache_diagnostics', ['last_error' => __('Atlas Cache advanced-cache.php is missing or outdated.', 'atlas-cache'), 'last_tool_message' => __('Worker was not started because Atlas Cache advanced-cache.php is missing or outdated.', 'atlas-cache')], false);
                    return;
                }

                $result = $this->worker->run();
                $message = sprintf(__('Worker run completed: processed=%1$d, done=%2$d, failed=%3$d.', 'atlas-cache'), $result['processed'], $result['done'], $result['failed']);
                $this->logger->log('revalidate', $message);
                update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_worker_run' => time(), 'last_worker_result' => $result, 'last_tool_message' => $message], false);
                return;
            }

            if ($tool === 'enable-wp-cache') {
                if (!$this->settings->isEnabled()) {
                    update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('Cache is disabled. Enable the Atlas Cache master switch first.', 'atlas-cache')], false);
                    return;
                }

                $this->wpConfigEditor->enableCache();
                update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('WP_CACHE was enabled in wp-config.php. Reload WordPress admin for the status card to update.', 'atlas-cache')], false);
                return;
            }

            if ($tool === 'install-htaccess-browser-cache') {
                $this->htaccessRules->install($this->settings->all()['browser_cache_days'], $this->shouldUseGzipFallback());
                delete_transient('atlas_cache_compression_status');
                update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('.htaccess browser cache rules were installed.', 'atlas-cache')], false);
                return;
            }

            if ($tool === 'remove-htaccess-browser-cache') {
                $this->htaccessRules->uninstall();
                delete_transient('atlas_cache_compression_status');
                update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('.htaccess browser cache rules were removed.', 'atlas-cache')], false);
                return;
            }

            if ($tool === 'rewrite-config') {
                $this->runtimeConfigWriter->write();
                update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('Fast-cache settings file was rewritten.', 'atlas-cache')], false);
                return;
            }

            if ($tool === 'install-dropin') {
                if (!$this->settings->isEnabled()) {
                    update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('Cache is disabled. advanced-cache.php was not installed.', 'atlas-cache')], false);
                    return;
                }

                $this->runtimeConfigWriter->write();
                $this->dropInInstaller->install();
                update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => __('advanced-cache.php was reinstalled and its settings file was rewritten.', 'atlas-cache')], false);
            }
        } catch (RuntimeException $exception) {
            update_option('atlas_cache_diagnostics', ['last_error' => $exception->getMessage(), 'last_tool_message' => __('Tool failed: ', 'atlas-cache') . $exception->getMessage()], false);
        }
    }

    /**
     * @return list<string>
     */
    private function collectRefreshUrls(): array
    {
        return $this->sitemapUrlCollector->collect();
    }

    private function purgePage(string $url): void
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new RuntimeException(__('Invalid page URL.', 'atlas-cache'));
        }
        $key = $this->cacheKeyGenerator->generate((string) $parts['host'], (string) ($parts['path'] ?? '/'), 'default', 'public');
        $this->storage->purge($key);
        $status = $this->queue->enqueueUrlDetailed($url, 1, 'revalidate');
        if (!in_array($status, ['created', 'requeued', 'updated'], true)) {
            throw new RuntimeException(__('Page cache was deleted, but its rebuild could not be queued.', 'atlas-cache'));
        }
        $this->logger->log('purge', 'Page cache deleted immediately; rebuild queued: ' . $url);
    }

    private function purgeSite(): void
    {
        $this->storage->purgeAll();
        $this->logger->log('purge', 'Site cache deleted immediately');
        $this->queueSitemapRevalidation('Site purge rebuild', __('Site cache was deleted immediately. ', 'atlas-cache'));
    }

    private function queueSitemapRevalidation(string $source, string $prefix = ''): void
    {
        if (!$this->settings->isEnabled()) {
            $message = $prefix . __('Cache is disabled. No revalidation was queued.', 'atlas-cache');
            update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_tool_message' => $message], false);
            return;
        }

        $urls = $this->collectRefreshUrls();
        $result = $this->enqueueRevalidationUrlsWithPriorities($urls);
        $message = $prefix . __('Sitemap revalidate queued: ', 'atlas-cache') . $this->formatQueueResult($result);
        $this->logger->log('revalidate', $source . ': ' . $message);
        update_option('atlas_cache_diagnostics', ['last_error' => '', 'last_revalidate_queued' => time(), 'last_revalidate_queued_result' => $result, 'last_tool_message' => $message], false);
    }

    /**
     * @param list<string> $urls
     * @return array{total:int, created:int, requeued:int, updated:int, skipped:int, failed:int}
     */
    private function enqueueRevalidationUrlsWithPriorities(array $urls): array
    {
        $result = [
            'total' => count($urls),
            'created' => 0,
            'requeued' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];
        $priorities = $this->priorityResolver->priorities();
        $taxonomyPriorities = $this->priorityResolver->taxonomyPriorities();
        $exclusions = $this->settings->all();

        foreach ($urls as $url) {
            if ($this->priorityResolver->isExcludedUrl($url, $exclusions['excluded_post_types'], $exclusions['excluded_taxonomies'])) {
                $result['skipped']++;
                continue;
            }
            $status = $this->queue->enqueueUrlDetailed($url, $this->priorityResolver->priorityForUrl($url, $priorities, $taxonomyPriorities), 'revalidate');
            if (isset($result[$status])) {
                $result[$status]++;
            } else {
                $result['failed']++;
            }
        }

        return $result;
    }

    /**
     * @param mixed $fallback
     * @return list<string>
     */
    private function postedLines(string $key, $fallback): array
    {
        if (!isset($_POST[$key])) {
            return is_array($fallback) ? array_values($fallback) : [];
        }

        $raw = sanitize_textarea_field(wp_unslash((string) $_POST[$key]));
        $lines = preg_split('/\R/', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));
    }

    /**
     * @param mixed $fallback
     * @return array<string, int>
     */
    private function postedPostTypePriorities($fallback): array
    {
        $raw = isset($_POST['post_type_priorities']) && is_array($_POST['post_type_priorities'])
            ? wp_unslash($_POST['post_type_priorities'])
            : (is_array($fallback) ? $fallback : []);
        $priorities = [];

        foreach ($this->priorityResolver->postTypes() as $postType) {
            $name = (string) $postType->name;
            $priorities[$name] = max(1, min(100, (int) ($raw[$name] ?? $this->priorityResolver->defaultPriority($name))));
        }

        return $priorities;
    }

    /**
     * @param list<\WP_Post_Type>|list<\WP_Taxonomy> $items
     * @return list<string>
     */
    private function postedExclusions(string $key, array $items): array
    {
        $raw = isset($_POST[$key]) && is_array($_POST[$key]) ? wp_unslash($_POST[$key]) : [];
        $excluded = [];
        foreach ($items as $item) {
            if (!empty($raw[$item->name])) {
                $excluded[] = (string) $item->name;
            }
        }

        return $excluded;
    }

    /**
     * @param mixed $fallback
     * @return array<string, int>
     */
    private function postedTaxonomyPriorities($fallback): array
    {
        $raw = isset($_POST['taxonomy_priorities']) && is_array($_POST['taxonomy_priorities'])
            ? wp_unslash($_POST['taxonomy_priorities'])
            : (is_array($fallback) ? $fallback : []);
        $priorities = [];

        foreach ($this->priorityResolver->taxonomies() as $taxonomy) {
            $name = (string) $taxonomy->name;
            $priorities[$name] = max(1, min(100, (int) ($raw[$name] ?? $this->priorityResolver->defaultTaxonomyPriority($name))));
        }

        return $priorities;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function renderPostTypePriorityTable(array $settings): void
    {
        $postTypes = $this->priorityResolver->postTypes();
        $taxonomies = $this->priorityResolver->taxonomies();
        if ($postTypes === [] && $taxonomies === []) {
            return;
        }

        $priorities = is_array($settings['post_type_priorities'] ?? null) ? $settings['post_type_priorities'] : [];
        $excludedPostTypes = is_array($settings['excluded_post_types'] ?? null) ? $settings['excluded_post_types'] : [];
        $taxonomyPriorities = is_array($settings['taxonomy_priorities'] ?? null) ? $settings['taxonomy_priorities'] : [];

        echo '<details class="aa-section"><summary><span class="dashicons dashicons-list-view" aria-hidden="true"></span>' . esc_html__('Content and warm-up priority', 'atlas-cache') . '</summary><div class="aa-body aa-scroll">';
        echo '<p class="description">' . esc_html__('Excluded content types are not cached or queued for warm-up. Changing exclusions clears existing HTML cache. Lower priority numbers run earlier in the queue.', 'atlas-cache') . '</p>';

        if ($postTypes !== []) {
            echo '<h3>' . esc_html__('Content types', 'atlas-cache') . '</h3>';
            echo '<table class="widefat striped atlas-cache-priority-table"><thead><tr><th>' . esc_html__('Content type', 'atlas-cache') . '</th><th>' . esc_html__('Slug', 'atlas-cache') . '</th><th>' . esc_html__('Priority', 'atlas-cache') . '</th><th>' . esc_html__('Exclude', 'atlas-cache') . '</th></tr></thead><tbody>';
            foreach ($postTypes as $postType) {
                $name = (string) $postType->name;
                $label = (string) ($postType->labels->name ?? $name);
                $priority = (int) ($priorities[$name] ?? $this->priorityResolver->defaultPriority($name));
                echo '<tr>';
                echo '<td>' . esc_html($label) . '</td>';
                echo '<td><code>' . esc_html($name) . '</code></td>';
                echo '<td><input type="number" class="small-text" aria-label="' . esc_attr(__('Priority', 'atlas-cache') . ' ' . $label) . '" name="post_type_priorities[' . esc_attr($name) . ']" value="' . esc_attr((string) $priority) . '" min="1" max="100"></td>';
                echo '<td><label><input type="checkbox" name="excluded_post_types[' . esc_attr($name) . ']" value="1"' . checked(in_array($name, $excludedPostTypes, true), true, false) . '> ' . esc_html__('Exclude from cache processing', 'atlas-cache') . '</label></td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }

        if ($taxonomies !== []) {
            echo '<h3>' . esc_html__('Taxonomy archives', 'atlas-cache') . '</h3>';
            echo '<p class="description">' . esc_html__('Excluding an archive also skips its paginated pages. Individual posts and products remain eligible for caching.', 'atlas-cache') . '</p>';
            echo '<table class="widefat striped atlas-cache-priority-table"><thead><tr><th>' . esc_html__('Taxonomy archive', 'atlas-cache') . '</th><th>' . esc_html__('Slug', 'atlas-cache') . '</th><th>' . esc_html__('Priority', 'atlas-cache') . '</th><th>' . esc_html__('Exclude', 'atlas-cache') . '</th></tr></thead><tbody>';
            foreach ($taxonomies as $taxonomy) {
                $name = (string) $taxonomy->name;
                $label = (string) ($taxonomy->labels->name ?? $name);
                $priority = (int) ($taxonomyPriorities[$name] ?? $this->priorityResolver->defaultTaxonomyPriority($name));
                echo '<tr>';
                echo '<td>' . esc_html($label) . '</td>';
                echo '<td><code>' . esc_html($name) . '</code></td>';
                echo '<td><input type="number" class="small-text" aria-label="' . esc_attr(__('Priority', 'atlas-cache') . ' ' . $label) . '" name="taxonomy_priorities[' . esc_attr($name) . ']" value="' . esc_attr((string) $priority) . '" min="1" max="100"></td>';
                echo '<td><label><input type="checkbox" name="excluded_taxonomies[' . esc_attr($name) . ']" value="1"' . checked(in_array($name, $settings['excluded_taxonomies'], true), true, false) . '> ' . esc_html__('Exclude from cache processing', 'atlas-cache') . '</label></td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div></details>';
    }

    /**
     * @return list<string>
     */
    private function detectKnownPageCachePlugins(): array
    {
        $plugins = [
            'wp-fastest-cache/wpFastestCache.php' => 'WP Fastest Cache',
            'wp-super-cache/wp-cache.php' => 'WP Super Cache',
            'w3-total-cache/w3-total-cache.php' => 'W3 Total Cache',
            'wp-rocket/wp-rocket.php' => 'WP Rocket',
            'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
            'cache-enabler/cache-enabler.php' => 'Cache Enabler',
            'breeze/breeze.php' => 'Breeze',
            'sg-cachepress/sg-cachepress.php' => 'SiteGround Optimizer',
            'hummingbird-performance/wp-hummingbird.php' => 'Hummingbird',
        ];

        return $this->detectActivePlugins($plugins);
    }

    /**
     * @return list<string>
     */
    private function detectKnownFormPlugins(): array
    {
        $plugins = [
            'contact-form-7/wp-contact-form-7.php' => 'Contact Form 7',
            'gravityforms/gravityforms.php' => 'Gravity Forms',
            'wpforms-lite/wpforms.php' => 'WPForms Lite',
            'wpforms/wpforms.php' => 'WPForms',
            'ninja-forms/ninja-forms.php' => 'Ninja Forms',
            'fluentform/fluentform.php' => 'Fluent Forms',
            'formidable/formidable.php' => 'Formidable Forms',
            'forminator/forminator.php' => 'Forminator',
            'elementor-pro/elementor-pro.php' => 'Elementor Pro Forms',
        ];

        return $this->detectActivePlugins($plugins);
    }

    private function updateEndpointStatus(): string
    {
        $url = trim((string) apply_filters('atlas_cache_update_info_url', (string) ATLAS_CACHE_UPDATE_INFO_URL));
        if ($url === '') {
            return __('Not configured - define ATLAS_CACHE_UPDATE_INFO_URL or use the atlas_cache_update_info_url filter.', 'atlas-cache');
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            return __('Configured, but ignored - the update manifest URL must use HTTPS.', 'atlas-cache');
        }

        return __('Configured: ', 'atlas-cache') . $url;
    }

    private function dropInStatus(): string
    {
        if (!$this->settings->isEnabled() && !$this->dropInInstaller->exists()) {
            return __('Not installed because cache is disabled', 'atlas-cache');
        }

        if ($this->dropInInstaller->isCurrent()) {
            return $this->settings->isEnabled() && $this->wpConfigEditor->isCacheEnabled()
                ? __('Installed and active', 'atlas-cache')
                : __('Installed but inactive', 'atlas-cache');
        }

        if ($this->dropInInstaller->isOwnedByAtlas()) {
            return __('Outdated - repair required', 'atlas-cache');
        }

        return $this->dropInInstaller->exists()
            ? __('Owned by another plugin', 'atlas-cache')
            : __('Missing', 'atlas-cache');
    }

    /**
     * @param array<string, string> $plugins
     * @return list<string>
     */
    private function detectActivePlugins(array $plugins): array
    {
        $detected = [];

        foreach ($plugins as $basename => $name) {
            if ($this->isPluginActiveByBasename($basename)) {
                $detected[] = $name;
            }
        }

        return $detected;
    }

    private function isPluginActiveByBasename(string $basename): bool
    {
        $activePlugins = (array) get_option('active_plugins', []);
        if (in_array($basename, $activePlugins, true)) {
            return true;
        }

        if (is_multisite()) {
            $networkPlugins = (array) get_site_option('active_sitewide_plugins', []);
            return array_key_exists($basename, $networkPlugins);
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function detectExternalCacheHeaders(): array
    {
        $cached = get_transient('atlas_cache_external_cache_headers');
        if (is_array($cached)) {
            return $cached;
        }

        $detected = $this->fetchExternalCacheHeaders();
        set_transient('atlas_cache_external_cache_headers', $detected, 5 * MINUTE_IN_SECONDS);

        return $detected;
    }

    /**
     * @return list<string>
     */
    private function fetchExternalCacheHeaders(): array
    {
        $response = wp_remote_head(home_url('/'), [
            'timeout' => 5,
            'redirection' => 0,
            'headers' => [
                'X-Atlas-Cache-Diagnostic' => '1',
            ],
        ]);

        if (is_wp_error($response)) {
            return [__('homepage check failed: ', 'atlas-cache') . $response->get_error_message()];
        }

        $headers = wp_remote_retrieve_headers($response);
        if (!is_object($headers) || !method_exists($headers, 'getAll')) {
            return [];
        }

        $cacheHeaderNames = [
            'age',
            'cf-cache-status',
            'server-timing',
            'x-cache',
            'x-cache-status',
            'x-fastcgi-cache',
            'x-litespeed-cache',
            'x-proxy-cache',
            'x-varnish',
        ];
        $detected = [];
        $headerValues = $headers->getAll();

        foreach ($cacheHeaderNames as $name) {
            if (!isset($headerValues[$name])) {
                continue;
            }

            $value = $headerValues[$name];
            if (is_array($value)) {
                $value = implode('; ', array_map('strval', $value));
            }

            $detected[] = $name . '=' . (string) $value;
        }

        return $detected;
    }

    private function detectCompression(): string
    {
        $cached = get_transient('atlas_cache_compression_status');
        if (is_string($cached)) {
            return $cached;
        }

        $response = wp_remote_get(home_url('/'), [
            'timeout' => 5,
            'redirection' => 0,
            'limit_response_size' => 1,
            'decompress' => false,
            'headers' => [
                'Accept-Encoding' => 'gzip, br',
                'X-Atlas-Cache-Diagnostic' => '1',
            ],
        ]);
        if (is_wp_error($response)) {
            $status = __('Could not check homepage response: ', 'atlas-cache') . $response->get_error_message();
        } else {
            $encoding = wp_remote_retrieve_header($response, 'content-encoding');
            $encoding = is_array($encoding) ? implode(', ', $encoding) : (string) $encoding;
            $status = $encoding !== ''
                ? __('Homepage response uses ', 'atlas-cache') . $encoding . __(' compression.', 'atlas-cache')
                : __('No Content-Encoding reported on the homepage response. Configure compression at the web server or proxy if needed.', 'atlas-cache');
        }
        set_transient('atlas_cache_compression_status', $status, 5 * MINUTE_IN_SECONDS);

        return $status;
    }

    private function shouldUseGzipFallback(): bool
    {
        if (!$this->compressionProbe->isApache()) {
            return false;
        }

        if ($this->htaccessRules->hasGzipFallback()) {
            return true;
        }

        return $this->compressionProbe->isCompressed() === false;
    }

    private function header(string $title): void
    {
        echo '<div class="wrap atlas-cache atlas-admin"><header class="aa-head"><div>';
        echo '<h1>Atlas Cache <small>v' . esc_html(ATLAS_CACHE_VERSION) . '</small></h1>';
        echo '<p>' . esc_html($title) . '</p>';
        echo '</div></header>';
    }

    private function footer(): void
    {
        echo '</div>';
    }

    private function notice(): void
    {
        if (isset($_GET['atlas-cache-browser-error'])) {
            $diagnostics = get_option('atlas_cache_diagnostics', []);
            $error = is_array($diagnostics) ? (string) ($diagnostics['last_error'] ?? '') : '';
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html(__('Settings saved, but .htaccess rules could not be updated: ', 'atlas-cache') . $error) . '</p></div>';
        }
        if (isset($_GET['atlas-cache-updated'])) {
            $message = __('Saved.', 'atlas-cache');
            $class = 'notice-success';
            if (isset($_GET['atlas-cache-tool'])) {
                $diagnostics = get_option('atlas_cache_diagnostics', []);
                if (is_array($diagnostics)) {
                    if (!empty($diagnostics['last_error'])) {
                        $message = (string) $diagnostics['last_error'];
                        $class = 'notice-error';
                    } elseif (!empty($diagnostics['last_tool_message'])) {
                        $message = (string) $diagnostics['last_tool_message'];
                    }
                }
            }

            echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
        }
    }

    /**
     * @param array{total:int, created:int, requeued:int, updated:int, skipped:int, failed:int} $result
     */
    private function formatQueueResult(array $result): string
    {
        return sprintf(
            __('%1$d new, %2$d requeued, %3$d updated, %4$d skipped, %5$d failed, %6$d total.', 'atlas-cache'),
            $result['created'], $result['requeued'], $result['updated'], $result['skipped'], $result['failed'], $result['total']
        );
    }

    private function card(string $label, string $value, string $action = '', string $actionLabel = ''): void
    {
        echo '<div class="atlas-cache-card"><h2>' . esc_html($label) . '</h2><p>' . esc_html($value) . '</p>';
        if ($action !== '') {
            echo '<form method="post" class="atlas-cache-card-action">';
            wp_nonce_field('atlas_cache_tools');
            echo '<button type="submit" class="button button-secondary" name="atlas_cache_tool" value="' . esc_attr($action) . '">' . esc_html($actionLabel) . '</button>';
            echo '</form>';
        }
        echo '</div>';
    }

    private function renderCacheStatusLegend(): void
    {
        echo '<div class="atlas-cache-info">';
        echo '<strong>' . esc_html__('X-Atlas-Cache status:', 'atlas-cache') . '</strong> ';
        echo '<code>HIT</code> ' . esc_html__('means Atlas Cache served a stored HTML file.', 'atlas-cache') . ' ';
        echo '<code>MISS</code> ' . esc_html__('means no stored HTML was served and WordPress generated the response.', 'atlas-cache') . ' ';
        echo '<code>BYPASS</code> ' . esc_html__('means the request was intentionally skipped, for example because it is admin, logged-in, Ajax, POST, REST, excluded or has a sensitive cookie.', 'atlas-cache');
        echo '</div>';
    }

    private function renderLogViewer(): void
    {
        $files = $this->logger->files();
        if ($files === []) {
            echo '<p>' . esc_html__('No logs are available yet.', 'atlas-cache') . '</p>';
            return;
        }

        $selected = isset($_GET['atlas_cache_log_file']) ? sanitize_file_name(wp_unslash((string) $_GET['atlas_cache_log_file'])) : basename($files[0]);
        $selectedPath = '';

        foreach ($files as $file) {
            if (basename($file) === $selected) {
                $selectedPath = $file;
                break;
            }
        }

        if ($selectedPath === '') {
            $selectedPath = $files[0];
            $selected = basename($selectedPath);
        }

        echo '<form method="get" class="atlas-cache-log-select">';
        echo '<input type="hidden" name="page" value="atlas-cache-log">';
        echo '<label for="atlas-cache-log-file">' . esc_html__('Log file', 'atlas-cache') . '</label>';
        echo '<select id="atlas-cache-log-file" name="atlas_cache_log_file">';
        foreach ($files as $file) {
            $name = basename($file);
            echo '<option value="' . esc_attr($name) . '" ' . selected($selected, $name, false) . '>' . esc_html($name) . '</option>';
        }
        echo '</select> ';
        submit_button(__('Show', 'atlas-cache'), 'secondary', '', false);
        echo '</form>';

        $lines = $this->logger->readLines($selectedPath, 300);
        echo '<pre class="atlas-cache-log-output">';
        echo esc_html(implode("\n", $lines));
        echo '</pre>';
    }

    private function toolButton(string $value, string $label, string $description, string $style, string $confirm = ''): void
    {
        $class = $style === 'primary' ? 'button button-primary' : 'button button-secondary';
        $onclick = $confirm !== '' ? ' onclick="return confirm(\'' . esc_js($confirm) . '\')"' : '';

        echo '<div class="atlas-cache-tool">';
        echo '<div><h2>' . esc_html($label) . '</h2><p>' . esc_html($description) . '</p></div>';
        echo '<button class="' . esc_attr($class) . '" name="atlas_cache_tool" value="' . esc_attr($value) . '"' . $onclick . '>' . esc_html($label) . '</button>';
        echo '</div>';
    }

    private function htaccessToolButtons(): void
    {
        $installed = $this->htaccessRules->isInstalled();
        echo '<div class="atlas-cache-tool">';
        echo '<div><h2>' . esc_html__('.htaccess browser cache rules', 'atlas-cache') . '</h2><p>' . esc_html__('Manage the Atlas Cache block in an existing .htaccess file. Apache and LiteSpeed use browser cache rules; on Apache, gzip is added if compression is absent. nginx ignores .htaccess files.', 'atlas-cache') . '</p></div>';
        echo '<div class="atlas-cache-tool-actions">';
        echo '<button class="button button-secondary" name="atlas_cache_tool" value="' . ($installed ? 'remove-htaccess-browser-cache' : 'install-htaccess-browser-cache') . '">' . ($installed ? esc_html__('Remove', 'atlas-cache') : esc_html__('Install', 'atlas-cache')) . '</button>';
        echo '</div></div>';
    }

    private function advancedCacheToolButtons(): void
    {
        $installed = $this->dropInInstaller->isOwnedByAtlas();
        $cacheEnabled = $this->settings->isEnabled();
        $action = $installed ? 'disable-dropin' : ($cacheEnabled ? 'install-dropin' : 'enable-cache');
        $label = $installed ? __('Uninstall', 'atlas-cache') : ($cacheEnabled ? __('Install', 'atlas-cache') : __('Install and enable cache', 'atlas-cache'));

        echo '<div class="atlas-cache-tool">';
        echo '<div><h2>advanced-cache.php</h2><p>' . esc_html__('WordPress loads this file before starting to serve cached HTML. Atlas Cache never replaces another plugin’s file. Its settings file is written automatically; use Repair if Diagnostics reports it missing or broken. Uninstall also disables cache.', 'atlas-cache') . '</p></div>';
        echo '<div class="atlas-cache-tool-actions">';
        echo '<button class="button button-secondary" name="atlas_cache_tool" value="' . esc_attr($action) . '">' . esc_html($label) . '</button>';
        echo '<button class="button button-secondary" name="atlas_cache_tool" value="rewrite-config">' . esc_html__('Repair', 'atlas-cache') . '</button>';
        echo '</div></div>';
    }

    private function renderQueueTable(): void
    {
        $rows = $this->queue->latest(20);
        if ($rows === []) {
            $databaseError = $this->queue->lastDatabaseError();
            if ($databaseError !== '') {
                echo '<div class="notice notice-error"><p>' . esc_html__('Queue table could not be read: ', 'atlas-cache') . esc_html($databaseError) . '</p></div>';
                return;
            }

            echo '<p><strong>' . esc_html__('No queue jobs found.', 'atlas-cache') . '</strong></p>';
            echo '<p class="description">' . esc_html__('Use Revalidate site to queue sitemap URLs while keeping existing cache available. Purge site deletes cache immediately and queues a rebuild when cache is enabled.', 'atlas-cache') . '</p>';
            return;
        }

        echo '<div class="atlas-cache-table-wrap">';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>URL</th><th>' . esc_html__('Type', 'atlas-cache') . '</th><th>' . esc_html__('Status', 'atlas-cache') . '</th><th>' . esc_html__('Priority', 'atlas-cache') . '</th><th>' . esc_html__('Attempts', 'atlas-cache') . '</th><th>' . esc_html__('Available at', 'atlas-cache') . '</th><th>' . esc_html__('Updated at', 'atlas-cache') . '</th><th>' . esc_html__('Error', 'atlas-cache') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            echo '<tr>';
            echo '<td><code>' . esc_html((string) $row['url']) . '</code></td>';
            echo '<td><span class="atlas-cache-badge atlas-cache-badge-' . esc_attr((string) $row['mode']) . '">' . esc_html((string) $row['mode']) . '</span></td>';
            echo '<td>' . esc_html((string) $row['status']) . '</td>';
            echo '<td>' . esc_html((string) $row['priority']) . '</td>';
            echo '<td>' . esc_html((string) $row['attempts']) . '</td>';
            echo '<td>' . esc_html((string) $row['available_at']) . '</td>';
            echo '<td>' . esc_html((string) $row['updated_at']) . '</td>';
            echo '<td>' . esc_html((string) $row['last_error']) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '</div>';
    }

    private function renderQueueSummary(): void
    {
        echo '<p>' . esc_html__('The queue contains background cache jobs. Site-wide revalidation uses sitemap URLs. revalidate rebuilds cached HTML without removing the old file first. purge can appear for page-level purge actions and removes cached HTML for that URL.', 'atlas-cache') . '</p>';

        $diagnostics = get_option('atlas_cache_diagnostics', []);
        if (is_array($diagnostics) && !empty($diagnostics['last_tool_message'])) {
            echo '<div class="atlas-cache-info"><strong>' . esc_html__('Last tool action:', 'atlas-cache') . '</strong> ' . esc_html((string) $diagnostics['last_tool_message']) . '</div>';
        }
    }

    private function currentCacheTargetUrl(): string
    {
        if (!is_admin()) {
            $url = $this->currentPublicUrl();
            return $this->isCacheablePublicUrl($url) ? $url : '';
        }

        $postId = isset($_GET['post']) ? (int) $_GET['post'] : 0;
        if ($postId <= 0) {
            return '';
        }

        $permalink = get_permalink($postId);

        return is_string($permalink) && $this->isCacheablePublicUrl($permalink) ? esc_url_raw($permalink) : '';
    }

    private function currentPublicUrl(): string
    {
        $scheme = is_ssl() ? 'https://' : 'http://';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? wp_parse_url(home_url('/'), PHP_URL_HOST));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');

        return esc_url_raw($scheme . $host . $uri);
    }

    private function toolbarActionUrl(string $tool, string $url, string $redirect): string
    {
        return wp_nonce_url(
            add_query_arg(
                [
                    'action' => 'atlas_cache_toolbar',
                    'atlas_cache_tool' => $tool,
                    'atlas_cache_url' => $url,
                    'atlas_cache_redirect' => $redirect,
                ],
                admin_url('admin-post.php')
            ),
            'atlas_cache_toolbar'
        );
    }

    private function currentRequestUrl(): string
    {
        if (is_admin()) {
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/wp-admin/');
            return esc_url_raw(admin_url(ltrim(preg_replace('#^/wp-admin/#', '', $uri) ?? '', '/')));
        }

        return $this->currentPublicUrl();
    }

    private function isCacheablePublicUrl(string $url): bool
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || !empty($parts['query']) || $this->queue->isExcludedFromWarmup($url, $this->settings->all())) {
            return false;
        }

        $homeHost = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $homeHost !== '' && $host === $homeHost;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function checkbox(string $key, string $label, array $settings, bool $disabled = false, string $description = ''): void
    {
        echo '<label class="aa-row"><strong>' . esc_html($label) . '</strong>';
        echo '<span class="description">' . esc_html($description) . '</span>';
        echo '<input type="checkbox" name="' . esc_attr($key) . '" value="1" ' . checked(!empty($settings[$key]), true, false) . disabled($disabled, true, false) . '></label>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function number(string $key, string $label, array $settings, int $min, int $max, string $description = ''): void
    {
        echo '<label class="aa-row"><strong>' . esc_html($label) . '</strong>';
        echo '<span class="description">' . esc_html($description) . '</span>';
        echo '<input type="number" name="' . esc_attr($key) . '" value="' . esc_attr((string) $settings[$key]) . '" min="' . esc_attr((string) $min) . '" max="' . esc_attr((string) $max) . '"></label>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function textarea(string $key, string $label, array $settings, string $description = ''): void
    {
        $value = implode("\n", array_map('strval', (array) ($settings[$key] ?? [])));
        echo '<div class="atlas-cache-field"><label><span class="atlas-cache-label">' . esc_html($label) . '</span><textarea name="' . esc_attr($key) . '" rows="8" class="large-text code">' . esc_textarea($value) . '</textarea></label>';
        if ($description !== '') {
            echo '<p class="description">' . esc_html($description) . '</p>';
        }
        echo '</div>';
    }

    private function row(string $label, string $value): void
    {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . esc_html($value) . '</td></tr>';
    }

    private function wpConfigStatus(): string
    {
        try {
            $path = $this->wpConfigEditor->configPath();
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        return is_writable($path) ? __('Writable: ', 'atlas-cache') . $path : __('Not writable: ', 'atlas-cache') . $path;
    }
}
