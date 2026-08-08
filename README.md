# Jarz WooCommerce Integration (WordPress plugin)

The WordPress half of three features whose other half lives in the ERPNext app
`jarz_woocommerce_integration`. Drop this directory into `wp-content/plugins/` and
activate it.

This plugin is **not** part of either existing git repo — the WordPress side has no
repo yet. It is a standalone plugin directory.

---

## The wire contract

Everything the two systems share is in this table. Nothing else crosses the
boundary. Change one column without the other and the feature goes quiet rather
than loud, which is the failure mode to be paranoid about.

| Order meta key | Direction | Written by | Read by |
|---|---|---|---|
| `_jarz_lat` | Woo → ERPNext | this plugin, at checkout | `services/geo_passthrough.extract_order_pin()` |
| `_jarz_lng` | Woo → ERPNext | this plugin, at checkout | `services/geo_passthrough.extract_order_pin()` |
| `_jarz_location` | Woo → ERPNext | this plugin (`"lat,lng"`, redundant copy) | `geo_passthrough` fallback via `_ORDER_COMBINED_META_KEYS` |
| `_jarz_pin_accuracy_m` | Woo → nobody | this plugin | **deliberately ignored** by ERPNext — see below |
| `_jarz_tracking_url` | ERPNext → Woo | `services/tracking_link.py` | this plugin (display only) |
| `_jarz_tracking_token` | ERPNext → Woo | `services/tracking_link.py` | this plugin (display only) |

User meta (so a returning customer keeps their pin): `jarz_lat`, `jarz_lng`,
`jarz_pin_accuracy_m`, plus `billing_jarz_lat` / `shipping_jarz_lat` (and `_lng`)
per address form.

Order statuses: `wc-out-for-delivery`, `wc-delivery-failed`.

### Why `_jarz_pin_accuracy_m` is a dead end on purpose

ERPNext's geo contract (`COURIER_CONTRACTS.md` §3) requires that any write which
*moves* the coordinates also writes the accuracy — or clears it to `0` when the
incoming source has none. A WooCommerce customer pin is classified as having none,
so it lands with accuracy `0`, meaning "not reported". The value stored here exists
for a support agent looking at the order in wp-admin. The odd key name is the
signpost that nothing consumes it; do not "fix" it by renaming it to something
ERPNext looks like it might read.

---

## Feature 1 — the map pin (E1)

A MapLibre GL JS picker with OpenStreetMap raster tiles, on the classic checkout
and on My Account → Addresses.

**MapLibre, not the Google Maps JavaScript API.** Google bills per *map load*, and
a checkout picker loads on every checkout view — including the ones that never
convert and every bot that crawls the page. The meter would run on traffic that
earns nothing. MapLibre is BSD-licensed, and the tile source is ours to choose.

**The pin is never a gate.** Egyptian addresses are landmark prose ("behind the
Shell station, blue building, 3rd floor, ask for Hany") and that text remains the
thing we deliver to. So: no validation hook, no required field, no error notice,
and *a failed nonce drops the pin and lets the order through*. A stale nonce is
routine (cached page, expired session, a tab left open over lunch) and refusing the
order over it trades revenue for a coordinate we do not need.

There is deliberately **no address search box**. Nominatim's usage policy rules out
using it as a checkout autocomplete, and a landmark address would not geocode
anyway.

### Before production: the tile server

The default tile URL is `tile.openstreetmap.org`, whose usage policy targets modest
traffic and requires the attribution this plugin renders under the map. A busy
store should repoint it:

```php
add_filter( 'jarz_woo_map_tile_url', fn() => 'https://tiles.example.com/{z}/{x}/{y}.png' );
add_filter( 'jarz_woo_map_attribution', fn() => '&copy; Example Tiles' );
```

### Known limitation: block checkout

The picker renders on the **classic (shortcode) checkout**. The Cart/Checkout
*Blocks* checkout needs a JavaScript block integration, which is a separate build;
`cart_checkout_blocks` compatibility is declared as `false` so WooCommerce tells the
store rather than failing silently. If the store is on block checkout, either keep
the classic checkout page or the picker never appears — the My Account address form
still works either way, and a returning customer's pin still reaches the order
through user meta.

---

## Feature 2 — real fulfilment statuses (E2)

`wc-out-for-delivery` and `wc-delivery-failed`, registered with `register_post_status()`
plus the `wc_order_statuses` filter, included in the bulk-action menus (legacy and
HPOS) and in `woocommerce_reports_order_statuses`.

**There is no `wc_register_order_status()` in WooCommerce core.** The similarly
named `wc_register_order_type()` registers order *types*. `register_post_status()` +
`wc_order_statuses` is the supported route and is what this plugin uses; a
`function_exists()`-guarded call to `wc_register_order_status()` is included so a
store that has it from elsewhere is still covered.

**ERPNext never pushes `delivery-failed`.** Per `COURIER_CONTRACTS.md` §1 a failed
delivery keeps the invoice at `Out for Delivery` and records a reason code plus an
attempt number; the courier goes back. `outbound_sync._determine_status()` therefore
keeps the Woo order at `out-for-delivery`. `wc-delivery-failed` exists for the case
where a human decides the customer genuinely needs telling — a judgement call, not
an automatic consequence of one missed doorbell.

Registering a status gets you a label but **not** an email: core emails are wired to
specific transitions and nothing listens for a custom one. Two `WC_Email` subclasses
close that gap and appear in WooCommerce → Settings → Emails like any core email.
The out-for-delivery mail is **on** by default; the delivery-failed mail is **off**.

---

## Feature 3 — the tracking link (E3)

ERPNext mints an opaque token, serves the public tracking page, and pushes
`_jarz_tracking_url` / `_jarz_tracking_token` onto the order as part of its ordinary
outbound order sync.

**WooCommerce stores and displays a URL. That is all.** No polling, no courier
positions, no cached state, no scheduled task. Every live update happens in the
customer's browser against the ERPNext page, so there is no Woo ↔ ERPNext live
channel to build — and none to debug at 2am.

The link appears on My Account → Orders (row action), the order-detail page, the
thank-you page, in every WooCommerce order email (`woocommerce_email_order_details`),
and as a WhatsApp deeplink. It renders **only** when `_jarz_tracking_url` is present:
an empty tracking button generates the support call it was meant to prevent.

On the thank-you page it is almost always absent, and that is correct — ERPNext has
not ingested the order yet. It appears on reload and in the emails.

### WhatsApp

`jarz_woo_whatsapp_url( $order )` builds a `wa.me` deeplink carrying the tracking
URL. In Egypt this is how the link actually reaches people: transactional email gets
ignored, SMS costs money and truncates. Two shapes, same builder — a share link
(customer picks a chat) on customer-facing screens, and a send-to-this-number link
in wp-admin for support.

Local Egyptian mobiles (`01xxxxxxxxx`) are promoted to `201xxxxxxxxx`; `wa.me`
silently fails on anything that is not full international digits, which is the worst
possible failure mode for a support tool.

---

## ERPNext-side settings this depends on

In **WooCommerce Settings** (ERPNext Desk), section *Customer Tracking Link*:

| Field | Notes |
|---|---|
| `enable_outbound_tracking_url` | Master kill-switch, **off by default**. Surfaced on the Woo Sync Operations dashboard alongside the two older outbound switches. |
| `tracking_base_url` | e.g. `https://erp.orderjarz.com/track` (token appended as a path segment) or `https://erp.orderjarz.com/track?t={token}` using the `{token}` placeholder. Blank = nothing is pushed and one Error Log is filed; a wrong URL reaches customers by email and WhatsApp, so it is never guessed. |

Also required: `Sales Invoice.custom_tracking_token`, which is owned by `jarz_pos`.
The Woo app reads it and never declares it — `tabSales Invoice` is at MariaDB's
65,535-byte row limit, so no app may add another varchar column to it.

---

## Filters

| Filter | Purpose |
|---|---|
| `jarz_woo_map_tile_url` | Raster tile template. **Change this before going busy.** |
| `jarz_woo_map_attribution` | Attribution markup under the map. |
| `jarz_woo_maplibre_js_url` / `jarz_woo_maplibre_css_url` | Self-host MapLibre instead of the pinned CDN build. |
| `jarz_woo_default_lat` / `_lng` / `_zoom` / `jarz_woo_pinned_zoom` | Map defaults (Cairo, zoom 11). |
| `jarz_woo_checkout_map_hook` | Where the picker renders on the checkout. |
| `jarz_woo_needs_map_assets` | Force the map assets on/off for a request. |
| `jarz_woo_is_arabic` / `jarz_woo_is_rtl` | Override language/direction detection. |
| `jarz_woo_tracking_url` | Final say over the tracking URL. |
| `jarz_woo_tracking_url_from_token` | Rebuild the URL locally from the token, e.g. after a host change, without re-syncing every historical order. |
| `jarz_woo_email_include_tracking` | Per-email opt out. |
| `jarz_woo_whatsapp_message` / `jarz_woo_whatsapp_url` / `jarz_woo_whatsapp_country_code` | WhatsApp wording and routing. |
| `jarz_woo_show_whatsapp_share` | Hide the customer-facing share button. |

Actions: `jarz_woo_order_pin_saved`, `jarz_woo_user_pin_saved`.

Shortcodes: `[jarz_track_button]`, `[jarz_whatsapp_share]` — both refuse to render
another customer's order (a tracking URL is a bearer token, so an unguarded
`order_id` attribute would be an enumeration hole).

---

## Localisation

Every customer-facing string exists in English and Egyptian Arabic in
`includes/class-jarz-woo-i18n.php` and is looked up by key, so Arabic works with **no
build step**. `__()` is still called with the English text as the msgid, so a real
`.mo` file dropped into `languages/` transparently takes over — a translator's
wording beats a developer's.

Direction comes from `is_rtl()`, falling back to the locale, and the CSS uses logical
properties, so there is no mirrored stylesheet to keep in step.
