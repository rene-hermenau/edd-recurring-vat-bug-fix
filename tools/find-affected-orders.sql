-- Find PayPal Standard renewal orders affected by the EDD Recurring VAT bug
-- These orders have tax = 0 but should have tax calculated from recurring_tax_rate
--
-- Usage: Run this query against your WordPress database
-- Note: Adjust table prefix (wp_) if your installation uses a different prefix

SELECT
    o.id as order_id,
    o.order_number,
    o.date_created,
    o.gateway,
    o.total,
    o.tax as current_tax,
    o.subtotal as current_subtotal,
    o.status,
    s.id as subscription_id,
    s.recurring_tax_rate,
    s.recurring_tax,
    -- Calculate what the tax SHOULD be (tax-inclusive formula)
    ROUND(o.total - (o.total / (1 + s.recurring_tax_rate)), 2) as expected_tax,
    -- Calculate what the subtotal SHOULD be
    ROUND(o.total / (1 + s.recurring_tax_rate), 2) as expected_subtotal
FROM wp_edd_orders o
INNER JOIN wp_edd_subscriptions s ON o.parent = s.parent_payment_id
WHERE
    o.parent > 0                                    -- Renewal order (has parent)
    AND o.gateway = 'paypal'                        -- PayPal Standard gateway
    AND o.tax = 0                                   -- Missing tax (the bug symptom)
    AND s.recurring_tax_rate > 0                    -- Should have tax
    AND o.status IN ('complete', 'edd_subscription') -- Completed orders only
ORDER BY o.date_created DESC;

-- Count total affected orders
-- SELECT COUNT(*) as total_affected_orders
-- FROM wp_edd_orders o
-- INNER JOIN wp_edd_subscriptions s ON o.parent = s.parent_payment_id
-- WHERE
--     o.parent > 0
--     AND o.gateway = 'paypal'
--     AND o.tax = 0
--     AND s.recurring_tax_rate > 0
--     AND o.status IN ('complete', 'edd_subscription');
