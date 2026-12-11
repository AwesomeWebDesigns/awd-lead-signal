=== AWD Lead Signal ===
Contributors: awddigital
Tags: gravity forms, google tag manager, google ads, conversions, spam
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends a lead_valid event to Google Tag Manager only for Gravity Forms entries that are not spam, so bots stop counting as leads.

== Description ==

AWD Lead Signal makes Google Ads and GA4 count real leads only.

* A lead_valid dataLayer event fires only for Gravity Forms entries that are not spam
* Hashed email and phone for Google Ads Enhanced Conversions
* Works with text, page and redirect confirmations (one-time token, no double counting on refresh)
* Saves GCLID, GBRAID and WBRAID on each entry for offline conversion imports
* Mark a lead as a closed sale, with its value and date, so AWD Ads can report it to Google Ads
* Flags common junk as spam: links in name fields, invalid North American phone numbers and blocked email domains

Looking to add more features? Contact AWD Digital at https://awddigital.ca/

== Installation ==

1. Upload and activate the plugin. Gravity Forms must be active.
2. In Google Tag Manager, create a Custom Event trigger for lead_valid and use it for your conversion tags.

== Changelog ==

= 1.3.0 =
* New "Closed sale (AWD Ads)" box on each Gravity Forms entry: mark a lead as a sale with its value, currency and date, or remove the mark. Each change adds a note to the entry, and Sale value and Sale date can be shown as columns in the entries list.
* New endpoint for AWD Ads, /wp-json/awd-lead-signal/v1/sales, that lists only closed sales with their click IDs and hashed email and phone, for Google Ads offline conversions. Off until AWD_LEAD_SIGNAL_ADS_KEY is set in wp-config.php.
* One source of sales per site: AWD_LEAD_SIGNAL_SALES_SOURCE set to crm hides the box and returns no sales, for clients whose sales come from Pipedrive or another CRM.
* The Lead Signal page shows the closed sales count, the endpoint and whether the key is set, and lists other active plugins that can also report leads (CallRail, Pipedrive, EngageBay, HubSpot, Site Kit, the Gravity Forms Google Analytics add-on), with how to avoid counting a lead twice.

= 1.2.1 =
* Fixed the Forms table on the Lead Signal page.

= 1.2.0 =
* New Lead Signal page under AWD Digital in the admin menu: which forms fire lead_valid, junk filter settings, entries the junk filter caught in the last 30 days, and the GTM setup.

= 1.1.0 =
* Automatic updates from the AWD Digital GitHub repository.

= 1.0.0 =
* First release.
