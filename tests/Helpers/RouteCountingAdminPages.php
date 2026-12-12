<?php

declare(strict_types=1);

namespace Tests\Helpers;

use Osmium\Modules\Admin\Services\AdminPages;

/**
 * AdminPages that counts routes-file regenerations instead of writing the real app/config/routes.php.
 */
class RouteCountingAdminPages extends AdminPages
{
    public int $routeRegenerations = 0;

    public function regenerateRoutesFile(): void
    {
        $this->routeRegenerations++;
    }
}
