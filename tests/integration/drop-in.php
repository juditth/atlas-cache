<?php
declare(strict_types=1);

use AtlasCache\Cache\CacheKeyGenerator;
use AtlasCache\Config\RuntimeConfigWriter;
use AtlasCache\Config\SettingsRepository;
use AtlasCache\Queue\QueueRepository;
use AtlasCache\Request\RequestPolicy;
use AtlasCache\Request\ResponsePolicy;
use AtlasCache\Storage\FileCacheStorage;
use AtlasCache\Storage\PathSanitizer;
use AtlasCache\WordPress\Activator;
use AtlasCache\WordPress\PluginFactory;

if (PHP_SAPI !== 'cli') { exit(1); }
require getcwd() . '/wp-load.php';
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE) { throw new RuntimeException('Disposable site required'); }

require __DIR__ . '/helpers.php';
$config = ABSPATH . 'wp-config.php';
$originalConfig = file_get_contents($config);
$repo = new SettingsRepository();
$options = $repo->all();
$options['enabled'] = true;
$options['ttl'] = 300;
$options['stale_while_revalidate'] = false;
$repo->save($options);
Activator::activate();
expectCache(str_contains(file_get_contents($config), 'BEGIN Atlas Cache WP_CACHE'), 'activation sets WP_CACHE');
$paths = PluginFactory::paths();
$storage = new FileCacheStorage($paths);
$writer = new RuntimeConfigWriter($paths, $repo);
$key = (new CacheKeyGenerator(new PathSanitizer()))->generate('atlas.invalid', '/catalog/');
$server = ['HTTP_HOST'=>'atlas.invalid', 'REQUEST_URI'=>'/catalog/', 'REQUEST_METHOD'=>'GET'];
$policy = new RequestPolicy();
expectCache(readCache($server) === 'wordpress', 'empty cache falls through');
$storage->write($key, 'catalog', ['post_type'=>'page', 'generated_at'=>gmdate('c')]);
expectCache(readCache($server) === 'catalog', 'anonymous page hit');
$repo->save(['excluded_taxonomies'=>['category']] + $options);
expectCache(readCache($server) === 'wordpress', 'legacy cache without taxonomy is rebuilt');
foreach (['category'=>'wordpress', 'post_tag'=>'catalog', ''=>'catalog'] as $taxonomy=>$expected) {
    $storage->write($key, 'catalog', ['post_type'=>'page', 'taxonomy'=>$taxonomy, 'generated_at'=>gmdate('c')]);
    expectCache(readCache($server) === $expected, 'taxonomy read policy: '.$taxonomy);
}
$repo->save($options);
foreach (['text/markdown','text/x-markdown','application/markdown'] as $accept) {
    $request = ['HTTP_ACCEPT'=>$accept] + $server;
    expectCache(readCache($request) === 'wordpress', 'Markdown bypasses cached HTML: '.$accept);
    expectCache($policy->bypassReason($options, $request, []) === 'Markdown', 'Markdown bypasses HTML storage');
}
expectCache(readCache(['REQUEST_METHOD'=>'HEAD'] + $server) === '', 'HEAD has no body');

foreach (['wordpress_logged_in_fixture', 'wp-postpass_fixture', 'woocommerce_cart_hash',
          'wp_woocommerce_session_fixture', 'woocommerce_items_in_cart'] as $name) {
    $cookies = [$name=>'fixture'];
    expectCache($policy->bypassReason($repo->all(), $server, $cookies) !== null
        && readCache($server, $cookies) === 'wordpress', "skip read and write for $name");
}
foreach (['/cart/', '/checkout/', '/my-account/', '/wp-admin/'] as $path) {
    $request = ['REQUEST_URI'=>$path] + $server;
    $routeKey = (new CacheKeyGenerator(new PathSanitizer()))->generate('atlas.invalid', $path);
    $storage->write($routeKey, 'fixture', ['post_type'=>'page', 'generated_at'=>gmdate('c')]);
    expectCache($policy->bypassReason($repo->all(), $request, []) !== null
        && readCache($request) === 'wordpress', "excluded path $path");
}
foreach (['/wp-sitemap.xml','/wp-sitemap-posts-page-1.xml','/sitemap_index.xml','/product-sitemap12.xml',
          '/mapy/sitemap-2.xml.gz','/wp-sitemap.xsl','/?sitemap=posts&sitemap_n=1'] as $uri) {
    $request = ['REQUEST_URI'=>$uri,'QUERY_STRING'=>(string)parse_url($uri,PHP_URL_QUERY)] + $server;
    $mapKey = (new CacheKeyGenerator(new PathSanitizer()))->generate('atlas.invalid', (string)parse_url($uri, PHP_URL_PATH));
    $storage->write($mapKey, 'map', ['generated_at'=>gmdate('c')]);
    expectCache($policy->bypassReason($repo->all(), $request, []) === 'ExcludedUrl'
        && readCache($request) === 'wordpress', "automatic sitemap exclusion $uri");
}
expectCache($policy->bypassReason($repo->all(), ['REQUEST_URI'=>'/blog/how-to-build-a-map/']+$server, []) === null, 'ordinary article allowed');
// Save through the regular options hook. Hits, writes, internal refresh and queue must agree.
$original = $repo->all();
$rules = $original;
$rules['excluded_url_patterns'] = array_merge($rules['excluded_url_patterns'], [
    '*/archive/*', '/shop/*/preview', '*.pdf', '/a+b/*/v1.0', '/folder/**/x*/end',
]);
$rules['query_string_whitelist'] = ['ref'];
$repo->save($rules);
$queue = new QueueRepository($GLOBALS['wpdb']);
foreach ([
    '/archive'=>true, '/archive/'=>true, '/news/ARCHIVE/2026/12/'=>true,
    '/archive-news/'=>false, '/news/archives/'=>false, '/blog/?ref=/archive/'=>false,
    '/shop/category/123/preview/?ref=abc'=>true, '/shop/abc/preview/full/'=>false,
    '/other/shop/123/preview/'=>false, '/docs/file.pdf'=>true, '/docs/fileXpdf'=>false,
    '/a+b/test/v1.0/'=>true, '/aaab/test/v1x0'=>false, '/folder/abc/xyz/123/end'=>true,
] as $uri=>$exclude) {
    $request = ['REQUEST_URI'=>$uri, 'QUERY_STRING'=>(string)parse_url($uri, PHP_URL_QUERY)] + $server;
    $routeKey = (new CacheKeyGenerator(new PathSanitizer()))->generate('atlas.invalid', (string)parse_url($uri, PHP_URL_PATH));
    $storage->write($routeKey, 'stored', ['post_type'=>'page', 'generated_at'=>gmdate('c')]);
    $refresh = ['HTTP_X_ATLAS_CACHE_REFRESH_TOKEN'=>$rules['refresh_token']] + $request;
    $expected = $exclude ? 'ExcludedUrl' : null;
    expectCache($policy->bypassReason($rules, $request, []) === $expected
        && $policy->bypassReason($rules, $refresh, []) === $expected
        && readCache($request) === ($exclude ? 'wordpress' : 'stored')
        && ($queue->enqueueUrlDetailed('http://atlas.invalid'.$uri) === 'skipped') === $exclude,
        "wildcard read, write, refresh and queue $uri");
}
$repo->save($original);
expectCache(readCache(['REQUEST_URI'=>'/archive/']+$server) === 'stored', 'removing wildcard restores normal lookup');
$response = new ResponsePolicy();
foreach (['X-Robots-Tag: noindex', 'Cache-Control: private', 'Cache-Control: no-store', 'Set-Cookie: fixture=1'] as $header) {
    expectCache($response->bypassReason(200, [$header], '<html>account</html>') !== null, $header);
}
expectCache($response->bypassReason(200, ['Content-Type: text/html'], '<html>page</html>') === null, 'public response');
$storage->write($key, 'old', ['post_type'=>'page', 'generated_at'=>gmdate('c', time()-3600)]);
expectCache(readCache($server) === 'wordpress', 'expired page ignored');
$options = $repo->all();
$options['stale_while_revalidate'] = true;
$repo->save($options);
$writer->write();
expectCache(readCache($server) === 'old', 'stale page while revalidating');
$storage->purge($key);
expectCache(readCache($server) === 'wordpress', 'purge invalidates page');
$html = '<html><head><title>Catalog</title><link rel="canonical" href="https://atlas.invalid/catalog/"><meta name="robots" content="index,follow"></head><body>Catalog</body></html>';
foreach (['private', 'password', 'delete'] as $change) {
    $id = wp_insert_post(['post_type'=>'page', 'post_status'=>'publish', 'post_title'=>'Catalog']);
    expectCache($id > 0, 'public fixture created');
    $storage->write($key, $html, ['post_type'=>'page','generated_at'=>gmdate('c')]);
    expectCache(readCache($server) === $html, 'preserve title, canonical and robots');
    if ($change === 'delete') {
        wp_delete_post($id, true);
    } else {
        $fields = $change === 'private' ? ['post_status'=>'private'] : ['post_password'=>wp_generate_password()];
        wp_update_post(['ID'=>$id] + $fields);
    }
    expectCache(readCache($server) === 'wordpress', "immediate invalidation on $change");
}
Activator::deactivate();
expectCache(!file_exists(WP_CONTENT_DIR.'/advanced-cache.php') && !$repo->isEnabled(), 'deactivation removes drop-in');
expectCache(file_get_contents($config) === $originalConfig, 'deactivation restores wp-config.php byte for byte');
