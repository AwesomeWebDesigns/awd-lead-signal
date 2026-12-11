# AWD Lead Signal

A small WordPress plugin that tells Google Tag Manager about real Gravity Forms leads only. Spam and junk submissions never fire a conversion, so Google Ads and GA4 stop counting bots as leads.

Built by [AWD Digital](https://awddigital.ca/).

## What it does

- **Pushes a `lead_valid` dataLayer event** after a Gravity Forms entry is saved and is not spam, with `form_id`, `form_title`, `entry_id` and SHA-256 hashed email and phone for Google Ads Enhanced Conversions.
- **Works with every confirmation type.** Text confirmations print the event inline. Page and redirect confirmations get a one-time `?awd_lead=` token, so the event fires once on the thank-you page and never on a refresh, a bookmark or a bot that loads the URL directly.
- **Captures click IDs** (GCLID, GBRAID, WBRAID) from the landing page and saves them on the entry, for offline conversion imports.
- **Marks closed sales for AWD Ads.** A "Closed sale (AWD Ads)" box on each Gravity Forms entry lets the client mark a lead as a sale, with its value, currency and date. Only those sales are exposed to AWD Ads, which uploads them to Google Ads as offline conversions. No Google Ads credentials are stored on the site.
- **Flags common junk as spam**: links in name fields, invalid North American phone numbers, and email domains you block per site. Can be turned off per site.

## Admin page

AWD Digital > Lead Signal (administrators only) shows which forms fire `lead_valid`, the junk filter settings, how many entries the junk filter caught per form in the last 30 days, the closed sales for AWD Ads (count, endpoint and whether the key is set), and the GTM setup.

## Closed sales for AWD Ads

1. Open a lead in Forms > Entries, tick "This lead became a sale", enter the value and the sale date, and click Save sale. A note is added to the entry. Untick it to remove the sale.
2. The sale time sent to Google Ads is 23:59 on the sale date (site time zone), or the current time for today. It is never earlier than one minute after the lead came in and never in the future, because Google Ads rejects those.
3. AWD Ads reads the sales from `GET /wp-json/awd-lead-signal/v1/sales` with the header `X-AWD-Key: <AWD_LEAD_SIGNAL_ADS_KEY>`. The endpoint is off until that key is set in wp-config.php (an administrator signed in with an application password can also read it).
   - Parameters: `since` (UTC `Y-m-d H:i:s`; only sales saved or changed after it), `form_id`, `page`, `per_page` (up to 500). Sales are sorted by `updated`, so the last `updated` is the next `since`.
   - Each sale: `entry_id`, `order_id` (`awd-lead-<entry_id>`, for de-duplication), `form_id`, `form_title`, `lead_time`, `conversion_time` (Google Ads format with the site's offset), `value` (null when blank), `currency`, `updated`, and when present `gclid`, `gbraid`, `wbraid`, `sha256_email_address`, `sha256_phone_number`. Plain email and phone never leave the site.
4. Clients who track deals in a CRM such as Pipedrive can skip the box: AWD Ads can take won deals from the CRM, as long as the deal carries the lead's GCLID (or its email for a hashed match). Other code can also mark a sale with `AWD_Lead_Signal_Sales::mark( $entry_id, $value, $currency, 'Y-m-d' )`; the actions `awd_lead_signal_sale_saved` and `awd_lead_signal_sale_cleared` fire after each change.

## Working next to other tracking (CallRail, Pipedrive, EngageBay...)

Lead Signal sends one `lead_valid` event per real lead (the redirect token is single-use, so refreshes never repeat it) and never sends `form_submit` itself. A lead is counted twice only when another tool reports the same form or call too:

- **GA4:** if GTM turns `lead_valid` into a GA4 `form_submit`, turn off "Form interactions" in GA4 Enhanced measurement.
- **CallRail:** count each form either with `lead_valid` or with CallRail form tracking, not both. For calls, pick one primary conversion in Google Ads (CallRail or the Google forwarding number) and set the other to secondary.
- **EngageBay, HubSpot and similar:** if their forms or scripts report conversions, count Gravity Forms leads only through `lead_valid`.
- **Pipedrive, EngageBay or another CRM for sales:** use one source of sales per site. `define( 'AWD_LEAD_SIGNAL_SALES_SOURCE', 'crm' );` hides the Closed sale box and makes the endpoint return no sales, so AWD Ads takes them from the CRM only.
- Sales sent to Google Ads carry `order_id` `awd-lead-<entry_id>`, so a sale uploaded twice by mistake is ignored by Google Ads.

On a site where another plugin already creates the form events, limit `lead_valid` to the forms it does not cover with `AWD_LEAD_SIGNAL_FORMS`, or turn it off on the whole site with `define( 'AWD_LEAD_SIGNAL_FORMS', array() );`. Click IDs, the junk filter and closed sales keep working.

The Lead Signal page lists other active plugins that can report leads (CallRail, Pipedrive, EngageBay, HubSpot, Site Kit, the Gravity Forms Google Analytics add-on). Tracking added through GTM or pasted scripts is not detected there.

## Requirements

- WordPress 6.0+
- PHP 7.4+
- Gravity Forms

## GTM setup

1. Trigger: Custom Event, event name `lead_valid`.
2. Data Layer Variables: `lead.form_id`, `lead.form_title`, `lead.entry_id`, `lead.sha256_email_address`, `lead.sha256_phone_number`.
3. Google Ads conversion tag: Transaction ID = `{{DLV - lead.entry_id}}`, user-provided data = the two SHA-256 variables.
4. To count only some forms, add a condition on `lead.form_id` to the trigger (for example a RegEx like `^(83|84)$`).

## Per-site options (wp-config.php, all optional)

```php
define( 'AWD_LEAD_SIGNAL_FORMS', array( 1, 2 ) );                     // only these form IDs (default: all forms)
define( 'AWD_LEAD_SIGNAL_BLOCKED_DOMAINS', array( 'example.com' ) );  // extra email domains to mark as spam
define( 'AWD_LEAD_SIGNAL_JUNK_FILTER', false );                       // turn off the junk filter
define( 'AWD_LEAD_SIGNAL_DISABLE_UPDATES', true );                    // turn off update checks
define( 'AWD_LEAD_SIGNAL_ADS_KEY', '<32+ random characters>' );       // lets AWD Ads read closed sales
define( 'AWD_LEAD_SIGNAL_SALES_SOURCE', 'crm' );                      // sales come from the CRM (e.g. Pipedrive), not from entries
```

## Updates

The plugin updates from this public repository through GitHub Releases, so no token or licence key is needed. New versions show on the WordPress Plugins screen like any other update.

To release a new version: bump `Version:` in the plugin header and `AWD_LEAD_SIGNAL_VERSION` in `awd-lead-signal.php` (and `Stable tag` in `readme.txt`), add a changelog entry, and push to `main`. The release workflow lints the PHP, builds `awd-lead-signal.zip` and publishes release `vX.Y.Z`.

Sites running 1.0.0 have no updater yet: install the latest release zip once by hand (Plugins > Add New > Upload Plugin > Replace current with uploaded). After that, updates arrive automatically.

## Licence

GPL-2.0-or-later. Bundles [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) by Janis Elsts (MIT).
