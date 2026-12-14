# Changelog

Both plugins are versioned independently. Every deploy bumps the version of each plugin that changed (see CLAUDE.md).

## Main Domain Checkout (store plugin)

### 2.13.1
- Test release to check automatic updates; no functional change.

### 2.13.0
- Updates come straight from the public GitHub repository. No token and no payment site connection needed to update.

### 2.12.1
- "Check for updates" now finds a release the moment it is published.

### 2.12.0
- Updates now come through the connected payment site. Stores need no GitHub token; a previously saved one is deleted.

### 2.11.1
- "Update now" button on the dashboard, the Plugins screen and the plugin's pages while a newer release is out.

### 2.11.0
- New: updates from GitHub releases, installed automatically (can be switched off).
- New Updates tab with a "Check for updates" button that installs a newer release at once.

### 2.10.0
- Branding tab: a show/hide switch for the store name, logo, site icon, button colour and support email. Only what is switched on appears on the payment page. The button colour is off by default.

### 2.9.0
- New: optional payment reminder email for customers who went to pay and did not finish (Checkout tab, off by default). Its link takes them straight back to payment, on any device.
- "Pay" links on unpaid orders (My account, order emails) now go to the payment site instead of the store's own pay page.
- A payment link still works when WooCommerce cancelled the order for not being paid in time (up to 3 days).
- The redirect page shows the store's logo or name.
- Fixed: abandoned orders that had used up their automatic checks could stop newer orders from being checked.

### 2.8.0
- When the payment site is not accepting the store's payments (paused, limit reached, order outside min/max), the customer sees the reason at the top of the cart and checkout pages (classic and block), and cannot place the order: the classic checkout shows it as an error, the block checkout refuses the order before payment. Nobody is sent to the payment site just to be turned away.
- Health check shows whether the payment site is currently turning this store's customers away.

### 2.7.1
- Wider admin layout (up to 1320px) so tables and cards have room.

### 2.7.0
- The availability check now also sends the order total and currency, so the payment site can enforce minimum / maximum order amounts and store limits. The customer sees the reason at checkout.

### 2.6.0
- Before sending a customer to the payment site, the store asks it whether the store is accepted. If the payment site says no (store paused), the customer sees its message at checkout / in the cart instead of being sent away. If the payment site cannot be asked, customers go through as before.
- The "Redirecting to secure payment" page shows a "Back to cart" button if the browser has not moved on after 8 seconds.

### 2.5.0
- New Health check tab: HTTPS, permalinks, cron, connection to the payment site, plugin version match, tax/shipping match, whether payment confirmations can reach the store, orders waiting for payment. Plus a copyable list of recent errors.
- "Check payment on the payment site" order action asks the payment site what happened and marks the order paid if it was.
- Hourly safety net: unpaid orders that were sent to the payment site are checked automatically (up to 6 times each, last 3 days). Orders found paid are completed and the admin gets an email. If the payment site cannot be reached the admin gets one email per 6 hours.
- Rate limit on the confirmation endpoint.

### 2.4.0
- The payment site no longer has to use the same currency: customers pay in this store's currency. The currency mismatch warnings are gone and the payment method is never hidden because of currency.

### 2.3.1
- Sends each item's full details (variation attributes and any option/add-on saved by other plugins) to the payment site.

### 2.3.0
- Connection tab: "Order calculation check" compares taxes and shipping on both sites and says what to enable on the payment site (nothing needed if the store has them off). Also shown after Test connection.

### 2.2.3
- Connection tab: Disconnect button (with a confirmation) removes the saved payment site address, secret and currency.

### 2.2.2
- A connection started from the payment site now finishes back on the payment site (Stores tab, store highlighted). Started on the store, it finishes on the store.
- Sends its currency during connection and the connection test, and confirms "Both sites use X" after connecting. The Connection tab reminds that both sites must use the same currency.

### 2.2.1
- Currency mismatch with the payment site is detected (connection test, automatic connection, and once an hour on the Connection tab). A warning is shown, the payment method is hidden and customers are no longer sent to a checkout that would be refused.
- "Redirecting to payment page" loading screen now also appears on the block checkout, and only for this payment method.

### 2.2.0
- One-click automatic connection: enter the payment site address, approve once there, keys are exchanged server-to-server. Manual connection code still available.
- Connection tab shows the saved address, secret (masked, with Show/Copy) and connection code; the address can be edited in place; "Reconnect automatically".
- Smart code field checks a pasted connection code before saving.
- A connect request arriving from the payment site needs a confirming click on the store.

### 2.1.2
- Settings page header shows the installed plugin version.

### 2.1.1
- Admin page now has its own top-level menu (Main Domain Checkout); opens the Connection tab once after activation.
- Admin CSS printed inline on the plugin's own screen only, so the UI can no longer lose its styles.
- Removed non-runtime files from the plugin folder (readme, translations template, docs). Docs live in the project's `Docs/` folder.

### 2.1.0
- Server-to-server payment confirmation with retries, POST hand-off, refund sync, corrected-address sync, secret rotation, connection-code pairing, Test connection.
- Tabbed modern settings UI (Connection, Checkout, Branding, Setup guide).

## Sub Domain Checkout (payment plugin)

### 2.16.1
- Test release to check automatic updates; no functional change.

### 2.16.0
- Updates come straight from the public GitHub repository. The access token field is gone and a saved token is deleted.

### 2.15.0
- Connection details: "Share with the store owner" copies the instructions, payment site address, secret key and connection code in one click.

### 2.14.1
- A store's "Check for updates" asks GitHub again instead of using a remembered answer.

### 2.14.0
- Passes store plugin releases on to connected stores. Only this site needs the GitHub token.

### 2.13.1
- "Update now" button on the dashboard, the Plugins screen and the plugin's pages while a newer release is out.
- Payment page is at most 1100px wide.

### 2.13.1
- Test release to check automatic updates; no functional change.

### 2.13.0
- New: updates from GitHub releases, installed automatically (can be switched off).
- New Updates tab with a "Check for updates" button that installs a newer release at once.

### 2.12.0
- Follows the store's branding switches: hidden items are not shown, and the store's button colour is applied only when the store switched it on. Update both plugins together.

### 2.11.0
- Checkout fields, form and buttons use the payment site's own default look. The plugin only styles the header, store links and footer. The store's accent colour is no longer applied.
- New footer on the payment page: who is being paid, the store's support email and a link back.
- A customer who returns after the hand-off expired is sent through their store and lands on the same order again.
- A visitor who came from a store and then adds one of this site's own products gets a normal checkout.
- Fixed: a gateway with an order or amount limit could not take its last allowed order.
- Fixed: the hourly safety net cut short the 2 to 24 hour confirmation retries.
- Fixed: a refund made while a confirmation was being sent could go unreported.
- Fixed: confirmations that can never be sent could block newer ones from being re-queued.
- Fixed: a paused store could still take payment from customers already on the checkout.
- Fixed: downloadable products can no longer carry a store's order.
- Fixed: rate limit counter did not reset under steady traffic; an already paid store order is found even if a newer unpaid copy exists.

### 2.10.1
- The collapsed details now have a "Billing details" heading. When the store sends a shipping address that differs from billing, a separate "Shipping details" line is shown too (the full form already carries both addresses when Edit is pressed).

### 2.10.0
- Checkout from the store now shows the billing form collapsed into a one-line summary (name, email, phone, address) with an Edit button that opens the full form. The form also opens by itself on any checkout error or failed payment.
- The form is collapsed whenever the store sent at least a name and email (before, it needed a complete address and phone too, so the full form was often still visible).


### 2.9.2
- The checkout page's "Back to <store>" / "Back to website" links now read "Continue shopping".

### 2.9.1
- Checkout page on phones: tighter, even spacing between sections; the big empty space under the pay button is gone (block and classic checkout).

### 2.9.0
- Time windows are now chosen by the admin: minutes, hours, days or months, for each gateway limit and for each of a store's two limits (first and second limit, each with its own orders, amount and window). Defaults stay 24 hours and 30 days, so existing settings keep working.

### 2.8.0
- Per-store message for customers when a limit is reached (store rules).
- Store card shows what is happening right now: paused by you, paused by its date, 24-hour or 30-day limit reached, or all its gateways at their limit.
- The admin gets one email (at most every 12 hours per limit) when a store's customers start being turned away.

### 2.7.1
- Wider admin layout (up to 1320px).
- Gateways table fits without scrolling; headings wrap. Cleaner number and date fields. Store rules shown in a 3-column panel.

### 2.7.0
- New "Gateways & limits" tab: lists the gateways active in WooCommerce with a 24-hour order limit and amount limit each, live usage with a bar, "use for store payments" switch and priority. A gateway at its limit is not offered to customers.
- Load balancing: off, take turns, least used first, or priority order. The customer sees the one chosen gateway and keeps it while it stays under its limit.
- Per store ("Limits and rules"): minimum / maximum order amount, orders and amount per 24 hours and per 30 days, which gateways the store may use, and an automatic pause date. Customers are told before they leave the store.
- New usage table (wcpdc_gateway_usage) records each order against its gateway. Nothing changes until limits or balancing are configured.

### 2.6.0
- Checkout page: always shows a slim bar with "Back to <store>" (or the store logo) and a "Secure payment" badge; "Back to cart" link above the form on both classic and block checkout.
- A paused store can have its own message for customers (Stores tab). Customers who arrive anyway get a clear page with a "Back to the store" button instead of a generic error.
- New signed endpoint (/wcpdc/v1/availability) lets the store check whether it is accepted before sending the customer.
- "Returning to <store>" page shows a "Return to <store>" button if the browser has not moved on after 8 seconds.

### 2.5.0
- New Health check tab: HTTPS, permalinks, cron, scheduler, transactions table, built-in product, payment gateways, every store, unconfirmed payments, connection API reachability, last refused checkout. Plus a copyable list of recent errors.
- Pause / Resume a store (Stores tab): a paused store's customers cannot start a payment here.
- New signed status endpoint (/wcpdc/v1/status) so a store can ask what happened to an order and catch up if a confirmation was lost.
- Hourly safety net re-queues confirmations that were never sent for paid orders.
- Rate limits on the ping, status and checkout entry points.

### 2.4.0
- Dynamic currency: each customer's checkout (cart, order, payment) uses the currency of the store they came from, per visitor/session, so stores with different currencies can pay at the same time. Amounts are the store's exact amounts, no conversion. Zero-decimal currencies (JPY, KRW and others) show without decimals.
- The currency mismatch warnings and refusal are removed. A currency WooCommerce does not know is still refused.
- Transactions summary and dashboard show money in each store's currency (totals are listed per currency).
- The payment gateway used here must support the store's currency; gateways that do not hide themselves for that checkout.

### 2.3.3
- Item details from the store (variation attributes, third-party add-ons) are shown under each item on checkout and saved on the payment site's order items. The carrier product's own variation details are no longer shown.
- Block checkout: the order summary no longer appears twice (page is wide enough for the side-by-side layout).
- WooCommerce messages (missing fields, declined payments) are always visible, including notices left from an earlier attempt.

### 2.3.2
- Transactions list keeps only the important columns (Method, Sent back, Store told removed; a failed store notification still shows under Status with Resend).
- The store order number links to that order in the store's admin.

### 2.3.1
- Transactions page uses the full width of the admin area; table fits without horizontal scrolling.

### 2.3.0
- Each store item is now carried by a real product of the payment site: a random one from the products assigned to the store, or from all products of the site if none are assigned. Simple and variable products both work (a random available variation is used). The choice is stable per order, so retries reuse the same order.
- The store's own names, prices, shipping, tax and totals are still used exactly; the store's order, thank-you page and emails are unchanged.
- Paying never reduces this site's stock and never creates a customer account.
- Customer emails of this site stay suppressed for store orders (also partial refund and cancelled).
- Shares its tax/shipping settings with the store so the store can show the calculation check.
### 2.2.3
- A store product that is deleted, variable or not purchasable (for example one imported from an older version) no longer blocks checkout: the built-in product is used instead.
- Customers now see "Payment is temporarily unavailable" for set-up problems; "link has expired" is shown only for old links.
- The Stores tab shows the reason of the last refused checkout (within 24 hours).

### 2.2.2
- Approval screen checks the store's currency against this site's and says clearly if they differ (or match).
- Stores whose currency differs are flagged on the Stores tab; the flag appears from a refused checkout, a connection test or a connection, and clears when they match.
- Add-store card reminds that every store must use this site's currency.
- Shows a connected message when a connection started here finishes (with a currency warning if needed).

### 2.2.0
- Add a store with "Connect automatically" (opens the store, which finishes the connection) or "Create keys manually".
- Approval screen for stores that start the connection themselves; one-time codes exchanged through a new `/wcpdc/v1/exchange` route.

### 2.1.2
- Settings and Transactions page headers show the installed plugin version.

### 2.1.1
- Own top-level menu (Sub Domain Checkout, with Stores and Transactions); opens the Stores tab once after activation.
- Admin CSS printed inline on the plugin's own screens only.
- Removed non-runtime files from the plugin folder.

### 2.1.0
- Create-store flow with instantly generated, copyable keys; modern tabbed UI; blank checkout page; Transactions ledger with notifications, retries, alerts, dashboard widget.
