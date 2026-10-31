# Checkout protocol (v2)

Two plugins talk to each other: **Main Domain Checkout** on each store, **Sub Domain Checkout** on the payment domain. This file is identical in both plugins.

## Tokens

Every message is a signed token. Each store shares one secret (32+ letters/digits) with the payment domain, which keeps a separate secret per store.

```
token = base64url(json) + "." + base64url(HMAC_SHA256(base64url(json), secret))
```

`base64url` is standard base64 with `+/` replaced by `-_` and no `=` padding. The JSON always contains:

| Field | Meaning |
|---|---|
| `iat` | Issued at (Unix time). Tokens older than 2 hours, or more than 5 minutes in the future, are rejected |
| `jti` | Random unique ID. Receivers of notifications remember it and answer a repeat as a duplicate |

Compare signatures with a constant-time function (`hash_equals`). A receiver may accept the current secret and, for 24 hours after a change, the previous one.

Customer data is only ever sent in POST bodies, never in a URL.

## 1. Store -> customer's browser -> payment domain

The store never puts the order in a link. After checkout the customer is sent to `{store}/?wcdc_go={order_id}&key={order_key}`. That short link (authorised by the order key, like WooCommerce's own pay links) builds a fresh token and answers with a page that immediately POSTs it:

```
POST {payment_url}
wcdc_action=checkout
wcdc_token=<token>
```

The payment domain accepts this on any URL, verifies it, builds the cart, and answers `302` to its checkout.

Payload:

| Field | Meaning |
|---|---|
| `v` | Protocol version, `2` |
| `action` | `checkout` |
| `origin` | Store URL. It must match a store registered on the payment domain, which uses it only to pick the secret, then verifies the signature |
| `return_url`, `cart_url`, `notify_url` | Store URLs. Each must be on the same host as `origin` or it is ignored |
| `order_id`, `order_key` | Store order identity. Echoed back untouched |
| `currency` | ISO code. Must equal the payment domain's currency |
| `items[]` | `product_id`, `variation_id`, `name`, `sku`, `quantity`, `unit_price` (before discounts and tax) |
| `coupons[]`, `discount_total` | Coupon codes and the total discount |
| `shipping_total`, `shipping_tax` | Shipping cost and its tax |
| `total` | Exactly what the customer must pay. The payment domain makes its cart total equal this |
| `brand` | Optional: `name`, `logo_url`, `icon_url`, `accent` (hex), `support_email` |
| `billing`, `shipping` | Optional address arrays |

## 2. Payment domain -> customer's browser -> store (return)

When the order-received page is reached, the payment domain POSTs to `return_url` (the store's home page, handled on any URL):

```
POST {return_url}
wcdc_action=return
wcdc_token=<token>
```

| Field | Meaning |
|---|---|
| `action` | `return` |
| `event`, `status` | `paid` or `failed` |
| `order_id`, `order_key` | From the checkout token |
| `reference` | Transaction ID, or the payment domain's order number |
| `billing`, `shipping` | Only for `paid`: the final addresses, which may have been corrected by the customer |

The store answers `303` to its order-received page (paid) or to its pay-for-order page (failed). Re-posting the same token is harmless.

## 3. Payment domain -> store (server-to-server)

The browser return can be lost (closed tab, lost connection). So the payment domain also confirms every outcome directly:

```
POST {notify_url}            (the store's /wp-json/wcdc/v1/notify)
Content-Type: application/json
{"token": "<token>"}
```

| Field | Meaning |
|---|---|
| `action` | `notify` |
| `event` | `paid`, `failed` or `refunded` |
| `order_id`, `order_key`, `reference` | As above |
| `billing`, `shipping` | With `paid` |
| `refunded_total` | With `refunded`: the **cumulative** amount refunded on the payment domain |

Answers: `200 {"ok":true}` on success (including `"duplicate":true`), `401` bad or expired token, `404` unknown order, `409` the order is in a state that cannot accept the event, `400` malformed.

The payment domain retries failures after 1 min, 5 min, 30 min, 2 h, 6 h, 12 h and 24 h (8 attempts in all), then marks the payment "store not told", emails the admin, and offers a Resend button.

All three paths share one rule set on the store:

* `paid` completes the order only from pending, on-hold or failed. An already paid order is left alone.
* `failed` never overrides a paid order.
* `refunded` creates a refund for the difference between `refunded_total` and what the store already refunded, so repeats and partial refunds are safe.

## 4. Connection test

```
POST {payment_url}?rest_route=/wcpdc/v1/ping     {"token": "<ping>"}
```

`ping` = `{action:"ping", origin:<store url>}`. The payment domain answers `{"ok":true,"token":"<pong>"}` where `pong` = `{action:"pong", currency, site, version}`, signed with the store's secret. `404 wcpdc_unknown_store` means the store is not registered, `401` means the secrets differ.

## Connection code

The payment domain shows each store a code: `wcpdc1.` + base64url(`{"u":<payment url>,"s":<secret>}`). Pasting it into the store's settings fills in the URL and the secret. It contains the secret, so treat it as private.

## 5. Automatic connection (one click)

Replaces copying the connection code. The secret never appears in a URL.

**Store starts it** (Connection tab, "Connect automatically"):

1. The store creates a random `verifier` (64 letters/digits) and `state`, keeps them for 15 minutes, and sends the admin's browser to
   `{payment}/wp-admin/admin.php?page=wcpdc-settings&wcpdc_connect=1&store_url=&store_name=&return_url=&challenge=sha256hex(verifier)&state=`.
   `return_url` must be on the store's own host.
2. The payment site (admin logged in) shows an approval screen. On "Approve" it creates the store (or reuses an existing one), makes a one-time `auth_code` bound to the challenge and the store address (valid 10 minutes), and sends the browser back to `return_url?wcdc_auth=<auth_code>&state=<state>`. "Cancel" sends it back with `wcdc_error=cancelled`.
3. The store checks `state`, then calls `POST {payment}?rest_route=/wcpdc/v1/exchange` with `{auth_code, verifier, store_url}`. The payment site burns the code, checks `sha256(verifier) == challenge` and the store address, and answers `{ok, payment_url, secret, site, currency}`. The store saves the address and secret (the old secret stays valid for 24 hours).

**Payment site starts it** ("Connect automatically" on the Stores tab):

1. The payment site creates a one-time `intent` (10 minutes, bound to the store address) and sends the browser to `{store}/wp-admin/admin.php?page=wcdc-settings&tab=connection&wcdc_connect_to=<payment url>&wcdc_intent=`.
2. The store never follows that link by itself (anyone could send an admin such a link). It shows "Connect to this payment site?" and starts step 1 above only after a confirming click, passing the `intent`.
3. Because the request carries a valid `intent`, the payment site skips its approval screen and continues from step 2.

Both the connect request (`store_currency`) and the ping (`currency`) carry the store's currency, so the payment site can flag a mismatch immediately. When the connection was started on the payment site, the store finishes by redirecting the admin back to `{payment}/wp-admin/admin.php?page=wcpdc-settings&tab=stores&msg=connected|connected_currency&connected_store=&store_currency=`.


## Calculation info (2.3.0)

The `pong` token and the `/wcpdc/v1/exchange` response include `info`: `{tax, shipping, incl}` booleans of the payment site. The store keeps them to show an order calculation check. Totals never depend on them: shipping, tax and discount are sent as fixed amounts and the payment site charges exactly the store's total.


## Item details (store 2.3.1 / payment 2.3.3)

Each entry of `items` may carry `meta`: a list of `{key, value}` text pairs (max 40, value max 1000 chars) with the item's visible order-item meta, i.e. variation attributes and add-on choices. The payment site shows and stores them on its order line. Optional: older stores simply send none.


## Currency (store 2.4.0 / payment 2.4.0)

The `currency` in the checkout token is authoritative. The payment site runs that visitor's cart and order in it (WooCommerce currency filter, per session). Amounts are not converted. The ping/pong and exchange `currency` fields are informational only.


## Status check (store 2.5.0 / payment 2.5.0)

POST /wp-json/wcpdc/v1/status with `{token}`; token payload `{action:'status', origin, order_id, order_key}` signed with the shared secret. Reply `{ok, token}`; token payload `{action:'status_result', state: paid|failed|pending|unknown, reference?, billing?, shipping?}`. The store applies a `paid` state exactly like a notification (idempotent). Public endpoints are rate limited per IP.


## Availability (store 2.6.0 / payment 2.6.0)

POST /wp-json/wcpdc/v1/availability with `{token}`; payload `{action:'availability', origin}`. Reply token payload `{action:'availability_result', accepting: bool, message}`. The store caches the answer for a minute and only blocks on an explicit `accepting:false`.


## Availability with order size (store 2.7.0 / payment 2.7.0)

The availability payload may carry `total` and `currency`. The payment site applies the store's minimum / maximum amount, volume limits and gateway limits and answers `accepting:false` with a customer-facing `message`. Older payment sites ignore the extra fields.
