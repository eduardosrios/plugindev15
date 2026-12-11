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

TorqueHarbor connects customer and vehicle records, configured service availability, reservations, workshop operations and financial history in WordPress.

Offer appointments, participant-capacity sessions, diagnostic requests and individual-vehicle rentals. Link work orders, estimates, checklists, recorded completion and maintenance reminders to their actual customer and vehicle. Review approval, occupancy and financial status separately.

Manage services, categories, locations, resources, schedules and exceptions. Use current quotes, booking policies, grouped visits, recurrence, packages, waitlists, coupons and vouchers. Customer and staff access respects explicit ownership and permissions. Protected evidence files, privacy tools, archive-preserved history and scoped JSON portability support ongoing administration.

Public booking, catalog and portal displays work through shortcodes and native supported editor interfaces. Settings include useful categories, Advanced controls, scoped Tools, Export/Import, Instructions and Support. Functional demonstrations create eight linked training examples with zero prices/security, messages off and deliberate advancement; repeated loads retain their progress.

Optional connections include Stripe, PayPal, Authorize.net, Square and WooCommerce, plus email, messaging, maps, marketing, social access and anti-spam services. A configured account, enabled switch, payment return page or locally accepted message does not prove live connectivity, settled payment or inbox delivery. Use your own valid service setup and verify live outcomes separately. See the supplied customer guide for each connection's requirements.

Version 1.0.0 requires WordPress 7.1 or newer and supports PHP 8.3. Validation used WordPress 7.1.4 and PHP 8.3.35. Optional host checks used WooCommerce 11.2.1, Elementor 4.3.6 and WPBakery Page Builder 8.5. These are tested versions, not a claim of validation for all later releases. The supported installation is standard single-site WordPress with a left-to-right interface.

English source strings are translatable and a POT catalog is included. A WordPress language pack does not automatically provide a TorqueHarbor translation; English is the fallback when a plugin translation is unavailable.

== Installation ==

1. Back up the WordPress database and files, and try the installation on staging.
2. In Plugins > Add New Plugin > Upload Plugin, select the installable TorqueHarbor ZIP and choose Install Now. For a manual transfer, place the torqueharbor folder directly in wp-content/plugins.
3. Activate TorqueHarbor from Plugins. Activation creates its required tables and capabilities; it does not load demonstration records.
4. Open TorqueHarbor > Instructions for the quick reference and the supplied documentation for the full guide.
5. Configure the relevant Settings sections, then the Catalog services, locations, resources and schedules. Review Booking policy on Calendar and the rental policy on Rentals before accepting customer work.
6. Review the customer and vehicle links, then preview the intended booking, catalog or portal display as the correct user. Enable external connections only after their own setup is ready.

For an update, retain a recoverable code-and-database backup, test on staging and use the normal WordPress update or upload-and-replace flow. Preserve protected uploaded files and the configuration/key material needed to read encrypted evidence. A settings export is not a full business-data backup.

== Frequently Asked Questions ==

= Which PHP version is supported? =

PHP 8.3. Release validation used PHP 8.3.35. This release does not claim support or validation for another PHP branch.

= Does matching a customer's email link an account automatically? =

No. Account selection and customer merges are explicit authorized actions.

= Does a completed booking or work order mean that payment was received? =

No. Scheduling, work and financial outcomes have separate statuses. Review the actual financial account and verified provider outcome.

= Are live external services already verified for my installation? =

No. Local workflow validation does not verify your provider account, credentials, callbacks, connectivity, settlement or recipient delivery. Review the connection settings, setup status and the guide, then verify the required live outcome with your own service setup.

= Does deactivation delete customer records? =

No. Deactivation preserves stored records and stops the plugin's scheduled jobs. It does not cancel reservations, refund money, release provider-held funds or erase customer data. There is no automatic uninstall data-erasure routine in this release.

= How can I learn without sending messages or collecting money? =

On staging, open Tools > Functional demonstrations. Read and confirm the scope before loading the eight training examples. Prices and refundable security are zero, messages are off, and advancement records explicitly simulated training observations. Repeated loads do not reset progress.

= Where can I get support? =

Author: Eduardo Silveira Rios. Open TorqueHarbor > Support or https://codecanyon.net/user/webdesigntrade. Include the affected workflow, exact visible error and relevant versions. Never send passwords, API secrets, cookies or unredacted customer data.

== Changelog ==

= 1.0.0 =

Initial release with configured service reservations, work orders and estimates, customer/vehicle history, individual-vehicle rentals, financial accounts and documents, public booking/catalog/portal displays, optional provider connections, scoped portability, privacy tools and functional demonstrations. See changelog.txt for grouped release details and the supplied guide for setup and live-service verification boundaries.
