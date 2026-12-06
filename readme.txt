=== Views for Metrika ===
Contributors: sysblok
Tags: yandex metrika, metrica, views, analytics, popular posts
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Yandex Metrika pageviews in wp-admin: a sortable views column for every entry and a dashboard of top pages and search phrases.

== Description ==

Views for Metrika brings the pageviews your Yandex Metrika counter already records into WordPress admin. It adds no tracking code and counts nothing itself.

* **A «Views» column** in the lists of posts, pages and any other public post type: pageviews of the entry's address since a start date (by default, since the counter was created). The column is sortable, and a link under the number opens the entry's Metrika report for the last month.
* **Metrika views** (its own admin menu): the most viewed pages (every path Metrika saw, with the entry's title where it maps to one) and the search phrases search engines passed on, for the last 7 days (the default), the last 30 days and all time.

How it counts:

* Once an hour WP-Cron asks Metrika for pageviews per URL path on your site's host, unsampled, and sums them per entry. Only changed numbers are written.
* A path counts for an entry when it is the entry's current address, or, for non-hierarchical types such as posts, when its last segment is the slug of exactly one published entry (the entry moved, e.g. to another category). That rule can also credit an archive path such as `/tag/<slug>/` to an entry with the same slug. Developers can map more paths with the `views_for_metrika_path_to_post_id` filter.
* Paths that are not entries (home, archives, deleted entries) are shown as a share on the settings page.
* If Metrika fails, or returns no pageviews or under half of the last total, the stored numbers stay as they are.

Connection:

* You register your own Yandex OAuth app once and enter its client ID. The plugin needs no client secret and ships none.
* The token is stored encrypted with a key derived from your salts and the site address (the `home` address stored in the database). A copy of the database on another address (a staging site) neither decrypts nor uses it: it keeps the copied numbers and asks to connect there. Define the salts in wp-config.php: without them WordPress keeps its generated salts in the database, and a database dump then carries the key too.
* The settings page shows when the token expires (a year after it was issued, in our tests). When it expires or Metrika rejects it, administrators see a notice to reconnect; the stored numbers stay. In our tests reconnecting earlier didn't help: Yandex returned the same token with the same expiry.

== External services ==

This plugin connects to two Yandex services. Nothing is sent before an administrator connects the plugin.

**Yandex OAuth** (oauth.yandex.ru) issues the access token.

* When: once, when an administrator connects the plugin (and again when reconnecting).
* What is sent: your app's client ID, the one-time code shown by Yandex, and a PKCE verifier. The administrator signs in to Yandex in their own browser; the plugin never sees the Yandex password.

**Yandex Metrika API** (api-metrika.yandex.net) provides the pageviews.

* When: hourly (WP-Cron), on «Refresh now», when the dashboard or settings page needs data not cached in the last hour.
* What is sent: the access token, the counter ID, your site's host, dates and report parameters. No data about your visitors or users is sent; the plugin only reads reports.

Yandex terms and policies:

* Yandex Metrica Terms of Use: https://yandex.ru/legal/metrica_termsofuse/
* Yandex ID Terms of Use: https://yandex.ru/legal/id_termsofuse/
* Yandex Privacy Policy: https://yandex.ru/legal/confidential/

== Installation ==

1. Install and activate the plugin.
2. At https://oauth.yandex.ru/client/new create an app for API access with the permission «Yandex.Metrica: read» (`metrika:read`) and the Redirect URI `https://oauth.yandex.ru/verification_code`.
3. In Metrika views → Settings, enter the app's ClientID and save.
4. Click «Get a code», allow access in the Yandex tab, copy the code, paste it and click «Connect».
5. Choose the counter and save. The first sync runs within the hour, or click «Refresh now».

== Frequently Asked Questions ==

= Who sees what? =

The «Views» column is in every admin list of the chosen post types. The dashboard page is for editors and administrators (`edit_others_posts`; the `views_for_metrika_dashboard_capability` filter changes it). Settings are for administrators.

= Does it work on multisite? =

It is built and tested for a single site. On a network, each site connects on its own, and uninstalling cleans up the main site only.

= Why don't the numbers match the plugin I used before? =

The column counts what Metrika recorded since the start date. Views from before the counter was installed, from visitors who block trackers, and from pages the counter isn't on (AMP pages, for example) are not in Metrika, so they are not counted.

= What happens on a staging copy of my site? =

The connection belongs to the address it was made on. A copy at another address doesn't call Yandex at all, keeps the numbers it was copied with, and shows a notice. Connect it there if you want it to sync.

= What does uninstalling remove? =

Deleting the plugin removes its settings, the token, the cached reports, the scheduled sync and the stored views.

== Changelog ==

= 0.1.1 =
* The plugin has its own admin menu: the dashboard is the main page, settings are a submenu.
* The dashboard opens on the last 7 days.
* The token field has its own form, so a password the browser autofills there is never sent with the code.
* The «Metrika» link under a number opens Metrika's report for that address over the last month (Metrika's UI ignored the old link's period and path filter).

= 0.1.0 =
* First release: the views column, the dashboard, the connection with PKCE, the hourly sync.
