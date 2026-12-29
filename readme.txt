=== AWD Lead Signal ===
Contributors: awddigital
Tags: gravity forms, woocommerce, google tag manager, google ads, conversions
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Counts only real Gravity Forms leads and shows where WooCommerce sales come from.

== Description ==

AWD Lead Signal makes Google Ads and GA4 count real leads only.

* A lead_valid dataLayer event fires only for Gravity Forms entries that are not spam
* Hashed email and phone for Google Ads Enhanced Conversions
* Works with text, page and redirect confirmations (one-time token, no double counting on refresh)
* Saves GCLID, GBRAID and WBRAID on each entry for offline conversion imports
* Mark a lead as a closed sale, with its value and date, so AWD Ads can report it to Google Ads
* Flags common junk as spam: links in name fields, invalid North American phone numbers and blocked email domains
* On WooCommerce stores: the first and second attribution of every order as Medium: Source (Paid search: Google, Organic search: Google, Email: ActiveCampaign, Referral, Direct...), in WooCommerce's Origin column, with a filter by medium
* Reads Google Ads clicks that Conversion Bridge or another click tracker saved on the order
* Asks HubSpot where the buyer came from for orders placed before Lead Signal ran (optional HubSpot key)
* Direct orders show the page the buyer landed on by its title, or "Came back to checkout" for returning buyers
* Sales by channel tab: orders and revenue by medium and source for any date range, compared with the previous period or year
* Sends paid orders to GA4 as purchases with their real value, tied to the buyer's visit, so Google Ads can import them; or only subscription renewals, for GA4 reports (optional, off by default)

Looking to add more features? Contact AWD Digital at https://awddigital.ca/

== Installation ==

1. Upload and activate the plugin. Gravity Forms runs the lead features; WooCommerce runs the order channels.
2. In Google Tag Manager, create a Custom Event trigger for lead_valid and use it for your conversion tags.

== Changelog ==

= 1.8.1 =
* Fixed: on sites with a persistent object cache, lead_valid never fired after a redirect to a thank-you page. The one-time code now uses only lowercase characters.

= 1.8.0 =
* The Lead Signal page has a new Integrations tab: a list of every integration with its status, and one section each for Google Tag Manager, Google Analytics, Google Ads and AWD Ads, HubSpot and other tracking on the site. The Status tab keeps the settings summary and the forms. Nothing that Lead Signal does or has saved changes.

= 1.7.0 =
* Orders in GA4: a new choice sends every paid order (first purchases and subscription renewals) to GA4 as a purchase event with its real value, currency, order number and items, through the Measurement Protocol, so Google Ads can import the GA4 purchase as its purchase conversion without AWD Ads. First purchases carry the buyer's GA4 client and session, saved at checkout, so GA4 credits the visit's source; renewals join the first order's GA4 user. Orders made by hand in wp-admin are not sent. The other choice, only renewals as subscription_renewal, works as in 1.6.0 and stays the default.
* The GA4 box warns when another active plugin may also send a GA4 purchase, and when AWD Ads also uploads the orders, so no sale is counted twice.
* AWD_LEAD_SIGNAL_GA4_MODE in wp-config.php can set the choice.

= 1.6.0 =
* Subscription renewals in GA4: each paid WooCommerce Subscriptions renewal can be sent to GA4 through the Measurement Protocol as a subscription_renewal event, with its value, currency, order number, items and the medium and source of the first order. Off by default; turn it on with a GA4 measurement ID and API secret on the Lead Signal page (or AWD_LEAD_SIGNAL_GA4_ID and AWD_LEAD_SIGNAL_GA4_SECRET). Each renewal is sent once, only if paid after it was turned on and within GA4's 72-hour limit; unpaid, failed and fully refunded renewals are skipped, and part refunds are taken off the value. It is not a purchase event, so it does not change GA4 purchase revenue and must not be imported into Google Ads, where AWD Ads already counts renewals.
* The buyer's GA4 client ID is saved on each new order at checkout, so later renewals join the same GA4 user.
* AWD Ads connection on the Lead Signal page: create the AWD Ads key with one button (40 letters and numbers, shown once with a Copy button, then only its last four characters) and turn paid order uploads to Google Ads on or off, with no wp-config.php edit. AWD_LEAD_SIGNAL_ADS_KEY and AWD_LEAD_SIGNAL_ORDER_SALES in wp-config.php still work and win over the page.
* Refunds for AWD Ads: when paid order uploads are on, each order in the AWD Ads orders endpoint that was refunded or cancelled carries an adjustment (retraction for a full refund or cancellation, restatement with the value left for a part refund, with each refund's amount and time), so AWD Ads can adjust the same conversion in Google Ads. A refund marks its order as changed, so AWD Ads finds it in its next read. Sites without uploads are unchanged.

= 1.5.3 =
* Google Ads lead form: campaign names (ID = name list on the Lead Signal page), shown in the entry, the note and a {gads_campaign} merge tag for notification subjects.

= 1.5.2 =
* Google Ads lead form: question codes such as WHICH_PROGRAM_ARE_YOU_INTERESTED_IN show as readable labels.

= 1.5.1 =
* Google Ads lead form: multiple-choice answers (for example Kids, Teens, Adults) now fill matching checkbox, radio and select fields, so conditional notifications and ActiveCampaign feeds work.

= 1.5.0 =
* Google Ads lead form webhook: leads from the external Google Ads lead form are saved as entries in a chosen Gravity Form, so its notifications and ActiveCampaign (and other) feeds run as for a website lead. Entries are marked "Google Ads lead form (external)" with the campaign and lead IDs. Test leads go only to a test recipient and never reach the feeds. Settings on the Lead Signal page.

= 1.4.9 =
* The plugin description lists what Lead Signal does now.
* Other tracking on this site: Conversion Bridge gets its own note (Lead Signal reads its Google Ads clicks), and the EngageBay note is gone.

= 1.4.8 =
* Direct orders name the page by its title ("Landed on Adults Lower Beginner A1.1") instead of its path, and the order box shows the title with the path.
* Direct orders whose visit started on the checkout or cart read "Came back to checkout" or "Came back to cart": the buyer returned after a timed-out visit, a bookmark or a payment link.

= 1.4.7 =
* Direct orders show the page the buyer first landed on ("Landed on /my-account/") in the Origin column and the order box, and the Sales by channel tab splits Direct by landing page. The page comes from Lead Signal's first visit, WooCommerce's session entry, or the first page HubSpot saw; HubSpot is asked again only for Direct orders with no other landing page.

= 1.4.6 =
* Organic search orders from HubSpot name the search engine (Google), not the search keyword ("Unknown keywords (SSL)"). Those HubSpot answers are asked again to get the engine.

= 1.4.5 =
* New Sales by channel tab on the Lead Signal page: paid orders and revenue by Medium and Source for any date range (today, last week, month to date, last month, quarter, year, all time or custom dates), compared with the previous period or the previous year, and month by month side by side for longer ranges. It reads the Medium and Source stored on each order, so long ranges load quickly.
* Email sources from HubSpot name the tool that sent the email (ActiveCampaign, AutomateWoo...), not the campaign. The tool comes from the campaign's own orders on the site, or from the tool the site sends email with most. The campaign shows in the order box.
* A renewal paid from an email or an ad shows that visit as its second attribution.
* Emoji in stored names no longer turn into codes like "ud83c".
* HubSpot answers from 1.4.4 that mention email are asked again, to get the campaign.

= 1.4.4 =
* First attribution wins: an order's channel is now where the buyer first came from (our first visit, HubSpot's original source, or a Google Ads click before WooCommerce's last visit). A later, different source shows under it as "Second attribution" in the orders list and the order box.
* One column: Lead Signal's result now fills WooCommerce's own Origin column in the orders list, instead of a separate Channel column.
* Subscription renewals take the channel of the subscription's first order, since a renewal is charged on a schedule, not caused by a visit.
* Fixed: on stores that keep orders in the classic posts tables, the background sorting of older orders re-read the same orders in an endless loop. It now walks down by order ID and always ends; the hourly check is its own job.
* HubSpot answers saved by 1.4.3 are asked again once, to get both the original and the latest source. Smaller HubSpot batches, so each run stays well inside PHP time limits.
* A HubSpot Service Key (Development > Keys) works as well as a private app token.

= 1.4.3 =
* HubSpot source for older orders: with a HubSpot private app token (crm.objects.contacts.read), saved on the Lead Signal page or set as AWD_LEAD_SIGNAL_HUBSPOT_TOKEN, orders placed before Lead Signal ran use the buyer's source in HubSpot (by billing email) instead of WooCommerce's guess, so a Paid search contact in HubSpot shows as Paid search: Google. The latest source is used when HubSpot saw it before the order, otherwise the original source. Orders Lead Signal tracked itself, and manual orders, keep their own channel. Each order is looked up once, in the background.
* Medium filter in WooCommerce > Orders: a dropdown next to the other filters shows only the orders of one medium (Paid search, Organic search, Email...). The medium is saved on each order without saving the order itself, so no order hooks run and CRMs do not sync again; older orders are sorted in the background after the update.
* Every source starts with a capital letter, and unknown names keep their own spelling ("Houzz.com", "Newsletter_dec"). AutomateWoo, MailPoet, SendGrid and WooCommerce get their proper names.

= 1.4.2 =
* Channels are named "Medium: Source", for example "Paid search: Google", "Organic social: Instagram", "AI: ChatGPT", "Referral: houzz.com" or "Email: Mailchimp". Direct, Manual order and Unknown have no source. The Channel column, the Order source box, the monthly report (grouped by medium, with each source under it) and the orders endpoint (new medium and source fields) all use it.
* A Google Ads click ID that another plugin saved on the order (Conversion Bridge or another UTM or click-ID tracker: a meta key ending in gclid, gbraid or wbraid, or a saved landing URL or JSON that carries one) now counts as a Google Ads click, so older orders that WooCommerce calls direct or organic move to Paid search: Google.

= 1.4.1 =
* Google Ads click wins: when the shopper clicked a Google ad in the last 90 days, a later organic search, organic social, referral or direct visit no longer takes the order away from Google Ads (like Google Ads' own attribution). Another paid click or an email still does.
* Orders classified from WooCommerce's origin data now read the click ID (gclid, gbraid, wbraid, msclkid, fbclid and others) and UTM tags from the session's landing page, instead of trusting WooCommerce's "organic" guess from the referrer.
* The monthly report is recalculated after an update.

= 1.4.0 =
* WooCommerce order channels (only when WooCommerce is active, with or without Gravity Forms): each order records where the shopper came from, as Google Ads, Microsoft Ads, paid social, other paid ads, organic search, organic social, AI assistants, email, referral, other campaign, direct or manual order, from click IDs, UTM tags and the referring site. The last visit with a source counts, so a later typed or bookmarked visit does not hide the ad or post that brought the shopper.
* The Google Ads click ID (GCLID, GBRAID, WBRAID) is saved on the order, with hashed billing email and phone, for AWD Ads.
* New Channel column in WooCommerce > Orders, Order source box on each order, and a WooCommerce orders by channel report (orders, revenue, share) per month on the Lead Signal page. Orders from before this version use WooCommerce's own origin data.
* New endpoints for AWD Ads: /orders/report (monthly report) and /orders (paid orders with value and click IDs). /orders stays empty until AWD_LEAD_SIGNAL_ORDER_SALES is set, so a store whose purchase tag already reports sales to Google Ads is not counted twice.
* Adds no purchase events or tags. The Lead Signal page now also flags GTM4WP, Pixel Manager, Google for WooCommerce, Google Analytics for WooCommerce, Facebook for WooCommerce and PixelYourSite.
* Compatible with WooCommerce HPOS and the checkout block.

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
