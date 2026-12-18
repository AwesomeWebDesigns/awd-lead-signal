# AWD Lead Signal

A small WordPress plugin that tells Google Tag Manager about real Gravity Forms leads only. Spam and junk submissions never fire a conversion, so Google Ads and GA4 stop counting bots as leads.

Built by [AWD Digital](https://awddigital.ca/).

## What it does

- **Pushes a `lead_valid` dataLayer event** after a Gravity Forms entry is saved and is not spam, with `form_id`, `form_title`, `entry_id` and SHA-256 hashed email and phone for Google Ads Enhanced Conversions.
- **Works with every confirmation type.** Text confirmations print the event inline. Page and redirect confirmations get a one-time `?awd_lead=` token, so the event fires once on the thank-you page and never on a refresh, a bookmark or a bot that loads the URL directly.
- **Captures click IDs** (GCLID, GBRAID, WBRAID) from the landing page and saves them on the entry, for offline conversion imports.
- **Marks closed sales for AWD Ads.** A "Closed sale (AWD Ads)" box on each Gravity Forms entry lets the client mark a lead as a sale, with its value, currency and date. Only those sales are exposed to AWD Ads, which uploads them to Google Ads as offline conversions. No Google Ads credentials are stored on the site.
- **Flags common junk as spam**: links in name fields, invalid North American phone numbers, and email domains you block per site. Can be turned off per site.
- **Knows where each WooCommerce order came from** (only on sites with WooCommerce): Google Ads, Microsoft Ads, paid social, organic search, organic social, AI assistants, email, referral, direct and more, with an orders and revenue report by channel for any date range. See below.

## Admin page

AWD Digital > Lead Signal (administrators only) has three tabs:

- **Status:** the settings summary, which forms fire `lead_valid`, and how many entries the junk filter caught per form in the last 30 days.
- **Integrations:** a list of the integrations with their status, and one section each: Google Tag Manager (setup), Google Analytics (orders to GA4), Google Ads and AWD Ads (closed sales, AWD Ads key, paid order uploads, Google Ads lead form), HubSpot (source for older orders) and Other tracking on this site. GA4 and HubSpot show only on WooCommerce stores.
- **Sales by channel** (WooCommerce stores): orders and revenue by medium and source.

## Closed sales for AWD Ads

1. Open a lead in Forms > Entries, tick "This lead became a sale", enter the value and the sale date, and click Save sale. A note is added to the entry. Untick it to remove the sale.
2. The sale time sent to Google Ads is 23:59 on the sale date (site time zone), or the current time for today. It is never earlier than one minute after the lead came in and never in the future, because Google Ads rejects those.
3. AWD Ads reads the sales from `GET /wp-json/awd-lead-signal/v1/sales` with the header `X-AWD-Key: <the AWD Ads key>`. The endpoint is off until a key is created under AWD Ads connection on the Lead Signal page, or set as `AWD_LEAD_SIGNAL_ADS_KEY` in wp-config.php (an administrator signed in with an application password can also read it).
   - Parameters: `since` (UTC `Y-m-d H:i:s`; only sales saved or changed after it), `form_id`, `page`, `per_page` (up to 500). Sales are sorted by `updated`, so the last `updated` is the next `since`.
   - Each sale: `entry_id`, `order_id` (`awd-lead-<entry_id>`, for de-duplication), `form_id`, `form_title`, `lead_time`, `conversion_time` (Google Ads format with the site's offset), `value` (null when blank), `currency`, `updated`, and when present `gclid`, `gbraid`, `wbraid`, `sha256_email_address`, `sha256_phone_number`. Plain email and phone never leave the site.
4. Clients who track deals in a CRM such as Pipedrive can skip the box: AWD Ads can take won deals from the CRM, as long as the deal carries the lead's GCLID (or its email for a hashed match). Other code can also mark a sale with `AWD_Lead_Signal_Sales::mark( $entry_id, $value, $currency, 'Y-m-d' )`; the actions `awd_lead_signal_sale_saved` and `awd_lead_signal_sale_cleared` fire after each change.

## WooCommerce order channels

Turns on by itself when WooCommerce is active, with or without Gravity Forms. It adds no dataLayer events or tags, so purchases are never counted twice next to GTM4WP, Pixel Manager, Google for WooCommerce, EngageBay or similar.

1. **On every visit** a small script remembers the last visit that came from somewhere (a click ID, UTM tags or another site) in the `awd_touch` cookie, and the first one in `awd_touch_first`, for 90 days. Typed URLs, bookmarks, internal pages and payment pages (PayPal, Stripe, Klarna...) never replace it, so an order placed days after an ad click still counts for the ad (last non-direct click, like GA4). It respects the WP Consent API when a consent plugin uses it. The Google Ads click ID (GCLID, GBRAID, WBRAID) goes in the same `awd_click_ids` cookie the form leads use.
2. **At checkout** (classic and block checkout) the visit, the channel and the click ID are saved on the order (`_awd_channel`, `_awd_touch`, `_awd_touch_first`, `_awd_gclid`...). Works with HPOS.
3. **Orders without the cookie** (placed before 1.4.0, or with cookies blocked) are classified from WooCommerce's own order attribution data, so the report also covers past months.

Channel rules, in order: GCLID/GBRAID/WBRAID is Google Ads; MSCLKID is Microsoft Ads; TikTok, LinkedIn, X and Snapchat ad click IDs are paid social; then UTM tags (`utm_medium` email, cpc/ppc/paid*/display, social, organic, referral, affiliate, read together with `utm_source`); then a Facebook or Pinterest click ID without tags is organic social (Meta adds `fbclid` to organic links too); then the referring site (search engines, social networks, webmail, ChatGPT/Perplexity/Gemini/Copilot/Claude); otherwise direct. Orders created in wp-admin are "Manual order".

For Meta ads to count as paid social, add URL parameters to the ads, for example `utm_source=facebook&utm_medium=paid_social&utm_campaign={{campaign.name}}`.

Where to see it:

- WooCommerce > Orders: a **Channel** column.
- Each order: an **Order source (AWD Lead Signal)** box with the channel, source, medium, campaign, referrer, landing page, first visit and whether there is a Google Ads click.
- AWD Digital > Lead Signal > **Sales by channel** tab: paid orders and revenue less refunds by Medium and Source for any date range (presets like WooCommerce's reports, or custom dates), compared with the previous period or year, plus month by month for longer ranges.

For AWD Ads (same `X-AWD-Key` header as the sales endpoint):

- `GET /wp-json/awd-lead-signal/v1/orders/report?month=2026-12` returns the monthly report.
- `GET /wp-json/awd-lead-signal/v1/orders?since=...&page=...&per_page=...` returns paid orders changed after `since` (UTC), sorted by change time: `order_id` (`awd-order-<id>`), `transaction_id` (order number), `status`, `channel`, `conversion_time` (when it was paid), `value` (total less refunds), `total`, `refunded`, `currency`, `updated`, the click IDs and hashed billing email and phone. Refunded and cancelled orders that had been paid are listed too, so AWD Ads can retract or adjust them. Such an order also has `adjustment`: `type` (`retraction` for a full refund or a paid order cancelled, `restatement` for a part refund), `refunded`, `remaining_value` (0 for a retraction), `adjusted_at` (UTC time of the latest refund) and `refunds` (each `refund_id`, `amount`, `time`). A refund, or deleting one, marks its order as changed, so it shows up in the next `since` read. AWD Ads sends the adjustment to Google Ads for the same conversion (`order_id`).
- **Off by default.** It lists orders only once "Paid orders to Google Ads" is turned on under AWD Ads connection on the Lead Signal page (or with `define( 'AWD_LEAD_SIGNAL_ORDER_SALES', true );`, which wins over the page), because many stores already send purchases to Google Ads through a tag. Turn it on only after that tag's purchase conversion is set to secondary in Google Ads (or AWD Ads uploads to the same conversion action with the same transaction ID), so a sale is never counted twice.

## Orders in GA4

Lead Signal can send paid orders to GA4 from the server, through the Measurement Protocol. Choose on the Lead Signal page (or with `AWD_LEAD_SIGNAL_GA4_MODE`):

- **Every paid order as a GA4 `purchase`** (`purchases`): first purchases and renewals, with `value` (total less refunds), `currency`, `transaction_id` (the order number, as WooCommerce's own GA4 tags use, so GA4 drops a duplicate), `items` and the Lead Signal medium and source. A first purchase carries the `_ga` client ID and the `_ga_<stream>` session ID saved at checkout, so GA4 credits the visit's source (Google Ads included). Import the GA4 `purchase` into Google Ads as the purchase conversion. Use it only where AWD Ads does not upload orders and no other tag sends a GA4 purchase; the box warns about both. Orders made in wp-admin are not sent.
- **Only subscription renewals** (`renewals`, the default), as below.

### Only subscription renewals

GA4 only sees purchases made on the site. WooCommerce Subscriptions renewals are charged on a schedule, with no visit, so GA4 never counts them. When this is on, each paid renewal is sent to GA4 through the Measurement Protocol as a `subscription_renewal` event:

- Params: `value` (total less refunds), `currency`, `transaction_id` (`renewal-<order number>`), `subscription_id`, `first_order`, `lead_signal_medium`, `lead_signal_source` (from the first order) and `items`. The event time is when the renewal was paid.
- `client_id`: the `_ga` client ID saved on the subscription's first order at checkout (saved from 1.6.0 on). Older first orders have none, so a steady ID is made from the first order and every renewal of that subscription lands on the same GA4 user.
- Sent once per renewal, in the background, only for renewals paid after it was turned on and less than 72 hours ago (GA4's limit). Unpaid, failed and fully refunded renewals are skipped. A failed send is tried again up to 3 times.
- **Off by default.** Turn it on on the Lead Signal page with the GA4 measurement ID and a Measurement Protocol API secret (GA4: Admin > Data streams > web stream > Measurement Protocol API secrets), or with `AWD_LEAD_SIGNAL_GA4_ID` and `AWD_LEAD_SIGNAL_GA4_SECRET` in wp-config.php.
- It is not a `purchase` event, so GA4 purchase revenue does not change. **Do not import `subscription_renewal` into Google Ads**: AWD Ads already uploads renewals there with their real value, so importing it would count them twice.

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
- Gravity Forms for the lead features, WooCommerce 8.5+ for order channels (either one, or both)

## GTM setup

1. Trigger: Custom Event, event name `lead_valid`.
2. Data Layer Variables: `lead.form_id`, `lead.form_title`, `lead.entry_id`, `lead.sha256_email_address`, `lead.sha256_phone_number`.
3. Google Ads conversion tag: Transaction ID = `{{DLV - lead.entry_id}}`, user-provided data = the two SHA-256 variables.
4. To count only some forms, add a condition on `lead.form_id` to the trigger (for example a RegEx like `^(83|84)$`).

## AWD Ads connection (Lead Signal page)

The AWD Ads key and paid order uploads are set on the Lead Signal page, with no file to edit:

- **AWD Ads key:** "Create key" makes a random 40-character key. It is shown once, with a Copy button, to paste into AWD Ads; after that the page shows only its last four characters. "Create new key" replaces it (AWD Ads needs the new one), and "Remove key" turns access off. Only administrators can see or change it.
- **Paid orders to Google Ads:** off by default; same rules as `AWD_LEAD_SIGNAL_ORDER_SALES` above.
- `AWD_LEAD_SIGNAL_ADS_KEY` and `AWD_LEAD_SIGNAL_ORDER_SALES` in wp-config.php still work and win over the page, so sites set up that way need no change.

## Per-site options (wp-config.php, all optional)

```php
define( 'AWD_LEAD_SIGNAL_FORMS', array( 1, 2 ) );                     // only these form IDs (default: all forms)
define( 'AWD_LEAD_SIGNAL_BLOCKED_DOMAINS', array( 'example.com' ) );  // extra email domains to mark as spam
define( 'AWD_LEAD_SIGNAL_JUNK_FILTER', false );                       // turn off the junk filter
define( 'AWD_LEAD_SIGNAL_DISABLE_UPDATES', true );                    // turn off update checks
define( 'AWD_LEAD_SIGNAL_ADS_KEY', '<32+ random characters>' );       // lets AWD Ads read closed sales
define( 'AWD_LEAD_SIGNAL_SALES_SOURCE', 'crm' );                      // sales come from the CRM (e.g. Pipedrive), not from entries
define( 'AWD_LEAD_SIGNAL_ORDER_SALES', true );                        // WooCommerce: let AWD Ads upload paid orders to Google Ads
define( 'AWD_LEAD_SIGNAL_GA4_ID', 'G-XXXXXXXXXX' );                   // WooCommerce Subscriptions: send paid renewals to GA4,
define( 'AWD_LEAD_SIGNAL_GA4_SECRET', '...' );                        // with this Measurement Protocol API secret
```

The filter `awd_lead_signal_excluded_referrers` adds hosts that are never counted as a referral, for example the client's other domains or a payment page that is not in the built-in list.

## Updates

The plugin updates from this public repository through GitHub Releases, so no token or licence key is needed. New versions show on the WordPress Plugins screen like any other update.

To release a new version: bump `Version:` in the plugin header and `AWD_LEAD_SIGNAL_VERSION` in `awd-lead-signal.php` (and `Stable tag` in `readme.txt`), add a changelog entry, and push to `main`. The release workflow lints the PHP, builds `awd-lead-signal.zip` and publishes release `vX.Y.Z`.

Sites running 1.0.0 have no updater yet: install the latest release zip once by hand (Plugins > Add New > Upload Plugin > Replace current with uploaded). After that, updates arrive automatically.

## Licence

GPL-2.0-or-later. Bundles [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) by Janis Elsts (MIT).
