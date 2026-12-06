# Views for Metrika

A WordPress plugin that brings [Yandex Metrika](https://metrika.yandex.ru/) pageviews into wp-admin:

- a sortable **Views** column for posts, pages and other public post types, with a link to the entry's Metrika report;
- **Metrika views** (its own admin menu, settings as a submenu): the most viewed pages and search-engine phrases for the last 7 days (the default), the last 30 days and all time.

User documentation, including the Yandex services the plugin talks to, is in [`readme.txt`](readme.txt) (WordPress.org format). Requires WordPress 6.5+ and PHP 8.1+. English, with a Russian translation.

## Install

Download `views-for-metrika.zip` from a [release](https://github.com/sysblok/views-for-metrika/releases) and upload it in Plugins → Add New, or copy the runtime files (`views-for-metrika.php`, `uninstall.php`, `includes/`, `languages/`, `readme.txt`, `LICENSE`) into `wp-content/plugins/views-for-metrika/`. Then follow Installation in `readme.txt`.

## How it works

- **Connection** (`includes/class-auth.php`): the site owner's own Yandex OAuth app, code flow with PKCE (S256). Yandex shows the code on `https://oauth.yandex.ru/verification_code`, and the admin pastes it. No client secret is used: Yandex issues the token without it, but refreshing needs it. A refresh also returns the same access token with the same expiry, so the plugin doesn't refresh at all. A new authorization before expiry also returns the same token with the same expiry, to the second. The plugin shows the expiry date, and asks admins to reconnect once the token has expired or Metrika rejects it (401/403). These are measurements on a real app from 06.12.2026. Not yet verified: that a reconnect after expiry issues a new token.
- **Token at rest** (`class-crypto.php`): libsodium `secretbox`. The key is HMAC-SHA256 of the site address, keyed with the `AUTH` and `SECURE_AUTH` salts.
  - The site address is the `home` option as stored in the database, without the scheme, read past a `WP_HOME` constant. Some wp-configs derive `WP_HOME` from the request's `Host`, so `home_url()` would change with the host a request (or a WP-Cron loopback) came in on.
  - A database copy at another address, or with other salts, can't decrypt the token, and `Auth::token()` returns null there. Nothing calls Yandex unless it gets a token from `Auth::token()`.
  - Without salts in wp-config, WordPress keeps generated salts in `wp_options`, and a dump then carries the key material.
- **Sync** (`class-sync.php`): hourly WP-Cron event `views_for_metrika_sync`. One paged `stat/v1/data` request (`ym:pv:pageviews` by `ym:pv:URLPath`, `accuracy=full`, `limit=100000`, the `ym:pv:URLDomain` filter) covers the start date to today. The result is summed per entry into post meta `_views_for_metrika`.
  - Only changed values are written, with plain `$wpdb` and a per-entry meta cache reset; `update_post_meta()` costs +30 MB over ~1 700 entries.
  - Permalinks are built in batches of 50.
  - One run at a time: an `INSERT IGNORE` option row, as `WP_Upgrader::create_lock()`. `GET_LOCK` fails behind a persistent DB cache. A stale lock expires after 15 minutes.
  - A run within 10 minutes of the last attempt does nothing.
  - An empty answer, or one under half of the last total, is an error, and the numbers stay.
- **Mapping** (`class-mapper.php`): a path maps by the current permalink. Failing that, it maps by a unique slug of a published non-hierarchical entry. Failing that, the `views_for_metrika_path_to_post_id` filter decides:

  ```php
  // A site that records old addresses in post meta
  add_filter('views_for_metrika_path_to_post_id', function ($post_id, $path) {
      global $wpdb;
      return $post_id ?: (int) $wpdb->get_var($wpdb->prepare(
          "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_old_path' AND meta_value = %s LIMIT 1", $path));
  }, 10, 2);
  ```
  `$path` is decoded, in lower case, with slashes on both ends. Only published entries of the chosen post types count.
- **Column** (`class-column.php`): sorted with its own `LEFT JOIN` on the one meta key. Entries without a value (drafts, entries published since the last sync) go last in both directions.
- **Dashboard** (`class-dashboard.php`): live reports, each cached in a transient for an hour (5 minutes after an error), stored gzip-compressed. All-time paths are ~1 MB as JSON, and memcached refuses items over 1 MB.
  - All-time search phrases with a host filter are "too complicated" for `accuracy=full`; they're asked again at `accuracy=high`.
- **Uninstall** (`uninstall.php`): removes options, the token, transients, the cron event and the meta. Under a persistent object cache, report transients expire within an hour instead.

## Develop

```sh
make test   # tests/run.php in php:8.3-cli: no WordPress, stubs plus Metrika fixtures
make lint   # php -l on every file
make i18n   # regenerate languages/views-for-metrika.pot (wp-cli image)
make mo     # compile the .po files to .mo and .l10n.php after translating
make zip    # views-for-metrika.zip with the runtime files
```

CI (`.github/workflows/test.yml`) runs `php -l` and the tests on PHP 8.1 and 8.3 for pull requests and `main`.

## Release

1. Bump `Version` in `views-for-metrika.php` and `Stable tag` in `readme.txt`, and add a changelog entry.
2. After the merge, tag `main`: `git tag v0.1.0 && git push origin v0.1.0`.
3. `.github/workflows/release.yml` checks that the tag, the header and the readme agree, then creates the GitHub Release with `views-for-metrika.zip`.

## License

GPL-2.0-or-later.
