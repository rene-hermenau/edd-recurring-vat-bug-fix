<?php
/**
 * WP-CLI Command to Fix VAT on PayPal Standard Renewal Orders
 *
 * This command fixes orders affected by the EDD Recurring 2.13.5+ bug where
 * PayPal Standard renewal orders have incorrect VAT (0.00).
 *
 * Installation:
 * 1. Copy this file to your WordPress mu-plugins directory or include it in your theme/plugin
 * 2. The command will be available as: wp edd fix-vat-orders
 *
 * Usage:
 *   wp edd fix-vat-orders --preview              # List affected orders
 *   wp edd fix-vat-orders --dry-run              # Show changes without applying
 *   wp edd fix-vat-orders --execute              # Apply fixes
 *   wp edd fix-vat-orders --order-id=280413      # Target single order (preview mode)
 *   wp edd fix-vat-orders --execute --order-id=280413  # Fix single order
 *
 * @package EDD_Recurring_VAT_Fix
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'WP_CLI' ) ) {
    return;
}

/**
 * Fix VAT on PayPal Standard renewal orders affected by EDD Recurring 2.13.5+ bug.
 */
class EDD_Fix_VAT_Orders_Command {

    /**
     * Fix VAT on PayPal Standard renewal orders.
     *
     * ## OPTIONS
     *
     * [--preview]
     * : List affected orders without making changes.
     *
     * [--dry-run]
     * : Show what changes would be made without applying them.
     *
     * [--execute]
     * : Actually apply the fixes to the database.
     *
     * [--order-id=<id>]
     * : Target a specific order ID instead of all affected orders.
     *
     * ## EXAMPLES
     *
     *     # List all affected orders
     *     wp edd fix-vat-orders --preview
     *
     *     # Show what would be changed
     *     wp edd fix-vat-orders --dry-run
     *
     *     # Fix all affected orders
     *     wp edd fix-vat-orders --execute
     *
     *     # Fix a single order
     *     wp edd fix-vat-orders --execute --order-id=280413
     *
     * @param array $args       Positional arguments.
     * @param array $assoc_args Associative arguments.
     */
    public function __invoke( $args, $assoc_args ) {
        // Check EDD is active
        if ( ! function_exists( 'edd_get_order' ) ) {
            WP_CLI::error( 'Easy Digital Downloads is not active.' );
        }

        // Check EDD Recurring is active
        if ( ! function_exists( 'edd_recurring_get_subscription' ) ) {
            WP_CLI::error( 'EDD Recurring is not active.' );
        }

        $preview  = isset( $assoc_args['preview'] );
        $dry_run  = isset( $assoc_args['dry-run'] );
        $execute  = isset( $assoc_args['execute'] );
        $order_id = isset( $assoc_args['order-id'] ) ? absint( $assoc_args['order-id'] ) : null;

        // Determine mode
        if ( $execute ) {
            $mode = 'execute';
        } elseif ( $dry_run ) {
            $mode = 'dry-run';
        } else {
            $mode = 'preview';
        }

        WP_CLI::log( '' );
        WP_CLI::log( '=== EDD Recurring VAT Fix Tool ===' );
        WP_CLI::log( 'Mode: ' . strtoupper( $mode ) );
        WP_CLI::log( '' );

        // Get affected orders
        $orders = $this->get_affected_orders( $order_id );

        if ( empty( $orders ) ) {
            WP_CLI::success( 'No affected orders found.' );
            return;
        }

        WP_CLI::log( sprintf( 'Found %d affected order(s)', count( $orders ) ) );
        WP_CLI::log( '' );

        if ( $mode === 'preview' ) {
            $this->preview_orders( $orders );
            WP_CLI::log( '' );
            WP_CLI::log( 'Run with --dry-run to see what changes would be made.' );
            WP_CLI::log( 'Run with --execute to apply the fixes.' );
            return;
        }

        // Process orders
        $fixed   = 0;
        $skipped = 0;
        $errors  = 0;

        foreach ( $orders as $order_data ) {
            $result = $this->process_order( $order_data, $mode );

            if ( $result === true ) {
                $fixed++;
            } elseif ( $result === false ) {
                $errors++;
            } else {
                $skipped++;
            }
        }

        WP_CLI::log( '' );
        WP_CLI::log( '=== Summary ===' );
        WP_CLI::log( sprintf( 'Fixed: %d', $fixed ) );
        WP_CLI::log( sprintf( 'Skipped: %d', $skipped ) );
        WP_CLI::log( sprintf( 'Errors: %d', $errors ) );

        if ( $mode === 'dry-run' ) {
            WP_CLI::log( '' );
            WP_CLI::log( 'This was a DRY RUN. No changes were made.' );
            WP_CLI::log( 'Run with --execute to apply the fixes.' );
        } elseif ( $mode === 'execute' && $fixed > 0 ) {
            WP_CLI::success( sprintf( 'Successfully fixed %d order(s).', $fixed ) );
        }
    }

    /**
     * Get affected orders from database.
     *
     * @param int|null $order_id Specific order ID or null for all.
     * @return array
     */
    private function get_affected_orders( $order_id = null ) {
        global $wpdb;

        $orders_table        = $wpdb->prefix . 'edd_orders';
        $subscriptions_table = $wpdb->prefix . 'edd_subscriptions';

        $where_clause = '';
        if ( $order_id ) {
            $where_clause = $wpdb->prepare( ' AND o.id = %d', $order_id );
        }

        $sql = "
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
                s.recurring_tax
            FROM {$orders_table} o
            INNER JOIN {$subscriptions_table} s ON o.parent = s.parent_payment_id
            WHERE
                o.parent > 0
                AND o.gateway = 'paypal'
                AND o.tax = 0
                AND s.recurring_tax_rate > 0
                AND o.status IN ('complete', 'edd_subscription')
                {$where_clause}
            ORDER BY o.date_created DESC
        ";

        return $wpdb->get_results( $sql, ARRAY_A );
    }

    /**
     * Preview orders in a table format.
     *
     * @param array $orders Orders to preview.
     */
    private function preview_orders( $orders ) {
        $table_data = [];

        foreach ( $orders as $order ) {
            $expected_tax = $this->calculate_expected_tax( $order['total'], $order['recurring_tax_rate'] );

            $table_data[] = [
                'Order ID'     => $order['order_id'],
                'Order #'      => $order['order_number'],
                'Date'         => $order['date_created'],
                'Total'        => number_format( $order['total'], 2 ),
                'Current Tax'  => number_format( $order['current_tax'], 2 ),
                'Tax Rate'     => ( $order['recurring_tax_rate'] * 100 ) . '%',
                'Expected Tax' => number_format( $expected_tax, 2 ),
                'Status'       => $order['status'],
            ];
        }

        WP_CLI\Utils\format_items( 'table', $table_data, array_keys( $table_data[0] ) );
    }

    /**
     * Process a single order.
     *
     * @param array  $order_data Order data from database.
     * @param string $mode       'dry-run' or 'execute'.
     * @return bool|null True on success, false on error, null if skipped.
     */
    private function process_order( $order_data, $mode ) {
        $order_id     = $order_data['order_id'];
        $total        = (float) $order_data['total'];
        $tax_rate     = (float) $order_data['recurring_tax_rate'];
        $current_tax  = (float) $order_data['current_tax'];

        // Calculate expected tax
        $expected_tax     = $this->calculate_expected_tax( $total, $tax_rate );
        $expected_subtotal = $total - $expected_tax;

        WP_CLI::log( sprintf( 'Order #%d (ID: %d)', $order_data['order_number'], $order_id ) );
        WP_CLI::log( sprintf( '  Total: %s', number_format( $total, 2 ) ) );
        WP_CLI::log( sprintf( '  Tax Rate: %s%%', $tax_rate * 100 ) );
        WP_CLI::log( sprintf( '  Current Tax: %s -> Expected: %s', number_format( $current_tax, 2 ), number_format( $expected_tax, 2 ) ) );
        WP_CLI::log( sprintf( '  Current Subtotal: %s -> Expected: %s', number_format( $order_data['current_subtotal'], 2 ), number_format( $expected_subtotal, 2 ) ) );

        if ( $mode === 'dry-run' ) {
            WP_CLI::log( '  [DRY-RUN] Would update order and order items.' );
            WP_CLI::log( '' );
            return true;
        }

        // Execute mode - actually update the database
        try {
            // Update the order
            $order_updated = edd_update_order( $order_id, [
                'tax'      => $expected_tax,
                'subtotal' => $expected_subtotal,
            ] );

            if ( ! $order_updated ) {
                WP_CLI::warning( sprintf( '  Failed to update order %d', $order_id ) );
                return false;
            }

            // Update order items
            $order_items = edd_get_order_items( [ 'order_id' => $order_id ] );
            foreach ( $order_items as $item ) {
                $item_subtotal = $item->total - $expected_tax;
                edd_update_order_item( $item->id, [
                    'tax'      => $expected_tax,
                    'subtotal' => $item_subtotal,
                ] );
            }

            // Add order note for audit trail
            edd_add_note( [
                'object_type' => 'order',
                'object_id'   => $order_id,
                'content'     => sprintf(
                    'VAT bug fix applied: Tax corrected from %s to %s (rate: %s%%). Bug: EDD Recurring 2.13.5+ PayPal Standard renewal VAT calculation.',
                    number_format( $current_tax, 2 ),
                    number_format( $expected_tax, 2 ),
                    $tax_rate * 100
                ),
            ] );

            WP_CLI::log( '  [FIXED] Order updated successfully.' );
            WP_CLI::log( '' );
            return true;

        } catch ( Exception $e ) {
            WP_CLI::warning( sprintf( '  Error updating order %d: %s', $order_id, $e->getMessage() ) );
            return false;
        }
    }

    /**
     * Calculate expected tax from total and rate.
     *
     * Formula: tax = total - (total / (1 + rate))
     * This assumes the total is tax-inclusive.
     *
     * @param float $total    Total amount (tax-inclusive).
     * @param float $tax_rate Tax rate as decimal (e.g., 0.19 for 19%).
     * @return float
     */
    private function calculate_expected_tax( $total, $tax_rate ) {
        if ( $tax_rate <= 0 ) {
            return 0.00;
        }

        return round( $total - ( $total / ( 1 + $tax_rate ) ), 2 );
    }
}

// Register the command
WP_CLI::add_command( 'edd fix-vat-orders', 'EDD_Fix_VAT_Orders_Command' );
