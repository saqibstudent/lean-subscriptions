=== Lean Subscriptions for WooCommerce ===
Contributors: expertwebdeveloper
Donate link: https://expertwebdeveloper.com/lean-subscriptions/
Tags: subscriptions, recurring payments, stripe, woocommerce, memberships
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell monthly and yearly subscriptions in WooCommerce. Stripe handles the recurring billing; WooCommerce keeps the orders, customers and records.

== Description ==

Turn any simple product into a subscription in two clicks. Customers pick monthly or yearly, pay on Stripe's secure checkout, and manage everything from My Account.

* Monthly, yearly, weekly or daily billing — or offer monthly AND yearly on the same product
* Optional minimum term (for example 12 months on monthly plans)
* Optional free trial
* A renewal order is created in WooCommerce for every payment (normal emails, reports and invoices keep working)
* Failed payments put the subscription on hold; Stripe retries automatically
* Customers can cancel, resume and update their card from My Account → Subscriptions
* Admin list under WooCommerce → Subscriptions with status filters and "cancel now"
* Uses the keys from the WooCommerce Stripe gateway automatically — no extra setup
* Test mode with its own test key
* Developer hooks for every lifecycle event

== External services ==

This plugin connects to **Stripe** (https://stripe.com), a third-party payment service, because Stripe processes the subscription payments. Nothing is sent until you add a Stripe secret key in WooCommerce → Subscriptions (or the WooCommerce Stripe Payment Gateway plugin provides one).

What is sent and when:

* When a customer clicks Subscribe: the product name, price, billing period, trial length, the customer's email address and your site's return URLs are sent to the Stripe API (api.stripe.com) to create a Stripe Checkout session. The customer then enters their payment details on Stripe's own checkout page.
* When you click "Connect webhook": your site's webhook URL is registered with Stripe so Stripe can notify your site about payments.
* When Stripe sends a webhook, and once a day: the plugin asks Stripe for the current state of each subscription (status, period end, invoices) to keep WooCommerce in sync.
* When a customer or admin cancels, resumes or updates a card: the matching request is sent to Stripe, and customers may be sent to Stripe's hosted Customer Portal.

Card details never reach your site. Stripe's terms of service: https://stripe.com/legal/ssa. Stripe's privacy policy: https://stripe.com/privacy.

== Setup (5 minutes) ==

1. Install and activate. You need WooCommerce and a Stripe account (the WooCommerce Stripe Payment Gateway plugin is supported but not required).
2. Go to WooCommerce → Subscriptions. If the Stripe gateway is set up, the live key is picked up automatically. Otherwise paste your secret key.
3. Click "Connect webhook". This lets renewals, failed payments and cancellations sync on their own.
4. Edit a simple product → General tab → tick "Subscription". Set the price as the monthly price.
5. Optional: enter a "Yearly price" to let customers choose yearly, a "Minimum term", or a "Free trial".
6. In the Stripe Dashboard open Settings → Billing → Customer portal and press Save once, so "Update card" works.

That's it. The product page now shows "Subscribe" buttons for each billing option.

== Buttons anywhere (page builders, pricing tables) ==

Shortcode:

    [lsub_subscribe product="123"]                    both options
    [lsub_subscribe product="123" billing="month"]    monthly only
    [lsub_subscribe product="123" billing="year" label="Go yearly"]

Or link straight to checkout:

    https://example.com/?lsub_subscribe=123
    https://example.com/?lsub_subscribe=123&billing=year

Normal add-to-cart links for a subscription product are redirected to these automatically.

== Testing ==

Switch WooCommerce → Subscriptions → Mode to "Test", paste a test secret key (sk_test_…), click "Connect webhook", and subscribe with Stripe's test card 4242 4242 4242 4242.

== Hooks ==

    lsub_subscription_activated( $subscription, $order )
    lsub_subscription_renewed( $subscription, $order )
    lsub_subscription_payment_failed( $subscription, $invoice )
    lsub_subscription_status_{active|on-hold|pending-cancel|cancelled}( $subscription, $old_status )
    lsub_subscription_status_changed( $subscription, $old_status, $new_status )

Subscription objects provide get_id(), get_status(), get_billing_email(), get_items(), get_user_id(), get_product_id(), get_parent_order() and get_next_payment(), so most code written for WooCommerce Subscriptions objects works unchanged.

Renewal orders carry the meta `_lsub_renewal = yes` so fulfilment code can skip things that should only happen once (licence keys, account provisioning).

== Support and custom work ==

Need it set up, subscribers migrated from another plugin, or a custom feature (plan switching, member areas, licence keys)? Lean Subscriptions is built by Expert Web Developer: https://expertwebdeveloper.com/contact/

== FAQ ==

= How is this different from WooCommerce Subscriptions? =
WooCommerce Subscriptions is a large paid extension that runs the billing schedule inside WordPress. Lean Subscriptions is free and lets Stripe Billing do the scheduling, retries and card updates, while WooCommerce keeps a renewal order for every payment. Less code on your site, fewer cron jobs, and nothing to renew each year.

= Which payment methods work? =
Anything Stripe Checkout supports for recurring payments in your country (cards, Apple Pay, Google Pay, Link, and some bank debits).

= Do I need the WooCommerce Stripe Payment Gateway plugin? =
No. If it is installed, its keys are reused. Otherwise paste your Stripe secret key in WooCommerce → Subscriptions.

= Is it free? =
Yes, free and open source under the GPL. Documentation and support: https://expertwebdeveloper.com/lean-subscriptions/

= Does it store card details? =
No. Cards are stored by Stripe. Your site never sees them.

= What happens if a webhook is missed? =
A daily background check compares each subscription with Stripe and creates any missing renewal orders.

= Can I change a price later? =
Yes. New subscribers get the new price. Existing subscribers keep the price they signed up at.

== Changelog ==

= 1.1.1 =
* Help panel on the settings screen and a "Hire a developer" link on the Plugins screen, for setup, migrations and custom features.

= 1.1.0 =
* First public release.
* Settings and Documentation links on the Plugins screen.
* Notice when WooCommerce is missing.
* Translation-ready (languages/ folder).
* uninstall.php removes settings and webhook secrets; subscription records are kept unless LSUB_REMOVE_ALL_DATA is defined.

= 1.0.0 =
* First release.
