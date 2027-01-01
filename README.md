<img src="assets/logo.png" alt="WEmanage" width="72" height="72">

# WEmanage Connector for Drupal

Version 1.1.1

## Links

- **[WEmanage app – manage your store from your phone](https://wemanage.app/?utm_source=github&utm_medium=readme&utm_campaign=drupal-connector)**
- **[WeManage – website management & e-commerce growth (Hebrew)](https://wemanage.co.il/?utm_source=github&utm_medium=readme&utm_campaign=drupal-connector)**

WEmanage Connector connects your Drupal site to the **WEmanage mobile app (iOS and Android) and web app**. WEmanage lets you manage orders, products, statistics, leads, SEO and AI tools from your phone or browser, together with your other stores and websites. The features available for each connection depend on the platform and installed extensions.

## Features

The module (`wemanage_connector`) connects your Drupal site with a Connect Code. Its API is authenticated with an API key and HMAC-SHA256 signatures.

- Content: list, create, edit and delete articles, basic pages and custom content types, including taxonomy, with AI writing assistance in the app.
- Site administration: list media, upload images, manage menus, and list, block or unblock users.
- Leads: capture Webform and core Contact form submissions and receive push notifications.
- Visitor statistics, SEO and campaign analysis: privacy-friendly page views, unique visitors, top pages, referrers, UTM sources and devices.
- Site health: status report, available updates, recent watchdog errors and cache clearing.
- Stores: read orders, products and sales statistics when Drupal Commerce is installed.

![Drupal visitor statistics in WEmanage](assets/screenshot.png)

## Requirements

- Drupal 10 or 11
- PHP 8.1 or newer
- Drupal core Node, User and System modules
- Optional: Webform for Webform leads and Drupal Commerce for store data
- A WEmanage account and the WEmanage app (iOS, Android or web)

## Installation

1. Copy the repository contents into `web/modules/custom/wemanage_connector/` (or `modules/custom/wemanage_connector/` in a non-Composer installation):

   ```bash
   git clone https://github.com/israelb12/wemanage-drupal-connector web/modules/custom/wemanage_connector
   ```

   Alternatively, install with Composer:

   ```bash
   composer config repositories.wemanage-drupal vcs https://github.com/israelb12/wemanage-drupal-connector
   composer require drupal/wemanage_connector
   ```

2. Enable **WEmanage Connector** on the **Extend** page, or run `drush en wemanage_connector -y`.
3. Open **Configuration > Web services > WEmanage Connector** and copy the Connect Code. Only users with the **Administer WEmanage Connector** permission can open this page.
4. In WEmanage, open **Add Site > Other Platforms > Drupal** and paste the Connect Code.
5. Optionally adjust the settings for HTTPS enforcement, lead capture and visitor statistics.

## Pricing

The connector is free. The WEmanage app includes a **30-day free trial**, starting when you connect your first Drupal site. After the trial, using the app requires a Premium subscription: **$19.99 per month or $149.99 per year**.

## Privacy

- Lead submissions are sent to the WEmanage service at run.wemanage.app when lead capture is enabled and the site is connected.
- Visitor statistics are stored in the Drupal database as counts.
- Privacy policy: https://wemanage.app/privacy-policy-2/

## Support and changes

- Support: [support@wemanage.app](mailto:support@wemanage.app)
- [Changelog](CHANGELOG.md)

## License

GNU General Public License, version 2 or later (GPL-2.0-or-later). See [LICENSE](LICENSE).

---

[WEmanage app – manage your store from your phone](https://wemanage.app/?utm_source=github&utm_medium=readme&utm_campaign=drupal-connector) | [WeManage – website management & e-commerce growth (Hebrew)](https://wemanage.co.il/?utm_source=github&utm_medium=readme&utm_campaign=drupal-connector)
