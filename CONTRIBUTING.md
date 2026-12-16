# Contributing to Lean Subscriptions

Thanks for helping. Every bug report, idea and pull request makes the plugin better for everyone.

## Suggesting a feature

Open an issue using the **Feature request** template. Describe the problem you are trying to solve for your store, not only the solution. That helps us find the simplest way to build it. Upvote existing requests with a 👍 reaction so we can see what matters most.

## Reporting a bug

Open an issue using the **Bug report** template and include:

- WordPress, WooCommerce and PHP versions
- Whether you are in Stripe test or live mode
- Steps to reproduce, what you expected and what happened
- Any errors from **WooCommerce → Status → Logs** (source `lean-subscriptions`)

Never paste Stripe secret keys, webhook secrets or customer data into an issue.

## Pull requests

1. Fork the repository and create a branch from `main`.
2. Keep each pull request focused on one change.
3. Follow the [WordPress PHP coding standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/).
4. Escape output, sanitize input, and check nonces and capabilities on every action.
5. Keep strings translatable with the `lean-subscriptions` text domain.
6. Test in Stripe **test mode**. `tests/e2e-testclock.php` runs a full subscribe, renew and cancel cycle with a Stripe test clock:

   ```
   LSUB_E2E_PRODUCT=<product id> wp eval-file tests/e2e-testclock.php start --user=1
   LSUB_E2E_PRODUCT=<product id> wp eval-file tests/e2e-testclock.php advance --user=1
   LSUB_E2E_PRODUCT=<product id> wp eval-file tests/e2e-testclock.php check --user=1
   LSUB_E2E_PRODUCT=<product id> wp eval-file tests/e2e-testclock.php cleanup --user=1
   ```

7. Describe what you changed and how you tested it in the pull request.

## Design principles

- Stripe is the source of truth for billing. WordPress records what Stripe reports.
- Stay small. Prefer a hook that lets a site add behaviour over a new settings screen.
- Never store card details, and never trust a webhook without a valid Stripe signature.
- Renewal orders must stay normal WooCommerce orders.

## Licence

By contributing, you agree that your contributions are licensed under GPL-2.0-or-later, the same licence as the project.
