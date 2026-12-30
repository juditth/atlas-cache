<?php

declare(strict_types=1);

namespace AtlasCache\WordPress;

use AtlasCache\Config\SettingsRepository;

final class CacheWarmupPriorityResolver
{
    private SettingsRepository $settings;
    /**
     * @var array<string, string>|null
     */
    private ?array $termArchiveMap = null;
    /** @var list<string> */
    private array $fullyIndexedTaxonomies = [];

    public function __construct(SettingsRepository $settings)
    {
        $this->settings = $settings;
    }

    /**
     * @return list<\WP_Post_Type>
     */
    public function postTypes(): array
    {
        $postTypes = get_post_types(['public' => true], 'objects');
        if (!is_array($postTypes)) {
            return [];
        }

        $items = [];
        foreach ($postTypes as $postType) {
            if (!$postType instanceof \WP_Post_Type || $postType->name === 'attachment' || !is_post_type_viewable($postType)) {
                continue;
            }

            $items[] = $postType;
        }

        usort($items, static function (\WP_Post_Type $a, \WP_Post_Type $b): int {
            return strcmp((string) ($a->labels->name ?? $a->name), (string) ($b->labels->name ?? $b->name));
        });

        return array_values($items);
    }

    /**
     * @return list<\WP_Taxonomy>
     */
    public function taxonomies(): array
    {
        $taxonomies = get_taxonomies(['public' => true], 'objects');
        if (!is_array($taxonomies)) {
            return [];
        }

        $items = [];
        foreach ($taxonomies as $taxonomy) {
            if (!$taxonomy instanceof \WP_Taxonomy || !is_taxonomy_viewable($taxonomy) || $taxonomy->rewrite === false) {
                continue;
            }

            $items[] = $taxonomy;
        }

        usort($items, static function (\WP_Taxonomy $a, \WP_Taxonomy $b): int {
            return strcmp((string) ($a->labels->name ?? $a->name), (string) ($b->labels->name ?? $b->name));
        });

        return array_values($items);
    }

    /**
     * @return array<string, int>
     */
    public function priorities(): array
    {
        $settings = $this->settings->all();
        $stored = is_array($settings['post_type_priorities'] ?? null) ? $settings['post_type_priorities'] : [];
        $priorities = [];

        foreach ($this->postTypes() as $postType) {
            $name = (string) $postType->name;
            $priorities[$name] = max(1, min(100, (int) ($stored[$name] ?? $this->defaultPriority($name))));
        }

        return $priorities;
    }

    /**
     * @return array<string, int>
     */
    public function taxonomyPriorities(): array
    {
        $settings = $this->settings->all();
        $stored = is_array($settings['taxonomy_priorities'] ?? null) ? $settings['taxonomy_priorities'] : [];
        $priorities = [];

        foreach ($this->taxonomies() as $taxonomy) {
            $name = (string) $taxonomy->name;
            $priorities[$name] = max(1, min(100, (int) ($stored[$name] ?? $this->defaultTaxonomyPriority($name))));
        }

        return $priorities;
    }

    /**
     * @param array<string, int>|null $priorities
     * @param array<string, int>|null $taxonomyPriorities
     */
    public function priorityForUrl(string $url, ?array $priorities = null, ?array $taxonomyPriorities = null): int
    {
        $priorities = $priorities ?? $this->priorities();
        $postType = $this->postTypeForUrl($url);
        if ($postType !== '' && isset($priorities[$postType])) {
            return $priorities[$postType];
        }

        $taxonomyPriorities = $taxonomyPriorities ?? $this->taxonomyPriorities();
        $taxonomy = $this->taxonomyForUrl($url);
        if ($taxonomy !== '' && isset($taxonomyPriorities[$taxonomy])) {
            return $taxonomyPriorities[$taxonomy];
        }

        return 10;
    }

    public function priorityForPostType(string $postType): int
    {
        $priorities = $this->priorities();

        return isset($priorities[$postType]) ? $priorities[$postType] : $this->defaultPriority($postType);
    }

    /**
     * Check exclusions before scheduling a sitemap URL.
     *
     * @param list<string>|null $excluded
     * @param list<string>|null $taxonomies
     */
    public function isExcludedUrl(string $url, ?array $excluded = null, ?array $taxonomies = null): bool
    {
        $taxonomies ??= $this->settings->all()['excluded_taxonomies'];
        if ($taxonomies && in_array($this->taxonomyForUrl($url), $taxonomies, true)) {
            return true;
        }
        $excluded ??= $this->settings->all()['excluded_post_types'];
        if ($excluded === []) {
            return false;
        }

        $postType = $this->postTypeForUrl($url);
        if ($postType !== '' && in_array($postType, $excluded, true)) {
            return true;
        }

        foreach ($excluded as $name) {
            $archiveUrl = get_post_type_archive_link($name);
            if (!is_string($archiveUrl)) {
                continue;
            }
            $archivePath = $this->normalizedPath($archiveUrl);
            $path = $this->normalizedPath($url);
            if ($archivePath !== '' && ($path === $archivePath || strpos($path, $archivePath . '/page/') === 0)) {
                return true;
            }
        }

        return false;
    }

    public function defaultPriority(string $postType): int
    {
        if ($postType === 'page') {
            return 5;
        }

        if ($postType === 'post') {
            return 20;
        }

        return 10;
    }

    public function defaultTaxonomyPriority(string $taxonomy): int
    {
        if ($taxonomy === 'category') {
            return 15;
        }

        if ($taxonomy === 'post_tag') {
            return 25;
        }

        return 15;
    }

    private function postTypeForUrl(string $url): string
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $homePath = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        if ($path === '' || untrailingslashit($path) === untrailingslashit($homePath === '' ? '/' : $homePath)) {
            $frontPageId = (int) get_option('page_on_front');
            if ($frontPageId > 0) {
                $frontPostType = get_post_type($frontPageId);
                return is_string($frontPostType) ? $frontPostType : 'page';
            }

            return get_option('show_on_front') === 'posts' ? 'post' : 'page';
        }

        $postId = url_to_postid($url);
        if ($postId <= 0) {
            return '';
        }

        if ($postId === (int) get_option('page_for_posts')) {
            return 'post';
        }

        $postType = get_post_type($postId);

        return is_string($postType) ? $postType : '';
    }

    private function taxonomyForUrl(string $url): string
    {
        $path = $this->normalizedPath($url);
        if ($path === '') {
            return '';
        }

        $map = $this->termArchiveMap();
        return $map[$path] ?? $map[$this->withoutPagination($path)] ?? '';
    }

    private function withoutPagination(string $path): string
    {
        global $wp_rewrite;
        $base = preg_quote($wp_rewrite->pagination_base ?? 'page', '~');
        return preg_replace('~/' . $base . '/[1-9][0-9]*$~D', '', $path) ?? $path;
    }

    /** @param list<string> $excluded */
    public function isExcludedArchive(string $url, array $excluded): bool
    {
        if ($excluded === []) {
            return false;
        }

        $path = $this->normalizedPath($url);
        $base = $this->withoutPagination($path);
        if ($base === '') {
            return false;
        }
        // Reuse the sitemap index when available. A single queued job needs only its candidate term.
        if (isset($this->termArchiveMap[$path]) || isset($this->termArchiveMap[$base])) {
            return in_array($this->taxonomyForUrl($url), $excluded, true);
        }
        $names = array_values(array_filter(array_diff($excluded, $this->fullyIndexedTaxonomies), 'taxonomy_exists'));
        if (!$names) {
            return false;
        }
        $terms = get_terms([
            'taxonomy' => $names,
            'slug' => sanitize_title(rawurldecode(basename($base))),
            'hide_empty' => false,
            'update_term_meta_cache' => false,
        ]);
        if (is_array($terms)) {
            foreach ($terms as $term) {
                $link = get_term_link($term);
                if (is_string($link) && $this->normalizedPath($link) === $base) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return array<string, string>
     */
    private function termArchiveMap(): array
    {
        if ($this->termArchiveMap !== null) {
            return $this->termArchiveMap;
        }

        $map = [];
        foreach ($this->taxonomies() as $taxonomy) {
            $termIds = get_terms([
                'taxonomy' => $taxonomy->name,
                'hide_empty' => false,
                'fields' => 'ids',
                'number' => 10000,
            ]);

            if (!is_array($termIds)) {
                continue;
            }

            if (count($termIds) < 10000) {
                $this->fullyIndexedTaxonomies[] = $taxonomy->name;
            }
            foreach ($termIds as $termId) {
                $link = get_term_link((int) $termId, $taxonomy->name);
                if (!is_string($link)) {
                    continue;
                }

                $path = $this->normalizedPath($link);
                if ($path !== '') {
                    $map[$path] = (string) $taxonomy->name;
                }
            }
        }

        $this->termArchiveMap = $map;

        return $this->termArchiveMap;
    }

    private function normalizedPath(string $url): string
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return '';
        }

        $homeHost = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($homeHost === '' || $host !== $homeHost) {
            return '';
        }

        $path = (string) ($parts['path'] ?? '/');

        return trim(untrailingslashit($path), '/');
    }
}
