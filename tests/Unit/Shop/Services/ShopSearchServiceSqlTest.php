<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Shop\Services;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Osmium\Modules\Shop\Services\ShopSearchService;

/**
 * Tests for ShopSearchService SQL fragment building methods
 * Phase 10 - Private SQL builder methods
 */
final class ShopSearchServiceSqlTest extends TestCase
{
    /** @var ReflectionClass<ShopSearchService> */
    private ReflectionClass $reflection;

    protected function setUp(): void
    {
        $this->reflection = new ReflectionClass(ShopSearchService::class);
    }

    /**
     * @param array<int, mixed> $args
     */
    private function callMethod(string $method, array $args): mixed
    {
        $instance = $this->reflection->newInstanceWithoutConstructor();
        $m = $this->reflection->getMethod($method);
        return $m->invokeArgs($instance, $args);
    }

    // ============================================================
    // buildRelevanceExpressions() tests (3 tests)
    // ============================================================

    public function test_buildRelevanceExpressions_generates_case_when_for_all_score_types(): void
    {
        $scores = ['exact' => 100, 'starts' => 50, 'word' => 30, 'contains' => 10];
        $result = $this->callMethod(
            method: 'buildRelevanceExpressions',
            args: ['P.model_name', $scores, 1.0, 5]
        );

        $this->assertCount(4, $result);
        $this->assertStringContainsString('P.model_name = :exact5', $result[0]);
        $this->assertStringContainsString('THEN 100', $result[0]);
        $this->assertStringContainsString('P.model_name LIKE :starts5', $result[1]);
        $this->assertStringContainsString('THEN 50', $result[1]);
        $this->assertStringContainsString('P.model_name LIKE :word5', $result[2]);
        $this->assertStringContainsString('THEN 30', $result[2]);
        $this->assertStringContainsString('P.model_name LIKE :search5', $result[3]);
        $this->assertStringContainsString('THEN 10', $result[3]);
    }

    public function test_buildRelevanceExpressions_applies_multiplier_for_synonyms(): void
    {
        $scores = ['exact' => 100, 'starts' => 50, 'word' => 30, 'contains' => 10];
        $result = $this->callMethod(
            method: 'buildRelevanceExpressions',
            args: ['P.model_name', $scores, 0.5, 0]
        );

        $this->assertStringContainsString('THEN 50', $result[0]);
        $this->assertStringContainsString('THEN 25', $result[1]);
        $this->assertStringContainsString('THEN 15', $result[2]);
        $this->assertStringContainsString('THEN 5', $result[3]);
    }

    public function test_buildRelevanceExpressions_skips_zero_scored_fields(): void
    {
        $scores = ['exact' => 0, 'starts' => 0, 'word' => 15, 'contains' => 3];
        $result = $this->callMethod(
            method: 'buildRelevanceExpressions',
            args: ['P.features', $scores, 1.0, 0]
        );

        $this->assertCount(2, $result);
        $this->assertStringContainsString('P.features LIKE :word0', $result[0]);
        $this->assertStringContainsString('THEN 15', $result[0]);
        $this->assertStringContainsString('P.features LIKE :search0', $result[1]);
        $this->assertStringContainsString('THEN 3', $result[1]);
    }

    // ============================================================
    // buildWordQueryParts() tests (3 tests)
    // ============================================================

    public function test_buildWordQueryParts_generates_where_parts_for_all_search_fields(): void
    {
        $result = $this->callMethod(
            method: 'buildWordQueryParts',
            args: ['solar', true, 0]
        );

        $whereParts = $result['where'];
        $this->assertCount(6, $whereParts);
        $this->assertContains('PB.name LIKE :search0', $whereParts);
        $this->assertContains('P.model_name LIKE :search0', $whereParts);
        $this->assertContains('P.reference LIKE :search0', $whereParts);
        $this->assertContains('P.barcode LIKE :search0', $whereParts);
        $this->assertContains('P.features LIKE :search0', $whereParts);
        $this->assertContains('P.descr LIKE :search0', $whereParts);
    }

    public function test_buildWordQueryParts_creates_four_binding_types_per_word(): void
    {
        $result = $this->callMethod(
            method: 'buildWordQueryParts',
            args: ['panel', true, 3]
        );

        $bindings = $result['bindings'];
        $this->assertCount(4, $bindings);
        $this->assertSame('panel', $bindings[':exact3']);
        $this->assertSame('panel%', $bindings[':starts3']);
        $this->assertSame('% panel%', $bindings[':word3']);
        $this->assertSame('%panel%', $bindings[':search3']);
    }

    public function test_buildWordQueryParts_synonym_uses_half_multiplier(): void
    {
        $result = $this->callMethod(
            method: 'buildWordQueryParts',
            args: ['pv', false, 0]
        );

        $relevanceParts = $result['relevance'];
        $firstExpression = $relevanceParts[0];
        $this->assertStringContainsString('THEN 50', $firstExpression);
    }

    // ============================================================
    // buildImagePath() tests (3 tests)
    // ============================================================

    public function test_buildImagePath_lowercases_and_replaces_spaces(): void
    {
        $result = $this->callMethod(
            method: 'buildImagePath',
            args: ['Tesla Power', 'Model X']
        );

        $expected = '/shop/tesla-power/model-x/thumb/tesla-power-model-x';
        $this->assertSame($expected, $result);
    }

    public function test_buildImagePath_matches_the_product_page_slug(): void
    {
        $result = $this->callMethod(
            method: 'buildImagePath',
            args: ['Renogy', 'RNG-100D.30 (TEST)']
        );

        $expected = '/shop/renogy/rng-100d-30-test/thumb/renogy-rng-100d-30-test';
        $this->assertSame($expected, $result);
    }

    public function test_buildImagePath_trims_whitespace(): void
    {
        $result = $this->callMethod(
            method: 'buildImagePath',
            args: ['  Tesla  ', '  Model S  ']
        );

        $expected = '/shop/tesla/model-s/thumb/tesla-model-s';
        $this->assertSame($expected, $result);
    }

    // ============================================================
    // formatPrice() tests (3 tests)
    // ============================================================

    public function test_formatPrice_applies_tax_rate(): void
    {
        $result = $this->callMethod(
            method: 'formatPrice',
            args: [100.00, 1.2]
        );

        $this->assertSame('120.00', $result);
    }

    public function test_formatPrice_uses_dot_separator(): void
    {
        $result = $this->callMethod(
            method: 'formatPrice',
            args: [1234.56, 1.2]
        );

        $this->assertSame('1481.47', $result);
        $this->assertStringNotContainsString(',', $result);
    }

    public function test_formatPrice_handles_zero_price(): void
    {
        $result = $this->callMethod(
            method: 'formatPrice',
            args: [0.0, 1.2]
        );

        $this->assertSame('0.00', $result);
    }
}
