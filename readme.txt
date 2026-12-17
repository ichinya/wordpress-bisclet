=== Bisclet ===
Contributors: ichi-nya
Tags: cookie consent, analytics, privacy, consent log
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.1.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Offer cookie choices, store decisions on your site, and manage an optional Yandex Metrica counter.

== Description ==

Bisclet (Печеньки) gives visitors a choice between necessary cookies, analytics and marketing. Optional categories appear when a service is configured. Visitors can decline, select individual categories, and reopen settings in the footer to withdraw consent. The plugin uses the WordPress locale and includes a Russian translation. Site owners can edit the banner heading and introductory text.

The plugin stores decisions in your WordPress database. Each entry includes a random consent ID, the selected categories, and a reference to the terms displayed at the time. Administrators can review the journal, search by consent ID, export CSV and configure retention. The defaults are 180 days for the browser choice and 365 days for journal entries. Full IP addresses, user agents and visited URLs are not stored in the consent journal. Rate limiting uses a separate temporary salted hash derived from the IP address.

On its own, Bisclet displays only cookie settings. When a compatible version of Read With Care is active, visitors can choose cookie categories and confirm a site or article warning on the same form. On the first visit, available cookie categories are preselected. Visitors can clear any optional category before saving. Optional services wait for a confirmed choice. Reopening settings shows the saved choices. The shared form works without JavaScript and sets reader cookies only after submission. Changing analytics preferences does not remove a reading confirmation.

The included integration controls one optional Yandex Metrica counter. Developers can register additional services with the `bisclet_services` filter and `Bisclet.registerAdapter()`. Remove existing copies of a counter from your theme, tag manager or other plugins. Bisclet only controls services registered with it.

= Can I show a short notice for Metrica? =

The Services tab offers a separate setting to start Metrica on page load. It is off by default. It applies only when Metrica is the sole service and a shared entry form is not required. The “Got it” button dismisses the notice for the configured choice lifetime. Dismissal is stored locally and does not record consent or grant permission through the WP Consent API. Visitors can turn off analytics in Cookie settings. Previous refusals remain in effect.

== External services ==

**Yandex Metrica (optional analytics)**

An administrator needs a Yandex Metrica account and counter ID to enable this integration. By default, the browser loads the counter script from `mc.yandex.ru` after the visitor allows analytics and the site acknowledges the decision. In short notice mode the script loads on page entry unless the visitor has disabled analytics. The counter sends visit data to Yandex for traffic measurement. This can include the counter ID, page URL, referrer, IP address, browser and device information, and cookie identifiers. If the administrator enables click maps or link tracking, interaction data is also sent. The built-in adapter disables Webvisor. Check the counter settings in your Yandex account before enabling it. With no counter configured, Bisclet makes no Metrica requests.

* [Yandex Metrica terms](https://yandex.ru/legal/metrica_termsofuse/ru/)
* [Yandex privacy policy](https://yandex.ru/legal/confidential/ru/)
* [Data collected by the counter](https://yandex.ru/support/metrica/ru/code/data-collected)

== Installation ==

1. Install and activate Bisclet. Open **Settings > Печеньки**.
2. In **Баннер и документы**, enter separate URLs for the published privacy policy and consent terms. Paste the corresponding document texts so the journal can retain the version presented to visitors.
3. To use Yandex Metrica or other analytics counters, open **Сервисы**, enter your Metrica counter ID and/or enable **Другие счётчики статистики**, and remove duplicate counter scripts. Statistics can be allowed from the banner right away; both documents are required to show policy links in the banner or enable marketing.
4. In a fresh browser profile, verify refusal, acceptance and withdrawal on a page that calls the standard WordPress footer hook. Check the network requests with your site's cache enabled.

== Frequently Asked Questions ==

= How do visitors change their choice? =

Use the theme-styled “Cookie settings” button in the footer. To choose its position, use the shortcode `[bisclet_settings]`. With Read With Care, one settings button also provides access to resetting a confirmed site entry. Withdrawal stops the managed adapter and removes its known accessible cookies and storage keys. Information already sent to an external service stays subject to that service's policies.

= Where are decisions stored? =

The browser uses local storage for the selection and pending refusal retries. If the browser prevents an old permission from being removed, Bisclet attempts to set a first-party withdrawal cookie. The journal and terms snapshots are stored in two local WordPress tables. If the journal is unavailable, refusal takes effect immediately and new permissions wait for confirmation.

= What happens when I deactivate or remove Bisclet? =

Deactivation cancels the scheduled cleanup. The plugin retains its journal and settings, including after removal. While the plugin is active, scheduled cleanup removes expired entries in batches.

== Screenshots ==

1. The Russian consent banner offers necessary cookies, settings and acceptance.
2. The settings panel shows the configured analytics service and the option to withdraw permission.

== Changelog ==

= 0.1.5 =
* Add an optional short notice for sites that start Metrica on page load. Retain prior refusals and keep dismissal separate from consent.
* Support a shared entry form with Read With Care, an analytics category for other counters, and simpler cookie settings.
* Fill missing Russian translations when an older language pack is installed.

= 0.1.4 =
* Translate the banner, browser messages, admin screens, and REST responses using the WordPress locale. Russian translations are included in the plugin.

= 0.1.3 =
* Protect administrator previews with a signed link and prevent page caches from storing them.
* Validate journal filters for both the screen and CSV export. Cache journal pages and refresh them when decisions are added or removed.

= 0.1.2 =
* Prepare the directory listing, document the optional analytics provider and add suggested privacy policy text.
* Update journal queries and CSV output for directory review.

= 0.1.1 =
* Fix withdrawal at the browser storage quota, pending choices, consent categories and preview retries. Record the time of choice separately from receipt.

= 0.1.0 =
* Initial version with a consent banner, service adapters, Metrica integration and a local journal.
