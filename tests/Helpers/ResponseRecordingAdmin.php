<?php

declare(strict_types=1);

namespace Tests\Helpers;

use Osmium\Modules\Admin\Services\OsmiumAdmin;

/**
 * Base for the admin stand-ins the controller tests build: it records the JSON response a controller sent and
 * holds the JSON input it is to read, so the tests can reach both with real types.
 */
abstract class ResponseRecordingAdmin extends OsmiumAdmin
{
    /** @var array{ok: bool, body: array<string, mixed>, error: string}|null */
    public ?array $response = null;

    /** @var array<string, mixed> */
    public array $input = [];
}
