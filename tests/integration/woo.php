<?php
declare(strict_types=1);

use AtlasCache\Cache\CacheKeyGenerator;
use AtlasCache\Config\SettingsRepository;
use AtlasCache\Request\RequestPolicy;
use AtlasCache\Storage\FileCacheStorage;
use AtlasCache\Storage\PathSanitizer;
use AtlasCache\WordPress\Activator;
use AtlasCache\WordPress\PluginFactory;

if (PHP_SAPI !== 'cli') { exit(1); }
ob_start();
require getcwd() . '/wp-load.php';
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE || !defined('WC_VERSION')) {
    throw new RuntimeException('Requires isolated WooCommerce');
}
require __DIR__ . '/helpers.php';
$repo = new SettingsRepository();
$repo->save(['enabled'=>true] + $repo->all());
Activator::activate();
$store = new FileCacheStorage(PluginFactory::paths());
$key = (new CacheKeyGenerator(new PathSanitizer()))->generate('atlas.invalid', '/catalog/');
$server = ['HTTP_HOST'=>'atlas.invalid', 'REQUEST_URI'=>'/catalog/', 'REQUEST_METHOD'=>'GET'];
$store->write($key, 'public', ['post_type'=>'page','generated_at'=>gmdate('c')]);
expectCache(readCache($server) === 'public', 'WooCommerce ' . WC_VERSION . ' public cache hit');
$cookie = [];
add_filter('woocommerce_set_cookie_options', static function ($options, $name, $value) use (&$cookie) {
    if (str_starts_with($name, 'wp_woocommerce_session_')) { $cookie = [$name=>$value]; }
    return $options;
}, 10, 3);
$carts = [];
foreach ([1, 2] as $qty) {
    $id = wp_insert_user(['user_login'=>"customer$qty", 'user_pass'=>wp_generate_password(), 'role'=>'customer']);
    if (is_wp_error($id)) { throw new RuntimeException('Customer creation failed'); }
    wp_set_current_user($id);
    WC()->customer = new WC_Customer($id);
    WC()->session = new WC_Session_Handler();
    WC()->session->init_session_cookie();
    WC()->cart = new WC_Cart();
    $product = new WC_Product_Simple();
    $product->set_name("Fixture $qty");
    $product->set_regular_price('10');
    $product->save();
    $item = WC()->cart->add_to_cart($product->get_id(), $qty);
    expectCache((bool)$item, "customer $qty adds product");
    WC()->cart->set_session();
    WC()->session->set_customer_session_cookie(true);
    WC()->session->save_data();
    expectCache($cookie && str_starts_with(reset($cookie), "$id|"), "session $qty created");
    expectCache(readCache($server, $cookie) === 'wordpress'
        && (new RequestPolicy())->bypassReason($repo->all(), $server, $cookie) !== null, "cart $qty bypasses shared cache");
    $carts[$id] = [$item, $qty];
}
foreach ($carts as $id=>[$item,$qty]) {
    $saved = WC()->session->get_session($id);
    $cart = maybe_unserialize($saved['cart']);
    expectCache(count($cart) === 1 && $cart[$item]['quantity'] === $qty, "isolated persisted cart $qty");
}
expectCache(readCache($server) === 'public', 'public content remains unchanged');
Activator::deactivate();
ob_end_flush();
