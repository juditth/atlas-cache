<?php
declare(strict_types=1);

use AtlasCache\Cache\CacheKeyGenerator;
use AtlasCache\Config\SettingsRepository;
use AtlasCache\Queue\QueueRepository;
use AtlasCache\Queue\QueueWorker;
use AtlasCache\Debug\Logger;
use AtlasCache\Request\RequestPolicy;
use AtlasCache\Storage\FileCacheStorage;
use AtlasCache\Storage\PathSanitizer;
use AtlasCache\WordPress\PluginFactory;
use AtlasCache\WordPress\SitemapUrlCollector;
use AtlasCache\WordPress\InitialExclusions;
use AtlasCache\WordPress\Activator;

if (PHP_SAPI !== 'cli') { exit(1); }
require getcwd() . '/wp-load.php';
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE || !defined('WC_VERSION')) { exit(1); }
require __DIR__ . '/helpers.php';

global $wp_rewrite, $wpdb;
$wp_rewrite->set_permalink_structure('/%postname%/');
$repo = new SettingsRepository();
$repo->save(['enabled'=>true, 'excluded_url_patterns'=>['/manual-only/'],
    'query_string_whitelist'=>['page_id','wc-ajax','sitemap','add-to-cart']] + $repo->all());
$paths = PluginFactory::paths();
$storage = new FileCacheStorage($paths);
$keys = new CacheKeyGenerator(new PathSanitizer());
$queue = new QueueRepository($wpdb);
$policy = new RequestPolicy();
$page = static function (string $slug, int $parent=0): int {
    $id = wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>$slug,'post_name'=>$slug,'post_parent'=>$parent],true);
    if (is_wp_error($id)) { throw new RuntimeException($id->get_error_message()); }
    return $id;
};
$parent = $page('obchod');
$cart = $page('muj-kosik',$parent);
$checkout = $page('zaplatit');
$account = $page('muj-profil');
update_option('woocommerce_cart_page_id',$cart);
update_option('woocommerce_checkout_page_id',$checkout);
update_option('woocommerce_myaccount_page_id',$account);
update_option('woocommerce_myaccount_orders_endpoint','moje-objednavky');
// Simulate first installation with WooCommerce already configured.
$queue->clearAll();
$queue->enqueueUrl(home_url('/muj-profil/'));
delete_option(InitialExclusions::OPTION);
Activator::activate();
$settings = $repo->all();
$check = static function (string $uri, bool $blocked = true) use ($repo,$keys,$queue,$storage,$policy): void {
    $settings = $repo->all();
    $url = home_url($uri);
    $uri = substr($url, strlen('http://atlas.invalid'));
    $request = ['HTTP_HOST'=>'atlas.invalid','REQUEST_URI'=>$uri,'REQUEST_METHOD'=>'GET',
        'QUERY_STRING'=>(string)parse_url($uri, PHP_URL_QUERY)];
    $key = $keys->generate('atlas.invalid', (string)parse_url($uri,PHP_URL_PATH));
    $storage->write($key, 'cached', ['generated_at'=>gmdate('c'),'post_type'=>'page']);
    $expected = $blocked ? 'ExcludedUrl' : null;
    $refresh = ['HTTP_X_ATLAS_CACHE_REFRESH_TOKEN'=>$settings['refresh_token']] + $request;
    expectCache($policy->bypassReason($settings,$request,[]) === $expected
        && $policy->bypassReason($settings,$refresh,[]) === $expected, "write and refresh $uri");
    expectCache(readCache($request) === ($blocked ? 'wordpress' : 'cached'), "early read $uri");
    expectCache(($queue->enqueueUrlDetailed($url) === 'skipped') === $blocked, "queue $uri");
};
expectCache(in_array('/manual-only/', $settings['excluded_url_patterns'], true), 'custom rule preserved');
$lookups = 0;
add_filter('woocommerce_get_cart_page_permalink', static function ($url) use (&$lookups) {
    $lookups++;
    return $url;
});
foreach (['/obchod/muj-kosik','/obchod/muj-kosik/','/zaplatit/order-received/123/',
    '/zaplatit/vlastni-platba/42/','/muj-profil/moje-objednavky/','/muj-profil/edit-address/',
    '/?wc-ajax=get_refreshed_fragments','/?add-to-cart=123','/wp-json/wc/store/v1/cart','/?page_id='.$account] as $uri) {
    $check($uri);
}
$check('/muj-profil-novinky/',false);
$check('/obchod/',false);
$check('/produkt/',false);
$httpRequests = [];
add_filter('pre_http_request', static function ($pre,$args,$url) use (&$httpRequests) {
    $httpRequests[] = $url;
    return ['response'=>['code'=>200], 'headers'=>[], 'body'=>'<urlset><url><loc>' . home_url('/produkt/') . '</loc></url><url><loc>' . home_url('/muj-profil/') . '</loc></url></urlset>'];
},10,3);
$worker = new QueueWorker($queue,$repo,new Logger($paths),$keys,$storage);
$worker->run(50);
expectCache(!in_array(home_url('/muj-profil/'),$httpRequests,true), 'previously queued Woo page not requested');
$targets = (new SitemapUrlCollector())->collect();
expectCache(in_array(home_url('/wp-sitemap.xml'),$httpRequests,true)
    && in_array(home_url('/produkt/'),$targets,true)
    && $queue->enqueueUrlDetailed(home_url('/muj-profil/'))==='skipped', 'sitemap remains a source of public URLs');
expectCache($lookups === 0, 'no Woo page discovery on cache reads, writes or warm-up');
wp_update_post(['ID'=>$account,'post_name'=>'novy-ucet']);
update_option('woocommerce_cart_page_id',$page('kasa'));
Activator::activate();
expectCache($settings['excluded_url_patterns'] === $repo->all()['excluded_url_patterns'], 'no rediscovery after changes or reactivation');
$edited = $repo->all();
$edited['excluded_url_patterns'] = ['/manual-only/'];
$repo->save($edited);
Activator::activate();
expectCache($repo->all()['excluded_url_patterns'] === ['/manual-only/'], 'deleted rules stay deleted');
$wp_rewrite->set_permalink_structure('');
delete_option(InitialExclusions::OPTION);
Activator::activate();
$check('/?page_id='.$checkout);
$check('/?page_id='.$checkout.'0',false);
$check('/',false);
$repo->save(['enabled'=>false]+$repo->all());
