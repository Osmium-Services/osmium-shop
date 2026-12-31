<?php

declare(strict_types=1);

namespace Tests\Integration\Checkout;

use Osmium\Core\Library\StoreFinance;
use Osmium\Modules\Checkout\Models\CheckoutBasket;
use Osmium\Modules\Checkout\Models\CheckoutOrder;
use Osmium\Modules\Checkout\Services\CheckoutBasketService;
use Osmium\Modules\Checkout\Services\ShopOrderService;
use Osmium\Modules\Checkout\Services\ShopTotalsService;
use Tests\Helpers\ShopDatabaseTestCase;
use Tests\Helpers\AssertsRowFound;

class ShopOrderServiceTest extends ShopDatabaseTestCase
{
    use AssertsRowFound;

    private ShopOrderService $orders;
    private CheckoutBasketService $baskets;
    private int $testProductId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baskets = new CheckoutBasketService(new CheckoutBasket($this->db, 'checkout_baskets'));
        $totals = new ShopTotalsService(taxRatePercent: 20.0, deliveryCharge: 4.99);
        $this->orders = new ShopOrderService(
            orders: new CheckoutOrder($this->db, 'shop_orders'),
            basket: $this->baskets,
            totals: $totals,
            finance: new StoreFinance('GBP', '£', 'VAT', 20.0, 'GB'),
        );

        $this->testProductId = $this->createTestProduct();
    }

    /**
     * @return array<string, mixed>
     */
    private function validCustomer(): array
    {
        return [
            'customer_name' => 'Test Customer',
            'customer_email' => 'test@example.com',
            'delivery_address1' => '1 Test Street',
            'delivery_city' => 'Bristol',
            'delivery_postcode' => 'BS1 1AA',
        ];
    }

    public function test_creates_a_pending_order_with_line_items(): void
    {
        $basketId = $this->baskets->getOrCreateBasket('order-test-' . \uniqid());
        $this->baskets->addLine(basketId: $basketId, productId: $this->testProductId, quantity: 1);

        $order = $this->orders->createPendingOrder(
            basketId: $basketId,
            customer: $this->validCustomer(),
            ipAddress: '127.0.0.1',
            userAgent: 'PHPUnit',
        );

        $this->assertStringStartsWith('ORD-', $order['order_ref']);

        $stored = $this->found($this->orders->getOrder($order['id']));
        $this->assertSame('pending', $stored['status']);
        $this->assertCount(1, $stored['items']);
    }

    public function test_a_product_discontinued_after_it_was_added_cannot_be_ordered(): void
    {
        $basketId = $this->baskets->getOrCreateBasket('order-test-' . \uniqid());
        $this->baskets->addLine(basketId: $basketId, productId: $this->testProductId, quantity: 1);
        $this->db->prepare(sql: "UPDATE {$this->db->tablePrefix()}products SET status_id = 3 WHERE id = :id", bindings: [':id' => $this->testProductId])->execute();

        $this->expectException(\Osmium\Modules\Checkout\Services\ShopOrderException::class);
        $this->expectExceptionMessage('is no longer available');
        $this->orders->createPendingOrder(basketId: $basketId, customer: $this->validCustomer(), ipAddress: '127.0.0.1', userAgent: 'PHPUnit');
    }

    public function test_a_price_changed_since_the_basket_was_shown_stops_the_order_until_it_is_shown_again(): void
    {
        $basketId = $this->baskets->getOrCreateBasket('order-test-' . \uniqid());
        $this->baskets->addLine(basketId: $basketId, productId: $this->testProductId, quantity: 1);
        $this->db->prepare(sql: "UPDATE {$this->db->tablePrefix()}products SET price_exc_tax = 321.00 WHERE id = :id", bindings: [':id' => $this->testProductId])->execute();

        for ($attempt = 1; $attempt <= 2; $attempt++) { // Pressing pay again must not slip the new price through unseen
            try {
                $this->orders->createPendingOrder(basketId: $basketId, customer: $this->validCustomer(), ipAddress: '127.0.0.1', userAgent: 'PHPUnit');
                $this->fail("Attempt {$attempt} was accepted at a price the customer had not been shown");
            } catch (\Osmium\Modules\Checkout\Services\ShopOrderException $e) {
                $this->assertStringContainsString('price', $e->getMessage());
                $this->assertStringContainsString('reload', $e->getMessage());
            }
        }

        $this->baskets->getLines($basketId);
        $order = $this->orders->createPendingOrder(basketId: $basketId, customer: $this->validCustomer(), ipAddress: '127.0.0.1', userAgent: 'PHPUnit');
        $this->assertEqualsWithDelta(321.00, (float) $order['totals']['subtotal_exc_tax'], 0.001);
    }

    public function test_an_option_deleted_after_it_was_added_cannot_be_ordered(): void
    {
        $prefix = $this->db->tablePrefix();
        $this->db->prepare(sql: "INSERT INTO {$prefix}productoptiontypes (product_id, type_label, type_slug) VALUES (:id, 'Cable', :slug)", bindings: [':id' => $this->testProductId, ':slug' => 't' . \uniqid()])->execute();
        $typeId = (int) $this->db->lastInsertId();
        $this->db->prepare(sql: "INSERT INTO {$prefix}productoptionvalues (option_type_id, option_premium, option_descr) VALUES (:type, 10, 'Long')", bindings: [':type' => $typeId])->execute();
        $valueId = (int) $this->db->lastInsertId();
        $basketId = $this->baskets->getOrCreateBasket('order-test-' . \uniqid());
        $this->baskets->addLine(basketId: $basketId, productId: $this->testProductId, quantity: 1, optionValueIds: [$valueId]);
        $this->db->prepare(sql: "UPDATE {$prefix}productoptionvalues SET deleted_at = NOW() WHERE id = :id", bindings: [':id' => $valueId])->execute();

        $this->expectException(\Osmium\Modules\Checkout\Services\ShopOrderException::class);
        $this->expectExceptionMessage('option you chose');
        $this->orders->createPendingOrder(basketId: $basketId, customer: $this->validCustomer(), ipAddress: '127.0.0.1', userAgent: 'PHPUnit');
    }

    public function test_a_price_change_after_the_order_is_placed_leaves_the_order_alone(): void
    {
        $orderId = $this->pendingOrderId();
        $before = $this->found($this->orders->getOrder($orderId))['total_inc_tax'];
        $this->db->prepare(sql: "UPDATE {$this->db->tablePrefix()}products SET price_exc_tax = 999.00 WHERE id = :id", bindings: [':id' => $this->testProductId])->execute();

        $this->assertIsInt($this->orders->markPaid(orderId: $orderId, captureRef: 'CAP-OLD', payerEmail: null));
        $this->assertSame($before, $this->found($this->orders->getOrder($orderId))['total_inc_tax']);
    }

    public function test_mark_paid_is_idempotent(): void
    {
        $basketId = $this->baskets->getOrCreateBasket('order-test-' . \uniqid());
        $this->baskets->addLine(basketId: $basketId, productId: $this->testProductId, quantity: 1);
        $order = $this->orders->createPendingOrder(
            basketId: $basketId,
            customer: $this->validCustomer(),
            ipAddress: '127.0.0.1',
            userAgent: 'PHPUnit',
        );

        $first = $this->orders->markPaid(orderId: $order['id'], captureRef: 'CAP-1', payerEmail: 'payer@example.com');
        $second = $this->orders->markPaid(orderId: $order['id'], captureRef: 'CAP-1', payerEmail: 'payer@example.com');

        $this->assertIsInt($first);
        $this->assertNull($second); // The second call did nothing — one invoice number, not two
    }

    private function pendingOrderId(): int
    {
        $basketId = $this->baskets->getOrCreateBasket('order-test-' . \uniqid());
        $this->baskets->addLine(basketId: $basketId, productId: $this->testProductId, quantity: 1);

        return $this->orders->createPendingOrder(
            basketId: $basketId,
            customer: $this->validCustomer(),
            ipAddress: '127.0.0.1',
            userAgent: 'PHPUnit',
        )['id'];
    }

    public function test_mark_paid_stores_the_invoice_number_and_payment_details(): void
    {
        $orderId = $this->pendingOrderId();

        $invoiceNumber = $this->orders->markPaid(orderId: $orderId, captureRef: 'CAP-STORE', payerEmail: 'payer@example.com');

        $stored = $this->found($this->orders->getOrder($orderId));
        $this->assertSame('paid', $stored['status']);
        $this->assertSame($invoiceNumber, (int)$stored['invoice_number']);
        $this->assertSame('CAP-STORE', $stored['payment_capture_ref']);
        $this->assertSame('payer@example.com', $stored['payment_payer_email']);
    }

    public function test_how_the_customer_paid_is_stored_with_the_payment(): void
    {
        $withMethod = $this->pendingOrderId();
        $without = $this->pendingOrderId();

        $this->orders->markPaid(orderId: $withMethod, captureRef: 'CAP-M', payerEmail: null, paymentMethod: 'PayPal account');
        $this->orders->markPaid(orderId: $without, captureRef: 'CAP-N', payerEmail: null);

        $this->assertSame('PayPal account', $this->found($this->orders->getOrder($withMethod))['payment_method']);
        $this->assertNull($this->found($this->orders->getOrder($without))['payment_method']);
    }

    public function test_invoice_numbers_are_gapless_across_orders(): void
    {
        $first = $this->orders->markPaid(orderId: $this->pendingOrderId(), captureRef: 'CAP-A', payerEmail: null);
        $second = $this->orders->markPaid(orderId: $this->pendingOrderId(), captureRef: 'CAP-B', payerEmail: null);

        $this->assertSame($first + 1, $second);
    }
}
