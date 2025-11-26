# Bug Report: VAT Calculation Broken for PayPal Standard Renewals

## Summary

PayPal Standard subscription renewal orders have incorrect VAT (0.00) since EDD Recurring version 2.13.5, even when the subscription has a valid `recurring_tax_rate` configured.

## Affected Versions

- **EDD Recurring:** 2.13.5, 2.13.6, 2.13.7 (and likely later versions)
- **NOT affected:** Versions prior to 2.13.5

## Severity

**High** - Financial/tax compliance issue. Incorrect invoices are being generated for all PayPal Standard renewal payments.

## Symptoms

- Renewal orders via PayPal Standard show `tax = 0.00`
- The `tax_rate` is correctly stored (e.g., 19%)
- The `total` amount is correct (includes tax)
- The `subtotal` equals `total` (should be `total - tax`)
- Stripe renewals are NOT affected

## Root Cause

### Location

**File:** `src/Subscriptions/Subscription.php`
**Method:** `calculate_renewal_tax()`
**Line:** 1886 (approximately)

### The Bug

In version 2.13.5, a new `calculate_renewal_tax()` method was introduced. The first condition uses `is_null()` instead of `empty()`:

```php
private function calculate_renewal_tax( $args ): float {

    if ( ! is_null( $args['tax'] ) ) {  // BUG: Should be ! empty()
        return (float) $args['tax'];
    }

    // ... VAT reverse charge check ...
    // ... tax rate calculation ...
}
```

### Why This Is Wrong

The PayPal Standard gateway (`includes/gateways/edd-recurring-paypal.php`, line ~496) explicitly passes `'tax' => 0`:

```php
$subscription_payment_args = array(
    'amount'         => $ipn_data['mc_gross'],
    'transaction_id' => $ipn_data['txn_id'],
    'tax'            => 0,  // Hardcoded to 0, expects add_payment() to calculate
);
```

When `$args['tax'] = 0`:
- `is_null(0)` returns `false`
- `! is_null(0)` returns `true`
- The function immediately returns `0.00` without calculating tax

### Why Stripe Works

The Stripe gateway (`src/Gateways/Stripe/Webhooks/Events/InvoicePaymentSucceeded.php`) only sets the `tax` key if Stripe provides tax data:

```php
if ( ! empty( $this->object->tax ) ) {
    $subscription_payment_args['tax'] = $this->object->tax / 100;
}
```

When no `tax` key exists:
- `$args['tax']` is `null` (undefined array key)
- `is_null(null)` returns `true`
- `! is_null(null)` returns `false`
- The function proceeds to calculate tax correctly

### The Previous Working Behavior (Pre-2.13.5)

In version 2.13.4 and earlier, the `add_payment()` method used inline tax calculation with `empty()`:

```php
if ( ! empty( $args['tax'] ) ) {
    $tax = $args['tax'];
} elseif ( ! empty( $this->recurring_tax_rate ) ) {
    $tax = $args['amount'] - ( $args['amount'] / ( 1 + $this->recurring_tax_rate ) );
}
```

When `$args['tax'] = 0`:
- `empty(0)` returns `true`
- `! empty(0)` returns `false`
- Falls through to calculate tax from `recurring_tax_rate`

## Fix

Change line 1886 from:

```php
if ( ! is_null( $args['tax'] ) ) {
```

To:

```php
if ( ! empty( $args['tax'] ) ) {
```

### Diff

```diff
private function calculate_renewal_tax( $args ): float {

-   if ( ! is_null( $args['tax'] ) ) {
+   if ( ! empty( $args['tax'] ) ) {
        return (float) $args['tax'];
    }
```

## Reproduction Steps

1. Have EDD with EDD Recurring 2.13.5+ installed
2. Have a PayPal Standard subscription with tax enabled (e.g., 19% VAT)
3. Process a renewal payment via PayPal IPN
4. Check the renewal order - tax will be 0.00 despite having a tax rate

## Impact Assessment

- **All PayPal Standard renewal orders** since upgrading to 2.13.5+ are affected
- Invoices show incorrect tax amounts
- Tax reporting will be incorrect
- May affect VAT compliance in EU and other regions
- Does NOT affect:
  - Initial subscription payments
  - Stripe renewals
  - Manual renewals
  - Other gateways that pass calculated tax values

## Additional Notes

The `calculate_renewal_tax()` method also includes a VAT reverse charge check (line ~1890) which correctly returns 0.00 for reverse-charged orders. This check still works correctly after the fix because it comes after the initial tax value check.

## Suggested Test Cases

1. PayPal renewal with `'tax' => 0` and subscription `recurring_tax_rate = 0.19` should calculate tax
2. Stripe renewal with no `tax` key and subscription `recurring_tax_rate = 0.19` should calculate tax
3. Any renewal with explicit `'tax' => 5.00` should use the explicit value
4. VAT reverse-charged orders should still return 0.00 tax

---

**Report Date:** 2025-11-26
**Reporter:** wp-staging.com
**Affected Order Example:** Order ID 280413 (165.41 EUR total, 19% rate, 0.00 EUR tax shown)
