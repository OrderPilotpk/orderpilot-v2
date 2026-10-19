<?php

namespace Tests\Unit;

use App\Domain\AI\Services\CheckoutSummaryFacts;
use PHPUnit\Framework\TestCase;
use Tests\Support\CheckoutSummaryFixture;

class CheckoutSummaryFactsTest extends TestCase
{
    private array $facts = [
        'items' => [
            ['name' => 'Zinger Burger', 'variant' => 'Large', 'quantity' => 2, 'unit_price' => 600, 'line_total' => 1200, 'add_ons' => [['name' => 'Cheese']]],
        ],
        'subtotal' => 1200,
        'delivery_fee' => 120,
        'total' => 1320,
        'fulfillment_type' => 'delivery',
        'delivery_address' => 'House 12, Street 4',
        'payment_method' => 'cod',
    ];

    public function test_complete_summary_with_free_wording_is_accepted(): void
    {
        $reply = CheckoutSummaryFixture::fromFacts($this->facts);
        $this->assertSame([], (new CheckoutSummaryFacts())->missing($reply, $this->facts));
    }

    public function test_missing_address_or_item_is_not_issuable(): void
    {
        $reply = "Subtotal PKR 1200\nDelivery PKR 120\nTotal PKR 1320\nPayment COD\nConfirm?";
        $missing = (new CheckoutSummaryFacts())->missing($reply, $this->facts);
        $this->assertContains('items.0.name', $missing);
        $this->assertContains('delivery_address', $missing);
    }

    public function test_invented_money_is_not_issuable_even_when_correct_totals_are_present(): void
    {
        $reply = CheckoutSummaryFixture::fromFacts($this->facts).' Extra service charge PKR 50.';
        $this->assertContains('unexpected_amount', (new CheckoutSummaryFacts())->missing($reply, $this->facts));
    }

    public function test_swapped_labeled_amounts_are_not_issuable(): void
    {
        $reply = str_replace('Subtotal PKR 1200', 'Subtotal PKR 1320', CheckoutSummaryFixture::fromFacts($this->facts));
        $this->assertContains('subtotal_mismatch', (new CheckoutSummaryFacts())->missing($reply, $this->facts));
    }
}
