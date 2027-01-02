# WEmanage Connector

Connects a Drupal 10 or 11 site to the WEmanage mobile and web app, so site owners can manage content, media, menus, users and leads from a phone or browser.

For a full description of the project, visit the project page:
https://www.drupal.org/project/wemanage_connector

To submit bug reports and feature suggestions, or to track changes:
https://www.drupal.org/project/issues/wemanage_connector

## Links

- **[WEmanage app - https://wemanage.app](https://wemanage.app)**
- **[WeManage - Hebrew website - https://wemanage.co.il](https://wemanage.co.il)**

## Requirements

- Drupal 10 or Drupal 11
- PHP 8.1 or newer
- The Node, User and System core modules (enabled by default)
- Optional: Webform (for Webform leads) and Drupal Commerce (for orders, products and sales statistics)
- A WEmanage account and the WEmanage app (iOS, Android or web)

## Features

- Secure JSON API authenticated with an API key and an HMAC-SHA256 signature, with flood-based rate limiting and optional HTTPS enforcement
- Content management: list, create, edit and delete articles, basic pages and custom content types, including taxonomy
- Media library listing and image upload
- Menu management
- User listing and block/unblock
- Lead capture from Webform and core Contact forms, sent to WEmanage as signed webhooks with push notifications
- Lightweight, privacy-friendly visitor statistics: page views, unique visitors, top pages, referrers and UTM sources, devices
- Site health: status report, available core and module updates, recent watchdog errors, and cache clear
- Drupal Commerce (when installed): read orders, products and sales statistics

## Installation

Install as you would normally install a contributed Drupal module. For further information, see [Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-modules).

With Composer:

```bash
composer require drupal/wemanage_connector
drush en wemanage_connector -y
```

## Configuration

1. Go to Configuration » Web services » WEmanage Connector (`/admin/config/services/wemanage-connector`).
2. Copy the Connect Code.
3. In the WEmanage app, go to Add Site » Other Platforms » Drupal and paste the Connect Code.
4. Optional settings: require HTTPS, enable or disable lead capture and visitor statistics.

Only users with the "Administer WEmanage Connector" permission can open the settings page.

## Privacy

The module sends data to the WEmanage service (https://run.wemanage.app) only for sites that are connected to a WEmanage account: lead submissions (when lead capture is enabled) and event notifications. Visitor statistics are stored on your own Drupal site as counts; visitors are counted with a daily salted hash, and raw IP addresses are not stored. See the WEmanage privacy policy: https://wemanage.app/privacy-policy-2/

## Pricing

The module is free and open source (GPL-2.0-or-later). The WEmanage app includes a 30-day free trial from the first connected site. After the trial, the app requires a Premium subscription: $19.99 per month or $149.99 per year.

## Maintainers

- WEmanage (buchwald ltd) - https://wemanage.app/
