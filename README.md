# Lean Subscriptions Lite for WooCommerce

Sell monthly and yearly subscriptions in WooCommerce, with Stripe doing the billing. Stripe runs the schedule, retries failed cards and stores card details. WooCommerce keeps a normal order for every payment, so your emails, reports and invoices keep working.

This is **Lite (version 1.1)**: open source under the GPL, yours to use on any number of sites.

> ### Want the full version?
> **[Lean Subscriptions 1.2+](https://leanextensions.com/plugins/subscriptions/)** adds the shared Lean dashboard, Product Add-Ons on subscription products (charges join the subscription or the first payment), new developer hooks, automatic updates inside WordPress and support from the developer within 24 hours.
>
> It's part of **[Lean Extensions](https://leanextensions.com/)**: 12 WooCommerce plugins (Memberships, Bookings, Invoices, B2B and more) for a quarter of the price of the official ones. [Compare Lite and the full version](#lite-vs-full)

**Documentation:** https://leanextensions.com/docs/subscriptions/
**Download Lite:** [Releases](../../releases)

## Features

- Turn any simple product into a subscription: daily, weekly, monthly or yearly
- Offer monthly **and** yearly on the same product, with the saving shown
- Optional free trial and minimum term (for example 12 months)
- Payment on Stripe Checkout: cards, Apple Pay, Google Pay, Link and promotion codes
- A WooCommerce renewal order for every payment
- Failed payments put the subscription on hold while Stripe retries automatically
- Customers cancel, resume and update their card from My Account
- Admin list under WooCommerce → Subscriptions with status filters
- Daily background check against Stripe that catches any missed webhook
- Shortcode and checkout links for page builders and pricing tables
- Developer hooks for every lifecycle event

## Why it is different

Most subscription plugins run the whole billing schedule from WordPress cron jobs. This one hands the schedule to [Stripe Billing](https://stripe.com/billing), which is built for it, and keeps WordPress doing what it is good at: products, customers and orders. The result is about 1,500 lines of PHP with no yearly licence.

## Requirements

- WordPress 6.2+
- WooCommerce 8+ (HPOS and the block checkout are supported)
- PHP 7.4+
- A Stripe account

## Quick start

1. Download the zip from [Releases](../../releases), then go to **Plugins → Add New → Upload Plugin** and activate it.
2. Open **WooCommerce → Subscriptions**. If the WooCommerce Stripe Payment Gateway is set up, its key is used automatically. Otherwise paste your Stripe secret key.
3. Click **Connect webhook**.
4. In the Stripe Dashboard, open **Settings → Billing → Customer portal** and press **Save** once.
5. Edit a simple product and tick **Subscription** in the General tab.

Full guide: https://leanextensions.com/docs/subscriptions/

## Shortcode and links

```
[lsub_subscribe product="123"]
[lsub_subscribe product="123" billing="month"]
[lsub_subscribe product="123" billing="year" label="Go yearly"]
```

Or link straight to checkout: `/?lsub_subscribe=123` or `/?lsub_subscribe=123&billing=year`.

## Hooks

```php
do_action( 'lsub_subscription_activated', $subscription, $order );
do_action( 'lsub_subscription_renewed', $subscription, $order );
do_action( 'lsub_subscription_payment_failed', $subscription, $invoice );
do_action( 'lsub_subscription_status_{active|on-hold|pending-cancel|cancelled}', $subscription, $old_status );
do_action( 'lsub_subscription_status_changed', $subscription, $old_status, $new_status );
```

Renewal orders carry the meta `_lsub_renewal = yes`, so one-off steps such as issuing a licence key can be skipped on renewals.

## Project layout

```
lean-subscriptions.php        Bootstrap, activation, Plugins-screen links
includes/class-stripe.php     Minimal Stripe API client and webhook signature check
includes/class-subscription.php  Subscription records (custom post type) and statuses
includes/class-product.php    Product settings and Subscribe buttons
includes/class-checkout.php   Stripe Checkout sessions, activation, renewals, daily sync
includes/class-webhook.php    REST webhook endpoint and event dispatch
includes/class-account.php    My Account → Subscriptions
includes/class-admin.php      WooCommerce → Subscriptions screen and settings
tests/e2e-testclock.php       End-to-end test against Stripe test mode with a test clock
uninstall.php                 Clean removal
```

## Contributing

Bug reports, feature ideas and pull requests are all welcome. See [CONTRIBUTING.md](CONTRIBUTING.md). Ideas we would love help with:

- Plan switching with proration
- Coupons that apply to renewals
- Email notifications for upcoming renewals
- Translations

## Security

Please report security issues privately, not in a public issue. See [SECURITY.md](SECURITY.md).

## Lite vs full

| | Lite (this repo) | [Full version](https://leanextensions.com/plugins/subscriptions/) |
|---|---|---|
| Monthly, yearly, weekly and daily billing on Stripe | Yes | Yes |
| Renewal orders, failed-payment retries, My Account | Yes | Yes |
| Shortcode and checkout links | Yes | Yes |
| Lean dashboard shared with other Lean plugins | No | Yes |
| Product Add-Ons on subscription products | No | Yes |
| Members-only access with [Lean Memberships](https://leanextensions.com/plugins/memberships/) | No | Yes |
| Automatic updates in WordPress | No | Yes |
| Support from the developer within 24 hours | Community (GitHub issues) | Yes |
| Price | No charge | From £54 a year, or a one-off lifetime licence |

## Support

Questions and bug reports for Lite: open a [GitHub issue](../../issues). For the full version, email support@leanextensions.com.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
