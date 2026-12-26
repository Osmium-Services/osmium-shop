<?php

declare(strict_types=1);

namespace Osmium\Modules\Checkout\Models;

use Osmium\Core\Library\QueryHelpers;
use Osmium\Core\Models\Model;

abstract class CheckoutModel extends Model
{
    use QueryHelpers;

    protected ?string $sqlDir = __DIR__ . '/sql';
}
