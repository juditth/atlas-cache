=== Atlas Cache ===
Contributors: jitka88
Tags: cache, page cache, html cache, performance, advanced-cache
Requires at least: 7.0
Tested up to: 7.2
Stable tag: 1.1.0
Requires PHP: 8.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Simple and predictable HTML page cache for WordPress, powered by the advanced-cache.php drop-in.

== Description ==

Atlas Cache is a focused HTML page cache plugin for WordPress.

It stores public HTML responses and serves cache hits early through the `advanced-cache.php` drop-in, before WordPress fully boots. The plugin is intentionally narrow: it does not optimize CSS, JavaScript, images, CDN delivery, databases or object cache.

Main features:

* Early public HTML cache through `advanced-cache.php`.
* File cache stored in `wp-content/cache/atlas-cache/`.
* Separate admin pages for settings, cache rules, queue, log, tools and diagnostics.
* Purge and revalidate actions for pages and the whole site.
* Purge page/site deletes cache immediately, then queues a rebuild (site rebuild uses sitemap URLs). With cache disabled, Purge site only deletes files.
* Revalidate page/site queues a refresh and keeps existing HTML available until the new version replaces it.
* Background queue with debounce after content changes.
* Configurable automatic site revalidation every 1–365 days through WP-Cron (seven days by default).
* Admin bar shortcuts for purge and revalidate actions.
* Cache status headers with optional detailed debug headers.
* Optional frontend debug comment with automatic expiry.
* Diagnostics for drop-in status, server cache headers, known page-cache plugin conflicts, form plugins and WooCommerce.
* Self-hosted update support through an HTTPS JSON manifest.

Atlas Cache only caches public HTML. Logged-in users, admin requests, POST requests, Ajax, REST, XML-RPC, excluded URLs, sensitive cookies and private responses are bypassed.

== Installation ==

1. Upload the `atlas-cache` folder to `/wp-content/plugins/`.
2. Activate Atlas Cache in WordPress admin.
3. Make sure `WP_CACHE` is enabled in `wp-config.php`.
4. Go to **Atlas Cache -> Diagnostics** and confirm that the drop-in is active.
5. Configure cache rules in **Atlas Cache -> Cache rules**.

== Frequently Asked Questions ==

= What does HIT mean? =

`HIT` means Atlas Cache served a stored HTML file.

= What does MISS mean? =

`MISS` means no stored HTML was served and WordPress generated the response.

= What does BYPASS mean? =

`BYPASS` means the request was intentionally skipped, for example because it is admin, logged-in, Ajax, POST, REST, excluded or has a sensitive cookie.

= Does Atlas Cache cache WooCommerce checkout or cart pages? =

On first activation Atlas Cache adds sitemap rules and, if WooCommerce is active, the configured cart, checkout and account URLs to Cache rules. Paths include their child endpoints. Plain permalinks use page_id. WooCommerce session and cart cookies are also excluded by default.

The list is editable. If you install WooCommerce later, rename a page or change permalinks, update Cache rules yourself. Reactivation preserves your edits. Atlas Cache does not look up WooCommerce pages during normal requests. Exclusions also apply to background refresh. The warm-up process can still read sitemaps to discover public URLs.

= How do I exclude dynamic paths? =

Enter one rule per line under Cache rules. A rule containing an asterisk matches the whole URL path, ignoring case, the query string and the final slash. Each asterisk matches any number of characters, including slashes. Other characters are literal.

* `*/archive/*` excludes /archive/ and /blog/archive/2026/12/ while keeping /archive-news/.
* `/shop/*/preview` excludes /shop/123/preview/ and /shop/category/123/preview/.
* `*.pdf` matches paths ending in .pdf.

Existing rules without an asterisk keep their original meaning. An asterisk by itself excludes every page.

= Does Atlas Cache optimize CSS, JavaScript or images? =

No. Atlas Cache is only an HTML page cache.

== Changelog ==

= 1.1.0 =
* Allow individual taxonomy archives to be excluded from caching and warm-up, including paginated pages. Update Plugin Update Checker and test wildcard exclusions, retry delays and recovery of interrupted cache jobs.

= 1.0.2 =
* Expand regression tests for private responses, cache exclusions, queue retries and configuration recovery.

= 1.0.1 =
* Bypass HTML page caching for requests accepting Markdown.

= 1.0.0 =

* Require WordPress 7.0 or later and PHP 8.2 or later.
* Introduce the shared Atlas settings interface and Czech translations.
* Clear cached HTML when public content becomes private, password protected or deleted. Skip responses with X-Robots-Tag.
* Support * in path exclusions for cache reads, writes and background refresh.
* Add editable sitemap and WooCommerce exclusions on first activation. Review existing rules after upgrading or changing URLs.

= 0.1.21 =

* Purge page immediately deletes page cache and queues a rebuild.
* Rename Clear cache files to Purge site; immediately clear site cache and queue sitemap URLs for rebuilding.
* Keep existing HTML available during revalidation and report page rebuild queue failures.

= 0.1.20 =

* Correct author details in update metadata and declare the translation directory.
* Retain the admin-menu permission fix from 0.1.19.

= 0.1.19 =

* Fix a fatal admin-menu error for users without manage_options when WordPress does not create the Atlas Cache submenu.
* Preserve the existing menu order and access restrictions for administrators.


= 0.1.18 =

* Send only the required Atlas refresh token during revalidation. The token already bypasses stored Atlas HTML, so redundant request headers can no longer trigger unrelated no-store responses; private response headers remain protected from cache storage.

= 0.1.17 =

* Show the private Cache-Control value that blocked an Atlas revalidation in the queue error and debug log.
* Stop retrying revalidation responses blocked by private headers; continue protecting those responses from cache storage.

= 0.1.16 =

* Fix false detection of custom WP_CACHE definitions when wp-config.php only mentions WP_CACHE in comments or strings.
* Accept enabled WP_CACHE definitions with trailing comments without modifying wp-config.php.

= 0.1.15 =

* Add configurable automatic site revalidation through WP-Cron (seven days by default).
* Allow post types to be excluded from cache storage and revalidation.
* Add browser-cache duration settings by file type and Apache gzip fallback controls.
* Expand diagnostics for HTTP compression and runtime cache state.

= 0.1.14 =

* Fully stop Atlas caching when the master switch is disabled: remove the owned drop-in and browser-cache rules, clear Atlas queue jobs and unschedule cache workers.
* Do not write disabled-request BYPASS logs or enqueue automatic and manual queue jobs while cache is disabled.
* Automatically synchronize an outdated Atlas-owned advanced-cache.php drop-in after plugin updates.
* Add retention cleanup for completed and failed queue history.
* Make deactivation clear all Atlas jobs and active cache integrations.
* Make uninstall remove Atlas settings, updater state, crons, queue table, cache files, logs, runtime config, drop-in, WP_CACHE marker and .htaccess rules.

= 0.1.13 =

* Security: bypass cache instead of storing/serving a page when the Host header does not match a known site domain, preventing unbounded cache growth from spoofed Host requests.
* Security: send the internal cache-refresh token in a request header instead of a URL query parameter, so it is not exposed in access logs.
* Security: back up wp-config.php content to the options table (not a public file) before the automatic WP_CACHE edit.
* Security: only follow same-site nested sitemap index entries when collecting URLs for revalidation.
* Cache external cache-header diagnostics for 5 minutes instead of checking on every Diagnostics page load.

= 0.1.12 =

* Add cache warm-up priorities for taxonomy archive URLs.

= 0.1.11 =

* Release the current Atlas Cache build with default-off cache, automatic revalidation when enabling cache, post type warm-up priorities, sitemap fallback, media URL filtering and optional .htaccess browser cache rules.

= 0.1.10 =

* Keep Enable cache off by default and queue sitemap revalidation when it is turned on.
* Add post type warm-up priorities so important pages can be cached before lower-priority content.
* Exclude media URLs from sitemap revalidation and fall back to published pages and posts when no sitemap is available.
* Add .htaccess browser cache rules tools with uninstall cleanup.
* Improve WP_CACHE enable diagnostics.

= 0.1.9 =

* Use sitemap URLs for site-wide revalidation instead of enumerating all public post types.
* Skip query-string URLs in automatic revalidation queues.
* Add a WP_CACHE enable tool for wp-config.php with uninstall restore support.
* Add extra drop-in diagnostics for MISS/BYPASS investigation.

= 0.1.8 =

* Add ordered database migrations that run all missing schema changes across skipped versions.
* Improve the Queue page empty state and layout.
* Clean up Atlas Cache options, cron hooks, cache files and owned drop-in on uninstall.
* Ignore generated ZIP archives in Git.

= 0.1.6 =

* Run queue table migrations automatically after plugin updates.
* Show queue database errors instead of an empty table when the queue cannot be read.
* Make store log entries show the public URL first and the internal cache key second.

= 0.1.5 =

* Rename the immediate file deletion tool to Clear cache files.
* Move the Enable cache master switch into a more visible settings control.
* Remove the site-wide queued purge tool from Tools.

= 0.1.4 =

* Show detailed queue action results for new, requeued and already pending URLs.

= 0.1.3 =

* Fix queue revalidation when detailed debug headers are disabled.

= 0.1.2 =

* Switch self-hosted updates to Plugin Update Checker.
* Keep bundled Plugin Update Checker language files out of the plugin package.

= 0.1.1 =

* Add self-hosted update support.
* Add settings link in the WordPress plugins overview.
* Support GitHub tag ZIP package roots during plugin update.
* Add `info.json` update manifest.

= 0.1.0 =

* Initial release.
