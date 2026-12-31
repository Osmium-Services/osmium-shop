<?php

declare(strict_types=1);

namespace Osmium\Modules\Checkout\Services;

use Osmium\Modules\Checkout\Models\CheckoutBasket;

require_once __DIR__ . '/CheckoutKitParts.php';
require_once __DIR__ . '/CheckoutGuards.php';

/**
 * CheckoutBasketService
 *
 * The shop's own basket. Prices, option premiums and option labels all come
 * from the product tables; the browser only sends ids and a quantity.
 */
class CheckoutBasketService
{
    private const CHOOSE_AGAIN = 'The options for this product have changed. Please reload the page and choose your options again.';

    public function __construct(private CheckoutBasket $basket) {}

    /** The session's basket, or null when it has none: looking must never write one. */
    public function findBasketId(string $sessionId): ?int
    {
        $existing = $this->findActiveBasket($sessionId);

        return $existing ? (int)$existing['id'] : null;
    }

    public function getOrCreateBasket(string $sessionId): int
    {
        return $this->findBasketId($sessionId) ?? $this->basket->create($sessionId);
    }

    /**
     * @param array<int> $optionValueIds Selected productoptionvalues.id rows —
     *        premiums are looked up and added server-side, never trusted from
     *        the client, so a tampered premium can't undercharge an order.
     * @throws ShopOrderException When the product does not exist or is deleted
     * @return int The basket item id
     */
    public function addLine(int $basketId, int $productId, int $quantity, array $optionValueIds = []): int
    {
        $product = $this->loadProduct($productId);
        if ($product === null) throw new ShopOrderException('That product is no longer available.');

        $optionValueIds = \array_values(\array_unique($optionValueIds));
        $tooManyOptions = $optionValueIds !== [] && \count($optionValueIds) > \count($this->basket->getOptionTypesForProduct($productId)); // One choice per type, and each id below is a query
        if ($tooManyOptions) throw new ShopOrderException(self::CHOOSE_AGAIN);

        $optionValues = \array_filter(\array_map(
            fn(int $id): ?array => $this->basket->getOptionValueForProduct($id, $productId), // Only this product's own options: another product's discount option cannot be borrowed
            $optionValueIds,
        ));

        $typeIds = \array_map(fn(array $v): int => (int)$v['option_type_id'], $optionValues);
        $twoOfOneType = \count($typeIds) !== \count(\array_unique($typeIds));
        if ($twoOfOneType) throw new ShopOrderException('Please choose only one option of each type.');

        \usort($optionValues, fn(array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']); // Same options in any pick order must give the same label and the same line
        $chosenIds = \array_map(fn(array $v): int => (int)$v['id'], $optionValues);

        $hiddenOption = $chosenIds && !(new CheckoutKitParts($this->basket))->allOffered(productId: $productId, typeIds: $typeIds, chosenIds: $chosenIds); // The page hides it, so its price must not apply
        if ($hiddenOption) throw new ShopOrderException(self::CHOOSE_AGAIN);

        $pricing = $this->pricing($product, $optionValues);
        // Reference code included alongside the label — dispatch picks the
        // physical item from this, not the customer-facing description alone.
        $optionDescriptions = \array_map(function (array $v): string {
            $ref = (string)($v['option_reference'] ?? '');
            $refSuffix = $ref !== '' ? " ({$ref})" : '';
            return $v['option_descr'] . $refSuffix;
        }, $optionValues);

        $productOptionsLabel = \implode(', ', $optionDescriptions); // Only from the options found above, never from the browser: staff trust it
        $productOptionsLabel = $productOptionsLabel === '' ? null : $productOptionsLabel; // A blank label and no label are the same plain line

        // The same product with a different option is a different line: merging would price the new unit at the old line's price.
        $optionValueIdsKey = $chosenIds ? \implode(',', $chosenIds) : null;

        $existing = $this->findExistingItem(basketId: $basketId, productId: $productId, productOptions: $productOptionsLabel, optionValueIds: $optionValueIdsKey);

        $this->askGuards(action: 'add', basketId: $basketId, productId: $productId, optionValueIds: $optionValueIdsKey, quantity: $quantity + (int)($existing['quantity'] ?? 0), excludeItemId: $existing ? (int)$existing['id'] : null);

        if ($existing) {
            $newQuantity = (int)$existing['quantity'] + $quantity;
            $this->setQuantity(itemId: (int)$existing['id'], quantity: $newQuantity);
            $this->touchBasket($basketId);
            return (int)$existing['id'];
        }

        $itemId = $this->basket->insertItem([
            ':basket_id' => $basketId,
            ':product_id' => $productId,
            ':product_ref' => (string)($product['reference'] ?? ''),
            ':product_title' => (string)$product['model_name'],
            ':product_options' => $productOptionsLabel,
            ':option_value_ids' => $optionValueIdsKey,
            ':quantity' => $quantity,
            ':unit_price_exc_tax' => $pricing['unit_price_exc_tax'],
            ':weight' => $pricing['weight'],
        ]);

        $this->touchBasket($basketId);

        return $itemId;
    }

    /** Whether the product can still be bought: it exists, is not deleted and its status is marked available. */
    public function isPurchasable(int $productId): bool
    {
        return $this->loadProduct($productId) !== null;
    }

    public function updateQuantity(int $basketId, int $itemId, int $quantity): bool
    {
        $quantityInvalid = $quantity < 1;
        if ($quantityInvalid) return $this->removeLine(basketId: $basketId, itemId: $itemId);

        $this->guardQuantityIncrease(basketId: $basketId, itemId: $itemId, quantity: $quantity);

        $updated = $this->basket->updateItemQuantity($basketId, $itemId, $quantity);
        if ($updated) $this->touchBasket($basketId);

        return $updated;
    }

    public function removeLine(int $basketId, int $itemId): bool
    {
        $removed = $this->basket->deleteItem($basketId, $itemId);
        if ($removed) $this->touchBasket($basketId);

        return $removed;
    }

    /**
     * The basket as the customer is about to see it: every line at today's price, which is kept as the price shown.
     * Checkout reads getStoredLines() instead, so it can refuse a price that changed after this was displayed.
     *
     * @return array{lines: array<int, array<string, mixed>>}
     */
    public function getLines(int $basketId): array
    {
        $lines = \array_map(
            fn(array $line): array => $this->withCurrentPrice($basketId, $line),
            $this->getStoredLines($basketId),
        );

        return ['lines' => $lines];
    }

    /**
     * The basket at the prices the customer was last shown.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getStoredLines(int $basketId): array
    {
        $rows = $this->basket->getItems($basketId);

        return \array_map(callback: function (array $row): array {
            $row['option_signature'] = (string)($row['product_options'] ?? '');
            $row['unit_price_exc_tax'] = (float)$row['unit_price_exc_tax']; // PDO returns DECIMAL columns as strings; downstream consumers require float
            $row['weight'] = (float)$row['weight'];
            return $row;
        }, array: $rows);
    }

    /**
     * What a basket line costs and weighs today, or null when its product or one of its options is no longer sold.
     *
     * @param array<string, mixed> $line
     * @return array{unit_price_exc_tax: float, weight: float}|null
     */
    public function currentPricing(array $line): ?array
    {
        $productId = (int)$line['product_id'];
        $product = $this->loadProduct($productId);
        if ($product === null) return null;

        $optionValues = [];
        foreach ($this->optionIds($line['option_value_ids']) as $id) {
            $value = $this->basket->getOptionValueForProduct($id, $productId);
            if ($value === null) return null;
            $optionValues[] = $value;
        }

        return $this->pricing($product, $optionValues);
    }

    /**
     * Whether a stored line's price differs from today's. False when it cannot be priced: see currentPricing().
     *
     * @param array<string, mixed> $line
     */
    public function priceHasChanged(array $line): bool
    {
        $current = $this->currentPricing($line);

        return $current !== null && $this->pricesDiffer($current['unit_price_exc_tax'], (float)$line['unit_price_exc_tax']);
    }

    /**
     * Total item quantity for a session's active basket, without creating
     * one — for read-only display (the header cart icon) on pages that
     * shouldn't spawn an empty basket row just by being visited.
     */
    public function countItems(string $sessionId): int
    {
        return $this->basket->countItems($sessionId);
    }

    /**
     * Every line in a basket with the products it takes stock from, for services
     * that need to total demand across lines.
     *
     * @return array<int, array{id: int, product_id: int, quantity: int, option_value_ids: ?string, parts: array<int, array<string, mixed>>}>
     */
    public function getLinesWithParts(int $basketId): array
    {
        return \array_map(fn(array $line): array => [
            'id' => (int)$line['id'],
            'product_id' => (int)$line['product_id'],
            'quantity' => (int)$line['quantity'],
            'option_value_ids' => $line['option_value_ids'],
            'parts' => $this->partsForLine((int)$line['product_id'], $line['option_value_ids']),
        ], $this->getStoredLines($basketId));
    }

    /**
     * The products a basket line takes stock from, resolved from the option
     * IDs kept on the line.
     *
     * @return array<int, array{product_id: int, option_value_id: ?int, quantity: int}>
     */
    public function partsForLine(int $productId, ?string $optionValueIds): array
    {
        return (new CheckoutKitParts($this->basket))->resolve($productId, $this->optionIds($optionValueIds));
    }

    public function markConverted(string $sessionId): bool
    {
        return $this->basket->markConverted($sessionId);
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function withCurrentPrice(int $basketId, array $line): array
    {
        $current = $this->currentPricing($line);
        if ($current === null) return $line; // Checkout refuses it, and says why

        $sameWeight = \abs($current['weight'] - $line['weight']) < 1; // Grams, in a FLOAT column that does not give back exactly what it was given
        $unchanged = $sameWeight && !$this->pricesDiffer($current['unit_price_exc_tax'], $line['unit_price_exc_tax']);
        if ($unchanged) return $line;

        $this->basket->updateItemPrice(basketId: $basketId, itemId: (int)$line['id'], unitPriceExcTax: $current['unit_price_exc_tax'], weight: $current['weight']);

        return $current + $line;
    }

    /**
     * One unit of a product with its chosen options, to the three decimals the basket table keeps.
     *
     * @param array<string, mixed> $product
     * @param array<int, array<string, mixed>> $optionValues
     * @return array{unit_price_exc_tax: float, weight: float}
     */
    private function pricing(array $product, array $optionValues): array
    {
        $price = (float)$product['price_exc_tax'] + \array_sum(\array_map(fn(array $v): float => (float)$v['option_premium'], $optionValues));
        $weight = (float)$product['packed_weight'] + \array_sum(\array_map(fn(array $v): float => (float)$v['option_packed_weight'], $optionValues));

        return [
            'unit_price_exc_tax' => \round(num: \max(0.0, $price), precision: 3), // Never below nothing, whatever the premiums add up to
            'weight' => $weight,
        ];
    }

    private function pricesDiffer(float $a, float $b): bool
    {
        return \abs($a - $b) >= 0.0005; // Half of the last decimal kept
    }

    /** @return array<int> */
    private function optionIds(?string $optionValueIds): array
    {
        return $optionValueIds === null || $optionValueIds === '' ? [] : \array_map('intval', \explode(',', $optionValueIds));
    }

    /**
     * Ask installed services whether this basket change is allowed. They refuse
     * by throwing a ShopOrderException.
     */
    private function askGuards(string $action, int $basketId, int $productId, ?string $optionValueIds, int $quantity, ?int $excludeItemId): void
    {
        $otherLines = \array_values(\array_filter(
            $this->getLinesWithParts($basketId),
            fn(array $line): bool => $line['id'] !== $excludeItemId,
        ));

        (new CheckoutGuards($this->basket->database))->check('basket.line.check', [
            'action' => $action,
            'basketId' => $basketId,
            'productId' => $productId,
            'quantity' => $quantity,
            'optionValueIds' => $this->optionIds($optionValueIds),
            'parts' => $this->partsForLine($productId, $optionValueIds),
            'otherLines' => $otherLines,
        ]);
    }

    /** Lowering a quantity is always allowed: a customer must be able to shrink an over-stocked basket. */
    private function guardQuantityIncrease(int $basketId, int $itemId, int $quantity): void
    {
        $line = null;
        foreach ($this->getStoredLines($basketId) as $candidate) {
            if ((int)$candidate['id'] === $itemId) $line = $candidate;
        }

        $lineMissing = $line === null;
        if ($lineMissing) return;

        $isIncrease = $quantity > (int)$line['quantity'];
        if (!$isIncrease) return;

        $this->askGuards(action: 'update', basketId: $basketId, productId: (int)$line['product_id'], optionValueIds: $line['option_value_ids'], quantity: $quantity, excludeItemId: $itemId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findActiveBasket(string $sessionId): ?array
    {
        return $this->basket->findActive($sessionId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findExistingItem(int $basketId, int $productId, ?string $productOptions, ?string $optionValueIds): ?array
    {
        return $this->basket->findExistingItem($basketId, $productId, $productOptions, $optionValueIds);
    }

    private function setQuantity(int $itemId, int $quantity): void
    {
        $this->basket->incrementItemQuantity($itemId, $quantity);
    }

    private function touchBasket(int $basketId): void
    {
        $this->basket->touch($basketId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadProduct(int $productId): ?array
    {
        return $this->basket->getProductForBasket($productId);
    }
}
