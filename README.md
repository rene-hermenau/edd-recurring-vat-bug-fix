# EDD Recurring VAT Bug Fix

This repository documents a critical bug in **EDD Recurring 2.13.5+** that causes PayPal Standard renewal orders to have incorrect VAT (0.00) even when the subscription has a valid tax rate configured.

## Bug Summary

- **Affected Versions:** EDD Recurring 2.13.5, 2.13.6, 2.13.7 (and likely later)
- **Severity:** High (financial/tax compliance issue)
- **Affected Gateway:** PayPal Standard only
- **NOT Affected:** Stripe, PayPal Commerce, and other gateways

### Symptoms

- Renewal orders via PayPal Standard show `tax = 0.00`
- The `tax_rate` is correctly stored (e.g., 19%)
- The `total` amount is correct (includes tax)
- The `subtotal` equals `total` (should be `total - tax`)
- Invoices are incorrect for tax/VAT compliance

## Root Cause

In version 2.13.5, a new `calculate_renewal_tax()` method was introduced in `src/Subscriptions/Subscription.php`. The first condition incorrectly uses `is_null()` instead of `empty()`:

```php
// Line ~1886 - BUGGY CODE
if ( ! is_null( $args['tax'] ) ) {
    return (float) $args['tax'];
}
```

The PayPal Standard gateway passes `'tax' => 0` expecting the system to calculate tax. However:
- `is_null(0)` returns `false`
- `! is_null(0)` returns `true`
- The function immediately returns `0.00` without calculating tax

### Why Stripe Works

Stripe only sets the `tax` key if there's actual tax data from the webhook. When no `tax` key exists, the check fails and tax is calculated correctly.

## The Fix

Change line ~1886 in `src/Subscriptions/Subscription.php` from:

```php
if ( ! is_null( $args['tax'] ) ) {
```

To:

```php
if ( ! empty( $args['tax'] ) ) {
```

See [fix/subscription-calculate-renewal-tax.patch](fix/subscription-calculate-renewal-tax.patch) for the complete patch.

## Repository Contents

```
├── README.md                           # This file
├── BUG-REPORT.md                       # Detailed bug report for EDD developers
├── fix/
│   └── subscription-calculate-renewal-tax.patch  # Git patch file
├── test/
│   └── test-calculate-renewal-tax.php  # PHPUnit test demonstrating the bug
└── tools/
    ├── class-fix-vat-orders-command.php  # WP-CLI command to fix affected orders
    └── find-affected-orders.sql          # SQL query to identify affected orders
```

## How to Fix Affected Orders

### Step 1: Apply the Code Fix

Apply the patch or manually change line ~1886 in your `edd-recurring/src/Subscriptions/Subscription.php`:

```diff
- if ( ! is_null( $args['tax'] ) ) {
+ if ( ! empty( $args['tax'] ) ) {
```

### Step 2: Find Affected Orders

Run the SQL query in `tools/find-affected-orders.sql` to identify orders needing correction.

### Step 3: Fix Affected Orders

Use the WP-CLI command to fix affected orders:

```bash
# Copy the command file to mu-plugins
cp tools/class-fix-vat-orders-command.php /path/to/wp-content/mu-plugins/

# Preview affected orders
wp edd fix-vat-orders --preview

# Dry run (show what would change without applying)
wp edd fix-vat-orders --dry-run

# Execute fixes
wp edd fix-vat-orders --execute

# Fix a single specific order
wp edd fix-vat-orders --execute --order-id=12345
```

## Testing

Run the included test to verify the bug and fix:

```bash
php test/test-calculate-renewal-tax.php
```

## License

MIT License - Feel free to use this fix and report the bug to EDD.

## Credits

Bug discovered and documented by [WP STAGING](https://wp-staging.com)
