<?php

declare(strict_types=1);

namespace Tests\Helpers;

/**
 * For tests that read a field straight off a lookup that returns null when nothing matches: the test fails with a
 * clear "not null" assertion if the row is missing, and the value comes back without the null.
 */
trait AssertsRowFound
{
    /**
     * @template T
     * @param T|null $value
     * @return T
     */
    protected function found(mixed $value): mixed
    {
        $this->assertNotNull($value);

        return $value;
    }
}
