# AWD Lead Signal

A small WordPress plugin that tells Google Tag Manager about real Gravity Forms leads only. Spam and junk submissions never fire a conversion, so Google Ads and GA4 stop counting bots as leads.

Built by [AWD Digital](https://awddigital.ca/).

## What it does

- **Pushes a `lead_valid` dataLayer event** after a Gravity Forms entry is saved and is not spam, with `form_id`, `form_title`, `entry_id` and SHA-256 hashed email and phone for Google Ads Enhanced Conversions.
- **Works with every confirmation type.** Text confirmations print the event inline. Page and redirect confirmations get a one-time `?awd_lead=` token, so the event fires once on the thank-you page and never on a refresh, a bookmark or a bot that loads the URL directly.
- **Captures click IDs** (GCLID, GBRAID, WBRAID) from the landing page and saves them on the entry, for offline conversion imports.
- **Sends click IDs to CRMs.** A hidden field with dynamic population parameter `gclid` (or `gbraid`, `wbraid`) is filled from the saved click ID on submission, even when the visitor landed on another page first, so a CRM feed can map it. Merge tags `{awd_gclid}`, `{awd_gbraid}` and `{awd_wbraid}` work in notifications and feeds that accept merge tags.
- **Flags common junk as spam**: links in name fields, invalid North American phone numbers, and email domains you block per site. Can be turned off per site.

## Admin page

AWD Digital > Lead Signal (administrators only) shows which forms fire `lead_valid`, the junk filter settings, how many entries the junk filter caught per form in the last 30 days, and the GTM setup.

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
```

## Updates

The plugin updates from this public repository through GitHub Releases, so no token or licence key is needed. New versions show on the WordPress Plugins screen like any other update.

To release a new version: bump `Version:` in the plugin header and `AWD_LEAD_SIGNAL_VERSION` in `awd-lead-signal.php` (and `Stable tag` in `readme.txt`), add a changelog entry, and push to `main`. The release workflow lints the PHP, builds `awd-lead-signal.zip` and publishes release `vX.Y.Z`.

Sites running 1.0.0 have no updater yet: install the latest release zip once by hand (Plugins > Add New > Upload Plugin > Replace current with uploaded). After that, updates arrive automatically.

## Licence

GPL-2.0-or-later. Bundles [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) by Janis Elsts (MIT).
