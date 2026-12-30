=== Hesabfa ===
Contributors: sepehrnajafi78
Tags: accounting, woocommerce, hesabfa
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Independent integration connecting WooCommerce to Hesabfa online accounting.

== Description ==

This plugin helps connect your (online) store to Hesabfa online accounting software. By using this plugin, saving products, contacts, and orders in your store will also save them automatically in your Hesabfa account. Besides that, just after a client pays a bill, the receipt document will be stored in Hesabfa as well. Of course, you have to register your account in Hesabfa first. To do so, visit Hesabfa at the link here www.hesabfa.com and sign up for free. After you signed up and entered your account, choose your business, then in the settings menu/API, you can find the API keys for the business and import them to the plugin settings. Now your module is ready to use.

For more information and a full guide to how to use Hesabfa and WooCommerce Plugin, visit Hesabfa’s website and go to the “Accounting School” menu.

== Installation ==

1. Install and activate WooCommerce, then upload this plugin ZIP from Plugins > Add New > Upload Plugin.
2. Activate the plugin from the Plugins screen.
3. Open Hesabfa in the WordPress admin and enter the API key and login token from your Hesabfa business settings.

The PHP mbstring extension must be enabled.

== External services ==

This plugin connects to the Hesabfa accounting API (https://api.hesabfa.com, or https://api.hesabfa.ir if chosen in the settings) to create and update products, customers, invoices and payments in your Hesabfa business. It sends product data (name, SKU, price, stock), customer and order data (name, phone, email, address, the optional national/economic code fields, order lines and totals) together with your API key and login token. Data is only sent when the plugin is connected with your API key. [Hesabfa terms and privacy provisions](https://www.hesabfa.com/view/TermsAndConditions).

Hesabfa calls back this site's REST endpoint /wp-json/hesabfa/v1/webhook when products change in Hesabfa. Requests are checked against a secret token and password.

== Checkout fields ==

The optional national code / economic code / registration number / website / phone fields are supported on both the block checkout (WooCommerce default) and the classic [woocommerce_checkout] shortcode checkout.

== Changelog ==

= 3.1.4 =
* Restore the controls and show a warning if a product, customer, order or unlink request fails or returns an invalid response.
* Report failed and partial customer exports. Resume a pending customer job without submitting it again.
* Stop before the next batch on order or customer errors and avoid repeating imports when the result is unknown.

= 3.1.3 =
* Prepare opening stock in small steps and send it once. Show progress and errors, and resume the pending job after reloading.

= 3.1.2 =
* Use the original Hesabfa sales invoice number as the reference when saving or matching a sales return.
* Exclude previously linked orders from sync with both traditional WordPress storage and WooCommerce HPOS.
* Clear cached product, customer and order codes after removing or migrating links.
* Count store products in one cached query and reuse the list of IDs when exporting customers or syncing orders.
* Bind batch query values explicitly and limit user searches to known WordPress columns.
* Use WooCommerce time limits and fallback logging, and register bundled translations for on-demand loading.

= 1.0.7 =
* Start product export even while the rest of the admin page is loading. Show a waiting indicator until the first progress update arrives.

= 1.0.6 =
* Resume product exports only when the saved job is still pending for the current user.
* Keep batch progress when WordPress processes a result before the next browser check.
* Show current export errors on the page and ignore outdated failure links.

= 1.0.5 =
* Restore the Hesabfa display name.
* Keep saved payment accounts available when bank or cash account data is missing or malformed.
* Calculate migration counts per batch on the server and display the combined totals in the browser.
* Use WordPress menu icon styling and reject invalid cleanup modes, ID ranges and product links.

= 1.0.4 =
* Check the registered webhook address during the local test and report failed, rejected and processed deliveries separately.
* Show stock update counts and the most recent periodic sync attempt in the log tab.
* Read the last change ID from additional response formats and resume long history scans from the last completed page.
* Use the default selling price without reporting an error when the price list is empty.

= 1.0.3 =
* Keep saved payment accounts selected when Hesabfa cannot return the bank or cash account list.
* Wait for an API key before contacting Hesabfa.
* Validate admin form data and migration counters. Duplicate cleanup now sends a numeric position between batches.
* Preserve the previous plugin's link table when uninstalling.

= 1.0.2 =
* Fix bulk product unlinking and frontend detection of optional WooCommerce integrations.
* Limit log cleanup to the plugin's uploads directory and remove only the plugin's own transients on uninstall.
* Validate webhook and admin request data and scope assets to Hesabfa interfaces.

= 1.0.1 =
* Secure webhook registration and improve WordPress compatibility.
* If upgrading, save the Hesabfa connection settings again to register the new webhook token.

= 1.0.0 =
* Initial stable release.
