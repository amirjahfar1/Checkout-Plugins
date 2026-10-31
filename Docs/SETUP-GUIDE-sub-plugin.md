# Sub Domain Checkout: setup guide

**Fastest:** Sub Domain Checkout menu > Stores > enter the store's address > **Connect automatically**. You are taken to the store, confirm once there, and the two sites connect by themselves. The steps below are the manual way.

Install this plugin on your **payment site**. Every store runs Main Domain Checkout.

1. Sub Domain Checkout menu > **Stores**. Enter the store's address (and an optional name), click **Create store**.
2. The store appears under **Your stores** with its keys open. Click **Copy** next to the **connection code**.
3. On the store: Main Domain Checkout menu > Connection. Paste the code and Save, then Test connection.
4. Enable your real payment gateway (Stripe, PayPal, ...) in WooCommerce on this site.
5. **Checkout** tab: choose a blank page (default) or show the store logo, hide the billing form, email alerts.

Need the keys again? Open the store's **Connection details**. Lost control of a secret? **Advanced > Generate a new secret**, then paste the new code into the store within 24 hours.
