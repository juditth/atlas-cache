<?php

declare(strict_types=1);

namespace AtlasCache\WordPress;

use AtlasCache\Config\SettingsRepository;

/** Seed ordinary, editable rules once. No discovery happens on page requests. */
final class InitialExclusions
{
    public const OPTION = 'atlas_cache_exclusions_seeded';

    /** Called only by the activation hook or an explicit one-time migration. */
    public static function install(SettingsRepository $repository): void
    {
        if (get_option(self::OPTION)) {
            return;
        }

        $settings = $repository->all();
        $patterns = $settings['excluded_url_patterns'];
        array_push($patterns, '/wp-sitemap', '/sitemap', '-sitemap', 'sitemap=');

        if (function_exists('wc_get_page_permalink')) {
            $home = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
            foreach (['cart', 'checkout', 'myaccount'] as $page) {
                // WooCommerce otherwise returns the home URL for an unassigned page.
                $url = (string) wc_get_page_permalink($page, '');
                if ($url === '') {
                    continue;
                }
                $id = wc_get_page_id($page);
                if ($id > 0) {
                    $patterns[] = 'page_id=' . $id;
                }
                $path = rtrim((string) wp_parse_url($url, PHP_URL_PATH), '/');
                if ($path !== '' && $path !== $home) {
                    // One path covers all payment, order and account endpoints below it.
                    $patterns[] = $path . '/';
                } elseif ($path === $home && wp_parse_url($url, PHP_URL_QUERY) === null) {
                    // A Woo page set as the front page must not exclude the whole shop.
                    $patterns[] = '=' . $home . '/';
                    foreach (array_filter(WC()->query->get_query_vars()) as $endpoint) {
                        $patterns[] = $home . '/' . trim($endpoint, '/') . '/';
                    }
                }
            }
            array_push($patterns, 'wc-ajax=', 'wc-api=', '/wc-api/', '/wp-json/wc/', 'add-to-cart=', 'remove_item=', 'undo_item=');
        }

        $settings['excluded_url_patterns'] = array_values(array_unique($patterns));
        $repository->save($settings);
        add_option(self::OPTION, 1, '', false);
    }
}
