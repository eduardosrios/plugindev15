=== TorqueHarbor ===
Tags: vehicle maintenance, work orders, reservations, rentals
Requires at least: 7.1
Tested up to: 7.1
Requires PHP: 8.3
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Vehicle maintenance, service reservations, work orders and individual-vehicle rentals.

== Description ==

This is a development preview. The complete operational release is still being built.

Current workflows include separate customer and vehicle records, explicit account ownership, vehicle categories, attributed odometer and engine-hour readings, encrypted evidence files, diagnostic leads and deliberate customer merge previews.

Payment settings use installation-owned Stripe, PayPal, Authorize.net and Square accounts. Payment adapters are being integrated with the remaining financial workflows. A configured account or a payment return page does not establish a completed payment.

== Installation ==

1. Install the torqueharbor folder in the WordPress plugins directory.
2. Activate TorqueHarbor from Plugins.
3. Open TorqueHarbor in the administration menu.

Use this development preview only in an isolated test installation.

== Frequently Asked Questions ==

= Which PHP version does this build require? =

PHP 8.3 or later. Current development validation uses PHP 8.3.

= Does matching a customer's email link an account automatically? =

No. Account selection and customer merges are explicit authorized actions.

= Does deactivation delete customer records? =

No. Deactivation preserves stored records.

== Changelog ==

= 1.0.0 =

Development preview. Customer and vehicle workflows are available for isolated testing; complete operational workflows and release validation remain in progress.
