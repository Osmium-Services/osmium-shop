<?php

declare(strict_types=1);

namespace Tests\Integration\Admin;

use Osmium\Core\Library\Autoload;
use Osmium\Core\Library\McpToolException;
use Osmium\Modules\Admin\Services\ProductMcp;
use Tests\Helpers\ShopDatabaseTestCase;

require_once 'app/services/osmium-shop/models/ProductMcp.php';

/**
 * product_price_set (offered to Ask Osmium only) run for real: only the price changes, the history records who and what,
 * and every refusal leaves the product as it was.
 */
class ProductPriceSetTest extends ShopDatabaseTestCase
{
    private static bool $autoloadRegistered = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$autoloadRegistered) {
            (new Autoload('app/config'))->register();
            self::$autoloadRegistered = true;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        return $this->db->prepare(sql: "SELECT * FROM {$this->db->tablePrefix()}products WHERE id = :id", bindings: [':id' => $id])->single() ?: [];
    }

    private function nameOf(int $id): string
    {
        $prefix = $this->db->tablePrefix();

        return \trim((string) ($this->db->prepare(
            sql: "SELECT CONCAT(COALESCE(b.name, ''), ' ', p.model_name) AS n FROM {$prefix}products p LEFT JOIN {$prefix}productbrands b ON b.id = p.brand_id WHERE p.id = :id",
            bindings: [':id' => $id],
        )->single() ?: [])['n']);
    }

    /**
     * @return array<string, mixed>
     */
    private function set(int $id, mixed $price, int $userId = 7, ?string $name = null): array
    {
        $osmium = (object) ['config' => (object) ['site' => (object) ['urlTrailingSlash' => false]]];
        $arguments = ['id' => $id, 'expected_name' => $name ?? $this->nameOf($id), 'price_exc_tax' => $price];
        $call = ['dataSource' => $this->db, 'osmium' => $osmium, 'arguments' => $arguments, 'actor' => 'Tester via Ask Osmium', 'userId' => $userId];

        return QuietPriceMcp::setPrice($call);
    }

    private function refused(callable $attempt, string $messagePart): void
    {
        try {
            $attempt();
        } catch (McpToolException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage());

            return;
        }
        $this->fail('Expected a refusal');
    }

    public function test_only_the_price_changes_and_the_history_records_it(): void
    {
        $id = $this->createTestProduct(['price_exc_tax' => 100.00, 'rrp_exc_tax' => 150.00]);
        $before = $this->row($id);

        $result = $this->set($id, 249.17);
        $after = $this->row($id);

        $this->assertSame(249.17, $result['price_exc_tax']);
        $this->assertSame(100.0, $result['was']);
        $this->assertEqualsWithDelta(249.17, (float) $after['price_exc_tax'], 0.001);
        foreach (['model_name', 'rrp_exc_tax', 'descr', 'brand_id', 'status_id', 'packed_weight'] as $column) {
            $this->assertSame($before[$column], $after[$column], $column);
        }
        $history = $this->db->prepare(
            sql: "SELECT * FROM {$this->db->tablePrefix()}product_price_history WHERE product_id = :id",
            bindings: [':id' => $id],
        )->single() ?: [];
        $this->assertEqualsWithDelta(100.0, (float) $history['price_exc_tax_old'], 0.001);
        $this->assertEqualsWithDelta(249.17, (float) $history['price_exc_tax_new'], 0.001);
        $this->assertSame(7, (int) $history['changed_by']);
        $this->assertSame('manual', $history['change_source']);
    }

    public function test_a_whole_number_of_pounds_is_accepted(): void
    {
        $id = $this->createTestProduct(['price_exc_tax' => 100.00]);

        $this->set($id, 299);

        $this->assertEqualsWithDelta(299.0, (float) $this->row($id)['price_exc_tax'], 0.001);
    }

    public function test_refusals_leave_the_product_alone(): void
    {
        $id = $this->createTestProduct(['price_exc_tax' => 100.00]);

        $this->refused(fn() => $this->set($id, 120, name: 'Not the name'), 'does not match');
        $this->refused(fn() => $this->set($id, 120, userId: 0), 'signed-in admin');
        $this->refused(fn() => $this->set($id, 0), 'above zero');
        $this->refused(fn() => $this->set($id, -5), 'above zero');
        $this->refused(fn() => $this->set($id, 100001), 'no more than');
        $this->refused(fn() => $this->set($id, '120'), 'number of pounds');
        $this->refused(fn() => $this->set($id, 100.0), 'already');

        $this->assertEqualsWithDelta(100.0, (float) $this->row($id)['price_exc_tax'], 0.001);
    }

    public function test_the_tool_is_ask_only_and_a_destructive_write(): void
    {
        $names = \array_column(ProductMcp::tools([]), 'name');
        $ask = ProductMcp::askTools([]);

        $this->assertNotContains('product_price_set', $names);
        $this->assertSame('product_price_set', $ask[0]['name']);
        $this->assertTrue($ask[0]['write']);
        $this->assertTrue($ask[0]['destructive']);
    }
}

/** ProductMcp without the product.saved notice, which needs the whole site loaded. */
class QuietPriceMcp extends ProductMcp
{
    protected static function notifyServices(array $call, int $productId): bool
    {
        return false;
    }
}
