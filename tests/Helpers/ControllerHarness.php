<?php

declare(strict_types=1);

namespace Tests\Helpers;

use Osmium\Core\Library\Cache;
use Osmium\Core\Library\IpAddress;
use Osmium\Core\Library\OsmiumPDO;
use Osmium\Core\Library\ResponseSentException;
use Osmium\Core\Library\StoreFinance;
use Osmium\Core\Library\PaymentProviders;

require_once \dirname(__DIR__, 4) . '/core/library/ResponseSentException.php';
require_once \dirname(__DIR__, 2) . '/models/StoreFinance.php';

/**
 * Runs a procedural controller file (the kind that uses $this->osmium and ends
 * in jsonSuccess()/jsonError()) against a real database and returns the JSON
 * it would have sent. $this->osmium is a stand-in with only what those
 * controllers touch; the real jsonSuccess()/jsonError() also throw
 * ResponseSentException, which is how the stand-in stops the controller.
 */
final class ControllerHarness
{
    /**
     * Every connection object a controller has run against, kept for the rest of the process. PDO rolls back
     * the shared persistent connection's open transaction when any object over it is freed, so letting an
     * earlier test's connection object go during a later test would silently end that test's transaction
     * and leave its rows behind.
     *
     * @var list<OsmiumPDO>
     */
    private static array $keepAlive = []; // @phpstan-ignore property.onlyWritten (holds each connection so it outlives the test)

    /**
     * @param array<string, mixed> $input JSON body the controller reads
     * @param array<string, mixed> $checkout The 'checkout' config block
     * @param array<string, mixed> $site The 'site' config block
     * @return array{ok: bool, body: array<string, mixed>, status: int}
     * @param array<string, mixed> $extraConfig
     */
    public static function run(
        string $controllerFile,
        array $input,
        OsmiumPDO $db,
        array $checkout = [],
        array $site = [],
        ?StoreFinance $finance = null,
        array $extraConfig = [],
    ): array {
        self::$keepAlive[] = $db;

        $osmium = new class (
            $input,
            $db,
            (object) ($extraConfig + ['checkout' => (object) $checkout, 'site' => (object) $site, 'shop' => (object) [], 'notifications' => (object) []]),
            $finance ?? new StoreFinance('GBP', '£', 'VAT', 20.0, 'GB'),
        ) {
            /** @var array{ok: bool, body: array<string, mixed>, status: int}|null */
            public ?array $response = null;
            public IpAddress $ipAddress;

            /**
             * @param array<string, mixed> $input
             */
            public function __construct(
                private array $input,
                public OsmiumPDO $dataSource,
                public object $config,
                StoreFinance $finance,
            ) {
                StoreFinance::useFor($this, $finance);
                $this->ipAddress = new IpAddress();
            }

            /**
             * @return array<string, mixed>
             */
            public function getJsonInput(): array
            {
                return $this->input;
            }

            /**
             * @param array<string, mixed> $result
             */
            public function jsonSuccess(array $result, int $code = 200): void
            {
                $this->response = ['ok' => true, 'body' => $result, 'status' => $code];
                throw new ResponseSentException();
            }

            /**
             * @param array<string, mixed> $extra
             */
            public function jsonError(string $message, int $code = 200, array $extra = []): void
            {
                $this->response = ['ok' => false, 'body' => ['success' => false, 'error' => $message] + $extra, 'status' => $code];
                throw new ResponseSentException();
            }

            public function imagePath(string $partialImagePath): string
            {
                return $partialImagePath;
            }
        };

        $host = new class ($osmium) {
            public function __construct(public object $osmium) {}

            public function run(string $file): void
            {
                include $file;
            }
        };

        try {
            $host->run($controllerFile);
        } catch (ResponseSentException) {
            // The controller answered
        }

        if ($osmium->response === null) throw new \LogicException('The controller finished without sending a response');

        return $osmium->response;
    }

    /**
     * Give the controller a PHP session with the given CSRF token. A session another test left started is
     * closed first, since its id cannot be changed while it is active. The visitor gets an address of their
     * own, so one test's attempts never count towards another's limit.
     *
     * @return array{id: string, data: array<string, mixed>} what endSession() needs to put things back
     */
    public static function beginSession(string $token): array
    {
        if (\session_status() === PHP_SESSION_ACTIVE) \session_write_close();

        /** @var array<string, mixed> $previousData */
        $previousData = $_SESSION ?? [];
        $state = ['id' => (string) \session_id(), 'data' => $previousData];
        \session_id('harness-' . \uniqid());
        $_SESSION = ['token' => $token];
        $_SERVER['REMOTE_ADDR'] = \implode('.', [10, \random_int(0, 255), \random_int(0, 255), \random_int(1, 254)]);

        return $state;
    }

    /**
     * @param array{id: string, data: array<string, mixed>} $state from beginSession()
     */
    public static function endSession(array $state): void
    {
        $_SESSION = $state['data'];
        unset($_SERVER['REMOTE_ADDR']);
        foreach (['shop-coupon', 'shop-order'] as $limit) (new Cache(namespace: "rate-limit-{$limit}"))->clear();
        \session_id($state['id']);
    }

    /**
     * Forget the provider list PaymentProviders::external() keeps for the rest of a request.
     * @param array<string, mixed> $providers
     */
    public static function resetProviderMemo(?array $providers = null): void
    {
        $memo = new \ReflectionProperty(PaymentProviders::class, 'externalMemo');
        $memo->setValue(null, $providers);
    }
}
