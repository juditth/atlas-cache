<?php
use AtlasCache\Admin\AdminMenu;
use AtlasCache\Config\SettingsRepository;
use AtlasCache\WordPress\Plugin;
use AtlasCache\WordPress\CacheWarmupPriorityResolver;
use AtlasCache\Queue\QueueRepository;
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE || PHP_SAPI!=='cli') exit(1);
$menu=plugin_hook('admin_init',AdminMenu::class,'handleActions');
$plugin=plugin_hook('init',Plugin::class,'syncSchedules');
$key=new \AtlasCache\Cache\CacheKey('example.invalid','cs','mobile',['shop','books']);
$segments=$key->pathSegments();
$segments[]='changed';
verify_case($key->host()==='example.invalid' && $key->language()==='cs' && $key->variant()==='mobile'
    && $key->pathSegments()===['shop','books'] && $key->debugKey()==='example.invalid/cs/mobile/shop/books'
    && $key->relativeDirectory()===implode(DIRECTORY_SEPARATOR,['example.invalid','cs','mobile','shop','books']),
    'Cache key components and stable directory');
$linksHook='plugin_action_links_'.plugin_basename(ATLAS_CACHE_FILE);
$links=apply_filters($linksHook,['original']);
verify_case(count($links)===2 && $links[1]==='original' && str_contains($links[0],admin_url('admin.php?page=atlas-cache-settings')),'Cache settings shortcut');
wp_set_current_user(0);
verify_case(apply_filters($linksHook,['original'])===['original'],'Guest has no Cache shortcut');
wp_set_current_user($manager);
$repo=new SettingsRepository();
$q=new QueueRepository($GLOBALS['wpdb']);
$dropin=WP_CONTENT_DIR.'/advanced-cache.php';
$rules=ABSPATH.'.htaccess';
$tool=static function($name) use($menu) {
    $location=submit_case([$menu,'handleActions'],['atlas_cache_tool'=>$name,'_wpnonce'=>wp_create_nonce('atlas_cache_tools')]);
    verify_case(str_contains($location,'atlas-cache-tool=1'),"Tool redirect: $name");
};
$save=static function($name,$data) use($menu) {
    $key='atlas_cache_save_'.$name;
    $location=submit_case([$menu,'handleActions'],$data+[$key=>'1','_wpnonce'=>wp_create_nonce($key)]);
    verify_case(str_contains($location,'atlas-cache-updated=1'),"Save $name");
};
$barAction=static function($name,$url='') use($menu) {
    return submit_case([$menu,'handleToolbarAction'],[],302,['atlas_cache_tool'=>$name,'atlas_cache_url'=>$url,
        '_wpnonce'=>wp_create_nonce('atlas_cache_toolbar')],'GET');
};
wp_set_current_user(0);
submit_case([$menu,'handleToolbarAction'],[],500,[],'GET');
submit_case([$menu,'handleActions'],['atlas_cache_tool'=>'enable-cache'],0);
wp_set_current_user($manager);
submit_case([$menu,'handleActions'],['atlas_cache_tool'=>'enable-cache','_wpnonce'=>'invalid'],403);
verify_case(!$repo->isEnabled(),'Unauthorized change');
$category=wp_insert_term('Orchard','category')['term_id'];
$article=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'Apples','post_category'=>[$category]]);
$page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Garden']);
$permalink=get_permalink($page);
$term=get_term_link($category,'category');
$tagId=wp_insert_term('Orchard','post_tag')['term_id'];
wp_set_post_terms($article,[$tagId],'post_tag');
$tagUrl=get_term_link($tagId,'post_tag');
if (taxonomy_exists('product_cat')) {
    $productCategory=wp_insert_term('Orchard','product_cat')['term_id'];
    $productUrl=get_term_link($productCategory,'product_cat');
    $productId=wp_insert_post(['post_type'=>'product','post_status'=>'publish','post_title'=>'Orchard product']);
    wp_set_post_terms($productId,[$productCategory],'product_cat');
}
$requests=[];
$http=static function($prev,$args,$url) use(&$requests,$term,$article,$permalink) {
    $requests[]=$url;
    $body=match(wp_parse_url($url,PHP_URL_PATH)) {
        '/wp-sitemap.xml'=>'<sitemapindex><sitemap><loc>'.home_url('/catalog.xml').'</loc></sitemap></sitemapindex>',
        '/catalog.xml'=>'<urlset><url><loc>'.$permalink.'</loc></url><url><loc>'.get_permalink($article).'</loc></url><url><loc>'.$term.'</loc></url></urlset>',
        default=>'<html><body>Garden</body></html>'
    };
    return ['headers'=>new WpOrg\Requests\Utility\CaseInsensitiveDictionary(['x-cache'=>'fixture','age'=>'42','content-encoding'=>'gzip']),
        'response'=>['code'=>200,'message'=>'OK'],'body'=>$body,'cookies'=>[]];
};
add_filter('pre_http_request',$http,100,3);
foreach (['run-worker','enable-wp-cache','install-dropin','queue-revalidate-all'] as $name) $tool($name);
verify_case(!is_file($dropin) && !$q->countPending(),'Disabled tools');
$settings=['enabled'=>1,'ttl'=>3,'worker_batch_size'=>999,'frontend_debug_enabled'=>1,'debug_headers'=>1,'debug_log'=>1,
    'post_type_priorities'=>['page'=>3,'post'=>0],'taxonomy_priorities'=>['category'=>64],'excluded_post_types'=>['post'=>1]];
$save('settings',$settings);
$s=$repo->all();
verify_case($s['enabled'] && $s['ttl']===60 && $s['worker_batch_size']===50 && $s['frontend_debug_enabled_at']>0,'Settings normalization');
verify_case($s['post_type_priorities']['post']===1 && $s['excluded_post_types']===['post'],'Post priority and exclusions');
verify_case(is_file($dropin) && wp_next_scheduled('atlas_cache_process_queue'),'Activation installs drop-in and cron');
verify_case(in_array(home_url('/catalog.xml'),$requests,true),'Nested sitemap loaded');
$priority=new CacheWarmupPriorityResolver($repo);
verify_case($priority->priorityForUrl($permalink)===3 && $priority->isExcludedUrl(get_permalink($article)),'Page priority and exclusion');
verify_case($priority->priorityForUrl($term)===64 && $priority->priorityForUrl(trailingslashit($term).'page/2/')===64,'Term pagination priority');
$q->clearAll();
verify_case($q->enqueueUrl($term), 'Archive queued before exclusion');
$save('settings',['excluded_taxonomies'=>['category'=>1,'invented'=>1]]+$settings);
verify_case($repo->all()['excluded_taxonomies']===['category'],'Only registered taxonomy saved');
ob_start();
$menu->settings();
$form=ob_get_clean();
verify_case(str_contains($form,esc_html(AtlasCache\WordPress\PluginFactory::paths()->logsRoot())),'Settings show the actual log directory');
verify_case(str_contains($form,'name="excluded_taxonomies[category]" value="1" checked')
    && str_contains($form,'name="excluded_taxonomies[post_tag]"'),'Archive checkboxes');
$paged=trailingslashit($term).'page/2/';
verify_case($priority->isExcludedUrl($term) && $priority->isExcludedUrl($paged)
    && !$priority->isExcludedUrl($permalink) && !$priority->isExcludedUrl(get_permalink($article),[]),'Only taxonomy archives excluded');
verify_case($q->enqueueUrlDetailed($paged)==='skipped' && $q->enqueueUrl($paged,10,'purge'),'Skip archive warmup but allow purge');
$requests=[];
$plugin->processQueue();
$archiveStatus=$GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT status FROM {$q->table()} WHERE url=%s",$term));
verify_case(!in_array($term,$requests,true) && $archiveStatus==='done','Skip previously queued archive');
$q->clearAll();
$save('settings',$settings);
verify_case(!$priority->isExcludedUrl($term) && $repo->all()['excluded_taxonomies']===[],'Re-enable taxonomy');
update_option('page_on_front',$page);
update_option('show_on_front','page');
verify_case($priority->priorityForUrl(home_url('/'))===3,'Static front page');
update_option('show_on_front','posts');
$save('rules',['excluded_url_patterns'=>" /secret/\n*/archive/*\n", 'sensitive_cookies'=>"custom_cart\n", 'query_string_whitelist'=>'ref']);
verify_case(in_array('*/archive/*',$repo->all()['excluded_url_patterns'],true) && in_array('custom_cart',$repo->all()['sensitive_cookies'],true),'Rule persistence');
if (!is_file($rules)) file_put_contents($rules, '# Fixture'.PHP_EOL);
$tool('install-htaccess-browser-cache');
verify_case(is_file($rules) && str_contains(file_get_contents($rules),'Atlas Cache'),'Managed server rules');
$save('browser_cache',['browser_cache_days'=>['images'=>9,'fonts'=>20]]);
verify_case($repo->all()['browser_cache_days']['images']===9,'Browser TTL');
delete_option('atlas_cache_browser_rules_version');
$plugin->migrateBrowserRules();
verify_case((int)get_option('atlas_cache_browser_rules_version')===3,'Browser rule migration');
$tool('remove-htaccess-browser-cache');
verify_case(!is_file($rules) || !str_contains(file_get_contents($rules),'Atlas Cache'),'Remove rules');
foreach (['enable-wp-cache','install-dropin','rewrite-config','queue-revalidate-all'] as $name) $tool($name);
verify_case($q->countPending()>0,'Revalidation queued');
$_GET=['post'=>$page,'atlas-cache-updated'=>1,'atlas-cache-tool'=>1];
show_admin_bar(true);
require_once ABSPATH.WPINC.'/class-wp-admin-bar.php';
$bar=new WP_Admin_Bar();
$menu->registerAdminBar($bar);
verify_case($bar->get_node('atlas-cache-purge-page') && $bar->get_node('atlas-cache-queue'),'Admin toolbar');
$previousUri=$_SERVER['REQUEST_URI'];
set_current_screen('front');
try {
    $_SERVER['REQUEST_URI']='/books/novels/';
    $front=new WP_Admin_Bar();
    $menu->registerAdminBar($front);
    foreach (['purge-page','revalidate-page'] as $action) {
        $node=$front->get_node('atlas-cache-'.$action);
        verify_case((bool)$node,'Missing public toolbar action '.$action);
        parse_str(wp_parse_url(html_entity_decode($node->href,ENT_QUOTES),PHP_URL_QUERY),$args);
        verify_case($args['atlas_cache_tool']===$action && $args['atlas_cache_url']===home_url('/books/novels/')
            && $args['atlas_cache_redirect']===home_url('/books/novels/')
            && wp_verify_nonce($args['_wpnonce'],'atlas_cache_toolbar'),'Public toolbar target and return URL');
    }
    $_SERVER['REQUEST_URI'].='?page=2';
    $front=new WP_Admin_Bar();
    $menu->registerAdminBar($front);
    verify_case(!$front->get_node('atlas-cache-purge-page') && !$front->get_node('atlas-cache-revalidate-page')
        && $front->get_node('atlas-cache-queue'),'No page-specific actions for query URLs');
} finally {
    $_SERVER['REQUEST_URI']=$previousUri;
    set_current_screen('dashboard');
}
foreach (['queue','log','diagnostics','tools','settings','rules'] as $view) {
    ob_start(); $menu->$view(); $html=ob_get_clean();
    verify_case((!in_array($view,['tools','rules','settings','queue']) || str_contains($html,'notice-success')) && str_contains($html,'atlas-admin'),"Rendered $view");
}
$_GET=['atlas-cache-browser-error'=>1];
ob_start(); $menu->settings(); $html=ob_get_clean();
verify_case(str_contains($html,'notice-error'),'Error notice');
$_GET=[];
$q->clearAll();
$barAction('revalidate-page','https://other.invalid/example/');
verify_case(!$q->countPending(),'Reject external toolbar URL');
$barAction('revalidate-page',$permalink);
verify_case($q->countPending()===1,'Individual revalidation');
$barAction('purge-page',$permalink);
$barAction('purge-all');
$barAction('revalidate-site');
$tool('run-worker');
verify_case(!empty(get_option('atlas_cache_diagnostics')['last_worker_run']),'Manual worker');
$plugin->revalidateSite();
$plugin->processQueue();
$plugin->cleanupLogs();
$subscriber=plugin_hook('save_post',AtlasCache\WordPress\ContentChangeSubscriber::class,'onSavePost');
$q->clearAll();
$subscriber->onGlobalChange();
verify_case($q->countPending()>=2,'Global updates queue sitemap');
$q->clearAll();
$template=get_post($page);
$template->post_type='wp_template_part';
$subscriber->onSavePost($page,$template,true);
verify_case($q->countPending()>=2,'Shared template invalidation');
$q->clearAll();
$subscriber->onSavePost($article,get_post($article),true);
verify_case(!$q->countPending(),'Excluded post not queued');
$policy=new AtlasCache\Request\RequestPolicy();
foreach (['Admin'=>['REQUEST_URI'=>'/wp-admin/edit.php'],'Ajax'=>['HTTP_X_REQUESTED_WITH'=>'XMLHttpRequest'],
    'QueryString'=>['QUERY_STRING'=>'unknown=1'],'HostMismatch'=>['HTTP_HOST'=>'other.invalid'],
    'ExcludedUrl'=>['REQUEST_URI'=>'/MATCH/']] as $reason=>$server) {
    verify_case($policy->bypassReason(['excluded_url_patterns'=>['','=/match/']]+$s,$server+['HTTP_HOST'=>'example.invalid'],[],false,['example.invalid'])===$reason,'Request policy '.$reason);
}
verify_case($policy->bypassReason([],[],[])==='Disabled','Disabled policy');
$work=static function($prev,$args,$url) use($permalink) {
    return $url===$permalink ? new WP_Error('timeout','Temporary failure') :
        ['response'=>['code'=>200],'headers'=>new WpOrg\Requests\Utility\CaseInsensitiveDictionary(['x-atlas-cache'=>'MISS','x-atlas-cache-reason'=>'Stored'])];
};
add_filter('pre_http_request',$work,101,3);
$q->enqueueMany([$permalink,$term]);
$plugin->processQueue();
$counts=$q->countsByStatus();
verify_case($counts['pending']===1 && $counts['done']===1,'Worker stores successful responses and retries timeouts');
remove_filter('pre_http_request',$work,101);
$q->clearAll();
$conflicts=static fn($plugins)=>array_merge($plugins,['wp-rocket/wp-rocket.php','contact-form-7/wp-contact-form-7.php']);
add_filter('option_active_plugins',$conflicts);
$offline=static fn()=>new WP_Error('offline','Fixture unavailable');
add_filter('pre_http_request',$offline,101);
delete_transient('atlas_cache_external_cache_headers');
delete_transient('atlas_cache_compression_status');
ob_start(); $menu->diagnostics(); $diagnostics=ob_get_clean();
verify_case(str_contains($diagnostics,'WP Rocket') && str_contains($diagnostics,'Contact Form 7') && str_contains($diagnostics,'Fixture unavailable'),'Compatibility and failed probes');
remove_filter('pre_http_request',$offline,101);
remove_filter('option_active_plugins',$conflicts);
foreach (['','invalid xml','<sitemapindex><sitemap><loc>https://other.invalid/site.xml</loc></sitemap></sitemapindex>'] as $xml) {
    $mock=static function($prev,$args,$url) use ($xml) {
        verify_case(str_starts_with($url,home_url('/')),'Unexpected sitemap request');
        return ['response'=>['code'=>200],'body'=>$xml];
    };
    add_filter('pre_http_request',$mock,101,3);
    $fallback=(new AtlasCache\WordPress\SitemapUrlCollector())->collect();
    verify_case(in_array(home_url('/'),$fallback,true) && in_array($permalink,$fallback,true),'Fallback to published content');
    remove_filter('pre_http_request',$mock,101);
}
verify_case(wp_next_scheduled('atlas_cache_revalidate_site')!==false,'Revalidation rescheduled');
// Serve the same URL with private and then public headers in the disposable site.
wp_mkdir_p(WPMU_PLUGIN_DIR);
$fixture=WPMU_PLUGIN_DIR.'/atlas-test-response.php';
file_put_contents($fixture,<<<'END'
<?php
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE) exit;
add_action('template_redirect',static function(){
    $mode=$_SERVER['HTTP_X_FIXTURE_PRIVATE']??'';
    $private=$mode!=='';
    if ($mode==='cookie') header('Set-Cookie: fixture=1');
    if ($mode==='robots') header('X-Robots-Tag: noindex');
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: '.(in_array($mode,['private','no-store'],true)?$mode:'public'));
    echo '<!doctype html><html><body>'.($private?'Private fixture':'Public fixture').'</body></html>';
    exit;
},1);
END);
$fetch=static function($headers=[],$path="/") {
    $context=stream_context_create(['http'=>['header'=>$headers,'timeout'=>25,'follow_location'=>0]]);
    $body=file_get_contents(getenv('ATLAS_FRONT_URL').$path,false,$context);
    verify_case(is_string($body) && preg_match('~^HTTP/\S+ 200 ~',$http_response_header[0]),'Local HTTP request failed');
    return $body;
};
try {
    $archivePath=wp_parse_url($term,PHP_URL_PATH);
    $articlePath=wp_parse_url(get_permalink($article),PHP_URL_PATH);
    $save('settings',['excluded_taxonomies'=>['category'=>1],'excluded_post_types'=>[]]+$settings);
    verify_case(str_contains($fetch([],wp_parse_url($tagUrl,PHP_URL_PATH)),'Atlas Cache: MISS'),'Same slug in another taxonomy remains cacheable');
    foreach ([1,2] as $attempt) {
        $archiveBody=$fetch([],$archivePath);
        verify_case(str_contains($archiveBody,'Public fixture') && !str_contains($archiveBody,'Atlas Cache:'),'Excluded archive bypasses storage and hits');
    }
    verify_case(str_contains($fetch([],$articlePath),'Atlas Cache: MISS') && str_contains($fetch([],$articlePath),'Atlas Cache: HIT'),'Individual article remains cacheable');
    $save('settings',['excluded_taxonomies'=>['post_tag'=>1,'product_cat'=>1],'excluded_post_types'=>[]]+$settings);
    verify_case(!str_contains($fetch([],wp_parse_url($tagUrl,PHP_URL_PATH)),'Atlas Cache:'),'Exclude a previously cached tag');
    if (isset($productUrl)) {
        verify_case($priority->isExcludedUrl($productUrl) && !$priority->isExcludedUrl(get_permalink($productId)),'WooCommerce archive only');
        verify_case(!str_contains($fetch([],wp_parse_url($productUrl,PHP_URL_PATH)),'Atlas Cache:'),'Product category bypass');
        verify_case(str_contains($fetch([],wp_parse_url(get_permalink($productId),PHP_URL_PATH)),'Atlas Cache: MISS'),'Individual product remains cacheable');
    }
    $save('settings',$settings);
    verify_case(str_contains($fetch([],$archivePath),'Atlas Cache: MISS') && str_contains($fetch([],$archivePath),'Atlas Cache: HIT'),'Archive cached after restoring settings');
    verify_case(!str_contains($fetch(),'Atlas Cache: MISS'),'Excluded posts homepage');
    update_option('show_on_front','page');
    foreach (['private','no-store','cookie','robots'] as $mode) {
        $private=$fetch(['X-Fixture-Private: '.$mode,'X-Atlas-Cache-Refresh-Token: '.$repo->ensureRefreshToken()]);
        verify_case(str_contains($private,'Private fixture') && !str_contains($private,'stored='),'Uncacheable refresh '.$mode);
    }
    $public=$fetch();
    $hit=$fetch();
    verify_case(str_contains($public,'Public fixture') && str_contains($public,'Atlas Cache: MISS') &&
        str_contains($hit,'Atlas Cache: HIT') && !str_contains($hit,'Private fixture'),'Public cache isolation: '.substr($public,0,110).' / '.substr($hit,0,110));
} finally { unlink($fixture); update_option('show_on_front','posts'); }
$save('settings',['enabled'=>1,'debug_log'=>1]);
verify_case($repo->all()['frontend_debug_enabled_at']===0,'Debug timer reset');
foreach (['purge-all','disable-cache','enable-cache','disable-wp-cache','enable-cache','disable-dropin'] as $name) $tool($name);
verify_case(!$repo->isEnabled() && !is_file($dropin) && !$q->countPending() && !wp_next_scheduled('atlas_cache_process_queue'),'Disabled cache cleanup');
$plugin->processQueue();
$plugin->revalidateSite();
$plugin->cleanupLogs();
$paths=new AtlasCache\Storage\CachePaths(WP_CONTENT_DIR.'/cache/atlas-cache');
$logger=new AtlasCache\Debug\Logger($paths);
$logger->log('fixture','first');
$logger->log('fixture','last');
$file=$paths->logsRoot().'/'.gmdate('Y-m-d').'.log';
verify_case(str_ends_with($logger->readLines($file,1)[0],'last') && !$logger->readLines(ABSPATH.'wp-config.php'),'Bounded log viewer');
$old=$paths->logsRoot().'/old.log';
touch($old,time()-3*DAY_IN_SECONDS);
$logger->cleanup(2);
verify_case(!is_file($old) && in_array($file,$logger->files(),true),'Log retention');
$q->enqueueMany([$permalink,$term]);
$row=$q->claimNext();
$q->markFailed((int)$row['id'],'temporary');
$next=$q->claimNext();
verify_case($next['id']!==$row['id'],'Retry delay');
$GLOBALS['wpdb']->update($q->table(),['locked_until'=>'2001-01-01 00:00:00'],['id'=>$next['id']]);
verify_case($q->releaseStaleLocks()===1,'Release stale claim');
$retry=$q->claimNext();
$q->markFailed((int)$retry['id'],'permanent',false);
verify_case($retry['id']===$next['id'] && !$q->claimNext(),'Terminal failure');
$q->clearAll();
$foreign="<?php // Other plugin\n";
file_put_contents($dropin,$foreign);
$repo->save(['enabled'=>true]+$repo->all());
verify_case(!$repo->isEnabled() && file_get_contents($dropin)===$foreign && !wp_next_scheduled('atlas_cache_process_queue'),'Preserve foreign drop-in and roll back');
$_GET=['atlas-cache-updated'=>1,'atlas-cache-tool'=>1,'atlas_cache_log_file'=>'missing.log'];
ob_start(); $menu->tools(); $menu->diagnostics(); $menu->log(); $report=ob_get_clean();
verify_case(str_contains($report,'notice-error') && str_contains($report,basename($file)),'Conflict shown and missing log falls back to latest');
$_GET=[];
unlink($dropin);
$config=ABSPATH.'wp-config.php';
$original=file_get_contents($config);
$editor=new AtlasCache\WordPress\WpConfigEditor();
foreach (["define('WP_CACHE', getenv('CACHE'));","define('WP_CACHE', true);\ndefine('WP_CACHE', false);"] as $line) {
    $fixture="<?php\n".$line."\n".substr($original,5);
    file_put_contents($config,$fixture);
    try {
        $editor->disableCacheExplicitly();
        throw new LogicException('Ambiguous config accepted');
    } catch (RuntimeException $expected) {}
    verify_case(file_get_contents($config)===$fixture,'Ambiguous config unchanged');
}
foreach (["/* That's all, stop editing! Happy publishing. */",'// custom bootstrap'] as $end) {
    file_put_contents($config,"<?php\n".$end."\n");
    $editor->enableCache();
    verify_case(str_contains(file_get_contents($config),'BEGIN Atlas Cache'),'Insert without standard bootstrap');
    $editor->disableCache();
    verify_case(!str_contains(file_get_contents($config),'BEGIN Atlas Cache'),'Remove without standard bootstrap');
}
foreach (["const WP_CACHE = false;","define('WP_CACHE', getenv('CACHE'));"] as $line) {
    $fixture="<?php\n".$line."\n";
    file_put_contents($config,$fixture);
    try {
        $editor->enableCache();
        throw new LogicException('Custom WP_CACHE overwritten');
    } catch (RuntimeException $expected) {}
    verify_case(file_get_contents($config)===$fixture,'Leave custom WP_CACHE intact');
}
file_put_contents($config,"<?php\nconst WP_CACHE = false;\n");
$repo->save(['enabled'=>true]+$repo->all());
verify_case(!$repo->isEnabled() && !is_file($dropin),'Rollback when config cannot be managed');
$original="<?php\ndefine('WP_CACHE', false);\n".substr($original,5);
file_put_contents($config,$original);
$editor->disableCacheExplicitly();
verify_case(file_get_contents($config)===$original,'Already disabled');
$repo->save(['enabled'=>true]+$repo->all());
$tool('install-htaccess-browser-cache');
verify_case(is_file($dropin) && str_contains(file_get_contents($rules),'Atlas Cache'),'Re-enable before uninstall');
define('WP_UNINSTALL_PLUGIN','atlas-cache/atlas-cache.php');
require WP_PLUGIN_DIR.'/atlas-cache/uninstall.php';
verify_case(!is_file($dropin) && !is_file($file) && !str_contains(file_get_contents($rules),'Atlas Cache')
    && !str_contains(file_get_contents($config),'BEGIN Atlas Cache') && str_contains(file_get_contents($config),"define('WP_CACHE', false);")
    && get_option(SettingsRepository::OPTION_NAME)===false,'Uninstall cleanup');
echo "PASS Cache settings, nested sitemap, browser rules, toolbar, revalidation, retention, recovery and uninstall\n";
