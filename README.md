# Views for Metrika

A WordPress plugin that brings [Yandex Metrika](https://metrika.yandex.ru/) pageviews into wp-admin:

- a sortable **Views** column for posts, pages and other public post types, with a link to the entry's Metrika report;
- a dashboard page with the **most viewed pages** and **search-engine phrases** for all time, the last month and the last 7 days.

Status: in development; the first release will be `v0.1.0`.

## How it works

- You connect your own Yandex OAuth app (`metrika:read`) to the plugin. No client secret is needed or stored, and the plugin ships none.
- An hourly WP-Cron job pulls pageviews per URL path from the Metrika Reporting API and stores one number per entry.
- The token is stored encrypted and bound to the site URL. A copy of the database on another URL never calls Metrika.

Data is sent to and received from Yandex services: Yandex OAuth (oauth.yandex.ru) and the Yandex Metrika API (api-metrika.yandex.net). See the [Yandex Metrika Terms of Use](https://yandex.ru/legal/metrica_termsofuse/) and the [Yandex Privacy Policy](https://yandex.ru/legal/confidential/).

## License

GPL-2.0-or-later.
