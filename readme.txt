=== Saiteki SEO ===
Contributors: saguya
Tags: seo, video seo, xml sitemap, schema, indexnow
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 2.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight SEO for video sites: dynamic schema, XML sitemaps on a custom path, IndexNow and Google Indexing API.

== Description ==

Saiteki SEO (最適) is a performance-focused SEO engine built for video-heavy WordPress environments.

Instead of storing large amounts of redundant metadata, Saiteki generates SEO output dynamically from existing post data. Structured data, Twitter Player Cards, and XML sitemaps are created on demand to reduce database overhead while staying compatible with modern search engines.

= Core Features =

* High-performance XML sitemap with video and image extensions (duration, publication date, livestreams)
* Sitemap on a custom path: directory, index file name and file prefix are freely configurable (virtual files, nothing is written to disk)
* Automatic 301 redirect from the previous sitemap location after a path change
* Sitemap files are readable in the browser (CSS, no XSLT)
* Posts and any public custom post type
* Dynamic JSON-LD schema (VideoObject, BreadcrumbList, ItemList, WebSite, Organization)
* Meta description, Open Graph (including og:video) and Twitter Player Cards
* Optional fields per post: own meta description, noindex, leave out of the sitemap
* noindex for search results, 404 pages, date, author and tag archives (protects against search spam)
* Instant indexing via IndexNow (new, changed and removed posts) and the Google Indexing API
* Multi-key rotation for the Google Indexing API, with per-key test; optionally only livestreams
* Google keys optionally from a file outside the web root instead of the database
* Log of the latest IndexNow and Google requests
* WP-CLI commands
* Optional SEO Health Audit
* Bridge to Hydro Shortlinks
* Dashboard with SEO status, recommendations and instant-saving switches

= Performance =

* Settings are read from one small autoloaded option: no extra query per request
* Google keys are stored in a separate row that is only read while publishing
* Sitemap requests are answered before the WordPress main query runs
* Sitemap files support conditional requests (ETag / 304)
* Posts, meta data and featured images of a sitemap file are loaded in batches

= Security =

API credentials are stored encrypted (AES-256-GCM), bound to the salts in wp-config.php. Google service account keys can be kept out of the database entirely (see FAQ).

= WP-CLI =

* `wp saiteki sitemap flush|url`
* `wp saiteki indexnow submit [<url>...] [--since=<date>] [--dry-run]`
* `wp saiteki indexnow key [--regenerate]`
* `wp saiteki google test` / `wp saiteki google submit <url>`
* `wp saiteki log list|clear`

== External services ==

Saiteki connects to the following external services. Both are off until you set them up, and both can be switched off under Instant Indexing.

= IndexNow =

Used to tell participating search engines (e.g. Microsoft Bing, Yandex, Naver, Seznam) that a post was published.

* What is sent: the site host name, the IndexNow key of the site, the URL of the key file and the URLs of published, changed or removed posts. No visitor data is sent.
* When: when a post is published; when the title, text or excerpt of a published post changes (at most once a day per post); when a published post is trashed, deleted or unpublished; when you click "Test" on the IndexNow tab; when you run `wp saiteki indexnow submit`. URLs of one request or import run are sent together. Changes and removals can be switched off.
* Endpoint: `https://api.indexnow.org/indexnow`
* Protocol and terms: https://www.indexnow.org/
* Privacy policy of the operator of the endpoint (Microsoft): https://www.microsoft.com/privacy/privacystatement

= Google Indexing API =

Used to tell Google that a post with a video was published. Only active after you have pasted at least one Google Cloud service account key.

* What is sent: a request for an access token, signed with your service account key (`https://oauth2.googleapis.com/token`), then the URL of the published post and the notification type `URL_UPDATED` (`https://indexing.googleapis.com/v3/urlNotifications:publish`). No visitor data is sent.
* When: when a post that contains a video changes to "published" (optionally only livestreams), when you run `wp saiteki google submit`, and when you click "Test" next to a stored key or run `wp saiteki google test` (the test only requests a token and uses no indexing quota).
* Google Terms of Service: https://policies.google.com/terms
* Google APIs Terms of Service: https://developers.google.com/terms
* Google Privacy Policy: https://policies.google.com/privacy

= YouTube links in the page output =

For posts with a YouTube video, the meta tags, the JSON-LD schema and the video sitemap contain links to the YouTube player (`https://www.youtube.com/embed/…`) and to the video thumbnail (`https://i.ytimg.com/…`). Saiteki itself sends no request to YouTube; search engines and social networks that read these tags may load the linked files.

* YouTube Terms of Service: https://www.youtube.com/t/terms
* Google Privacy Policy: https://policies.google.com/privacy

== Installation ==

1. Upload the `saiteki` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins screen.
3. Open "Saiteki SEO" in the WordPress dashboard.
4. Set the sitemap path under XML Sitemap > Path & Files and enable the modules you want to use.

== Frequently Asked Questions ==

= Where is the sitemap? =

New installations: `/sitemap_index.xml`. Installations updated from 1.x keep their previous URL. Both can be changed under XML Sitemap > Path & Files.

= Do I have to create the sitemap directory? =

No. The path is virtual and answered by WordPress. The web server only has to pass requests for files that do not exist on to WordPress (the normal permalink setup).

= What happens to the old sitemap URL when I change the path? =

It is redirected permanently (301) to the new location. This can be switched off.

= Does Saiteki work alongside other SEO plugins? =

Running multiple SEO plugins creates duplicate meta tags. The dashboard warns when another SEO plugin is active.

= Where does the video ID come from? =

From the theme helper `jpop_get_turbo_video()` if it exists, otherwise from the first YouTube link in the post content. Other sources can use the `saiteki_video_data` filter.

= Can the Google keys stay out of the database? =

Yes. Put the service account JSON files into one file outside the web root (several files one after another, or a JSON list) and add to wp-config.php:

`define( 'SAITEKI_GOOGLE_KEYS_FILE', '/path/outside/webroot/saiteki-keys.json' );`

The keys are then read from the file only, and the admin screen no longer accepts pasted keys.

= Which posts are reported to Google? =

New posts with a video. With "Only livestreams" switched on, only posts with a known livestream start time, which is what Google's Indexing API is officially meant for. Posts marked "noindex" or "leave out of the sitemap" are never reported.

= Where can I see whether IndexNow and Google accepted a request? =

Under Instant Indexing > Log, or with `wp saiteki log list`.

= Why are search results set to noindex? =

Spammers link to search URLs such as `/?s=...` with their own text, hoping that search engines index it on your domain. This can be switched off under Frontend SEO > Meta & Social.

= Why are tag archives set to noindex? =

This helps search engines prioritize primary content instead of thin archive pages. It can be switched off under Frontend SEO > Meta & Social.

== Changelog ==

= 2.1.0 =
* New: custom post types in sitemap, meta tags, schema, indexing and the Hydro bridge.
* New: fields per post (meta description, noindex, leave out of the sitemap).
* New: noindex for search results and 404 pages (on by default), date archives (on) and author archives (off).
* New: IndexNow is also told about changed posts (at most once a day per post) and removed posts.
* New: log of the latest 100 IndexNow and Google requests.
* New: Google: option to report only livestreams.
* New: Google keys can be read from a file outside the web root (SAITEKI_GOOGLE_KEYS_FILE).
* New: WP-CLI commands for sitemap, IndexNow, Google and the log.
* New: WebSite and Organization schema on the home page; og:video, og:image size and alt text.
* New: video sitemap with duration, publication date and livestream flag; CSS view of the sitemap in the browser.
* New: {post_year} placeholder for the title suffix.
* Fix: posts without an excerpt got the same generic meta description; the start of the content is used now.
* Fix: the IndexNow key was decrypted on every request; only .txt requests are checked now.
* Fix: a failing OpenSSL setup could write a new IndexNow key on every request.
* Fix: every AJAX handler of the admin screen checks its nonce itself; posted values are sanitized before they are compared.
* Change: pasted keys and key files are limited to 1 MB.
* Change: requires WordPress 7.2.
* Docs: list of external services.

= 2.0.0 =
* New: sitemap path settings (directory, index file name, file prefix) with live preview, reachability test and 301 redirect from the previous location. Existing installs keep their URL.
* New: admin screen rebuilt (dashboard with SEO status and recommendations, section tiles, tabs, instant-saving switches).
* New: Google key list with per-key test and removal, add-or-replace mode; rotation unchanged.
* New: settings for posts per file, sitemap contents, title suffix, tag noindex, IndexNow key renewal and test.
* New: video ID fallback from the post content and the `saiteki_video_data` filter.
* Fix: Google keys were loaded on every page view (autoloaded); they now live in their own row.
* Fix: several queries per post while a sitemap file was built; posts are now loaded in batches.
* Fix: protected pages leaked content into the meta description; protected posts are left out of the sitemap and of instant indexing.
* Fix: wrong canonical on a separate posts page; missing Twitter title/description on non-video pages.
* Fix: stored keys could not be removed; the key counter showed 1 without keys.
* Fix: IndexNow stayed dead after the wp-config.php salts changed; a new key is generated.
* Fix: IndexNow key file on sites installed in a sub-directory.
* Fix: IndexNow got one request per post during bulk imports (HTTP 429); posts are sent in batches now.
* Fix: admin page used the Hydro stylesheet and untranslated labels; German translation is complete.
* Change: secrets are encrypted with AES-256-GCM (older values stay readable and are converted).
* Change: sitemap and key file are answered before the main query; sitemap files send ETag and answer with 304.

= 1.2.1 =
* Fixes for Google key storage, sitemap output, canonicals and the German translation. See CHANGELOG.md.

= 1.2.0 =
* Dedicated settings table with caching and passive migration from wp_options.

= 1.1.0 =
* Added i18n support and the SEO Health Audit module.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 2.1.0 =
Search results and 404 pages are set to noindex. Existing settings are kept.

= 2.0.0 =
The sitemap URL of existing sites stays the same. Google keys are moved automatically; after this update a downgrade to 1.x requires pasting the keys again.
