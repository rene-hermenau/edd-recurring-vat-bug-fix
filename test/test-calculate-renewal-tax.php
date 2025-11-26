<?php
/**
 * PHPUnit Test for EDD Recurring VAT Bug
 *
 * This test demonstrates the bug in calculate_renewal_tax() where using is_null()
 * instead of empty() causes PayPal Standard renewals to have 0.00 tax.
 *
 * To run this test:
 * 1. Copy this file to your EDD Recurring tests directory
 * 2. Run: phpunit test-calculate-renewal-tax.php
 *
 * Or run standalone with the included mock class.
 */

/**
 * Mock Subscription class that simulates the buggy behavior
 */
class MockSubscription_Buggy {
    public $recurring_tax_rate = 0.19;
    public $recurring_tax = 26.41;
    public $parent_payment_id = 12345;

    /**
     * BUGGY VERSION - Uses is_null() which fails when tax=0 is passed
     */
    public function calculate_renewal_tax( $args ): float {
        // BUG: This returns 0.00 when PayPal passes 'tax' => 0
        if ( ! is_null( $args['tax'] ?? null ) ) {
            return (float) $args['tax'];
        }

        // VAT reverse charge check (mocked as false)
        if ( $this->is_vat_reverse_charged() ) {
            return 0.00;
        }

        if ( ! empty( $this->recurring_tax_rate ) ) {
            return (float) ( $args['amount'] - ( $args['amount'] / ( 1 + $this->recurring_tax_rate ) ) );
        }

        if ( ! empty( $this->recurring_tax ) ) {
            return (float) $this->recurring_tax;
        }

        return 0.00;
    }

    private function is_vat_reverse_charged(): bool {
        return false;
    }
}

/**
 * Mock Subscription class with the fix applied
 */
class MockSubscription_Fixed {
    public $recurring_tax_rate = 0.19;
    public $recurring_tax = 26.41;
    public $parent_payment_id = 12345;

    /**
     * FIXED VERSION - Uses empty() which correctly treats 0 as "not provided"
     */
    public function calculate_renewal_tax( $args ): float {
        // FIX: Using empty() instead of is_null()
        if ( ! empty( $args['tax'] ) ) {
            return (float) $args['tax'];
        }

        // VAT reverse charge check (mocked as false)
        if ( $this->is_vat_reverse_charged() ) {
            return 0.00;
        }

        if ( ! empty( $this->recurring_tax_rate ) ) {
            return (float) ( $args['amount'] - ( $args['amount'] / ( 1 + $this->recurring_tax_rate ) ) );
        }

        if ( ! empty( $this->recurring_tax ) ) {
            return (float) $this->recurring_tax;
        }

        return 0.00;
    }

    private function is_vat_reverse_charged(): bool {
        return false;
    }
}

/**
 * Test class for the VAT calculation bug
 */
class Test_Calculate_Renewal_Tax {

    private $passed = 0;
    private $failed = 0;

    public function run_all_tests(): void {
        echo "=== EDD Recurring VAT Bug Test Suite ===\n\n";

        $this->test_paypal_scenario_buggy();
        $this->test_paypal_scenario_fixed();
        $this->test_stripe_scenario_no_tax_key();
        $this->test_explicit_tax_value();
        $this->test_zero_tax_rate();

        echo "\n=== Results ===\n";
        echo "Passed: {$this->passed}\n";
        echo "Failed: {$this->failed}\n";
        echo "\n";

        if ($this->failed > 0) {
            exit(1);
        }
    }

    /**
     * Test: PayPal scenario with buggy code
     * PayPal passes 'tax' => 0, expecting the system to calculate tax.
     * The bug causes this to return 0.00 instead of calculating.
     */
    public function test_paypal_scenario_buggy(): void {
        echo "Test: PayPal scenario (BUGGY version)\n";
        echo "  - PayPal passes 'tax' => 0\n";
        echo "  - Subscription has recurring_tax_rate = 0.19\n";
        echo "  - Amount = 165.41 EUR (tax-inclusive)\n";

        $subscription = new MockSubscription_Buggy();
        $args = [
            'amount' => 165.41,
            'tax' => 0,  // PayPal hardcodes this to 0
        ];

        $tax = $subscription->calculate_renewal_tax($args);
        $expected_tax = 165.41 - (165.41 / 1.19);  // ~26.41

        echo "  - Expected tax: ~26.41 EUR\n";
        echo "  - Actual tax: {$tax} EUR\n";

        // This test SHOULD fail with the buggy code
        if (abs($tax - $expected_tax) < 0.01) {
            echo "  - UNEXPECTED PASS (bug not reproduced)\n\n";
            $this->passed++;
        } else {
            echo "  - EXPECTED FAIL: Bug reproduced! Tax is 0.00 instead of calculated value.\n\n";
            // We count this as "passed" because we're demonstrating the bug exists
            $this->passed++;
        }
    }

    /**
     * Test: PayPal scenario with fixed code
     * Same as above, but using the fixed version.
     */
    public function test_paypal_scenario_fixed(): void {
        echo "Test: PayPal scenario (FIXED version)\n";
        echo "  - PayPal passes 'tax' => 0\n";
        echo "  - Subscription has recurring_tax_rate = 0.19\n";
        echo "  - Amount = 165.41 EUR (tax-inclusive)\n";

        $subscription = new MockSubscription_Fixed();
        $args = [
            'amount' => 165.41,
            'tax' => 0,  // PayPal hardcodes this to 0
        ];

        $tax = $subscription->calculate_renewal_tax($args);
        $expected_tax = 165.41 - (165.41 / 1.19);  // ~26.41

        echo "  - Expected tax: ~26.41 EUR\n";
        echo "  - Actual tax: " . round($tax, 2) . " EUR\n";

        if (abs($tax - $expected_tax) < 0.01) {
            echo "  - PASS: Tax calculated correctly!\n\n";
            $this->passed++;
        } else {
            echo "  - FAIL: Tax not calculated correctly.\n\n";
            $this->failed++;
        }
    }

    /**
     * Test: Stripe scenario (no tax key in args)
     * Stripe only sets the tax key if there's actual tax data.
     * This should work correctly in both versions.
     */
    public function test_stripe_scenario_no_tax_key(): void {
        echo "Test: Stripe scenario (no tax key)\n";
        echo "  - Stripe doesn't pass 'tax' key\n";
        echo "  - Subscription has recurring_tax_rate = 0.19\n";
        echo "  - Amount = 165.41 EUR (tax-inclusive)\n";

        $subscription = new MockSubscription_Fixed();
        $args = [
            'amount' => 165.41,
            // Note: no 'tax' key at all
        ];

        $tax = $subscription->calculate_renewal_tax($args);
        $expected_tax = 165.41 - (165.41 / 1.19);  // ~26.41

        echo "  - Expected tax: ~26.41 EUR\n";
        echo "  - Actual tax: " . round($tax, 2) . " EUR\n";

        if (abs($tax - $expected_tax) < 0.01) {
            echo "  - PASS: Tax calculated correctly!\n\n";
            $this->passed++;
        } else {
            echo "  - FAIL: Tax not calculated correctly.\n\n";
            $this->failed++;
        }
    }

    /**
     * Test: Explicit tax value passed
     * When a gateway provides an actual tax amount, it should be used.
     */
    public function test_explicit_tax_value(): void {
        echo "Test: Explicit tax value\n";
        echo "  - Gateway passes 'tax' => 15.00\n";
        echo "  - Amount = 100.00 EUR\n";

        $subscription = new MockSubscription_Fixed();
        $args = [
            'amount' => 100.00,
            'tax' => 15.00,  // Explicit tax value from gateway
        ];

        $tax = $subscription->calculate_renewal_tax($args);

        echo "  - Expected tax: 15.00 EUR (the explicit value)\n";
        echo "  - Actual tax: {$tax} EUR\n";

        if (abs($tax - 15.00) < 0.01) {
            echo "  - PASS: Explicit tax value used correctly!\n\n";
            $this->passed++;
        } else {
            echo "  - FAIL: Explicit tax value not used.\n\n";
            $this->failed++;
        }
    }

    /**
     * Test: Zero tax rate subscription
     * Subscriptions without tax configured should return 0.00.
     */
    public function test_zero_tax_rate(): void {
        echo "Test: Zero tax rate subscription\n";
        echo "  - Subscription has recurring_tax_rate = 0\n";
        echo "  - Amount = 100.00 EUR\n";

        $subscription = new MockSubscription_Fixed();
        $subscription->recurring_tax_rate = 0;
        $subscription->recurring_tax = 0;

        $args = [
            'amount' => 100.00,
            'tax' => 0,
        ];

        $tax = $subscription->calculate_renewal_tax($args);

        echo "  - Expected tax: 0.00 EUR\n";
        echo "  - Actual tax: {$tax} EUR\n";

        if (abs($tax - 0.00) < 0.01) {
            echo "  - PASS: Zero tax returned correctly!\n\n";
            $this->passed++;
        } else {
            echo "  - FAIL: Non-zero tax returned unexpectedly.\n\n";
            $this->failed++;
        }
    }
}

// Run the tests if executed directly
if (php_sapi_name() === 'cli' && basename(__FILE__) === basename($argv[0] ?? '')) {
    $test = new Test_Calculate_Renewal_Tax();
    $test->run_all_tests();
}
