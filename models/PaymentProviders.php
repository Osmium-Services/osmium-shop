<?php

declare(strict_types=1);

namespace Osmium\Core\Library;

use Osmium\Core\Models\ServiceModel;

/**
 * PaymentProviders
 *
 * A registry of which payment providers exist and which one is switched on.
 * Not a payment abstraction — deliberately: it holds no interface, no shared
 * lifecycle, no knowledge of how anybody takes money. It answers two config
 * questions only:
 *
 *   - which providers does this codebase actually implement?
 *   - which one has been chosen in admin?
 *
 * Defaults to `none` — an unset or unreadable config value must mean "take
 * no money", not "start taking payment through a module nobody has finished
 * wiring up".
 *
 * No provider is built in. Each is an installed service answering the
 * `payment.providers` hook (see ServiceHooks) — core never names one. Their
 * ids, labels and readiness arrive as the `$external` map, from external().
 */
class PaymentProviders
{
    public const NONE = 'none';

    /**
     * Providers built into this codebase, as value => label. Empty: every
     * provider comes from an installed service, added by all().
     */
    public const IMPLEMENTED = [];

    /**
     * Providers that are documented but not built, shown in admin as unavailable.
     */
    public const PLANNED = [];

    /**
     * Payment types a provider may declare it accepts, as id => label. Themes map the ids to
     * their own badges; anything outside this list is dropped from a descriptor.
     */
    public const METHODS = [
        'visa' => 'Visa',
        'mastercard' => 'Mastercard',
        'amex' => 'American Express',
        'paypal' => 'PayPal',
        'apple-pay' => 'Apple Pay',
        'google-pay' => 'Google Pay',
    ];

    /** @var array<string, array{id: string, label: string, ready: bool, frontend: array<string, mixed>, settingsRoute: ?string}>|null per-request memo of external() */
    private static ?array $externalMemo = null;

    /**
     * Payment providers supplied by installed services.
     *
     * Each `payment.providers` handler returns one descriptor:
     *   id (string), label (string), ready (bool: switched on and usable),
     *   frontend (array: whatever the checkout page needs, e.g. a publishable
     *   key), methods (string[] of METHODS ids the site accepts through it; omit when unknown), settingsRoute (?string: admin path of its settings page), and optionally
     *   logo (site-relative /assets/ path) and paymentUrl (['test' => ?string, 'live' => ?string]:
     *   https dashboard link templates using {order_ref} / {capture_ref}).
     * Best-effort: a broken handler is skipped and its provider is simply
     * absent, which fails safe to "no payment provider".
     *
     * @return array<string, array{id: string, label: string, ready: bool, frontend: array<string, mixed>, settingsRoute: ?string}> keyed by id
     */
    public static function external(object $osmium): array
    {
        if (self::$externalMemo !== null) return self::$externalMemo;

        $hooks = new ServiceHooks(new ServiceLoader(new ServiceModel($osmium->dataSource))); // @phpstan-ignore property.notFound (the object is a framework or test double, typed object on purpose)
        $descriptors = $hooks->collect('payment.providers', ['osmium' => $osmium]);

        self::$externalMemo = self::fromDescriptors($descriptors);

        return self::$externalMemo;
    }

    /**
     * Services that take payment on their own hosted page (e.g. a hosted cart), so
     * the site has no checkout of its own to choose a provider for.
     *
     * Each `payment.hosted` handler returns {label: string, settingsRoute: ?string}.
     * Best-effort, like external(): a broken handler is skipped.
     *
     * @return array<int, array{label: string, settingsRoute: ?string}>
     */
    public static function hosted(object $osmium): array
    {
        $hooks = new ServiceHooks(new ServiceLoader(new ServiceModel($osmium->dataSource))); // @phpstan-ignore property.notFound (the object is a framework or test double, typed object on purpose)

        $hosted = [];
        foreach ($hooks->collect('payment.hosted', ['osmium' => $osmium]) as $descriptor) {
            $label = (string)($descriptor['label'] ?? '');
            if ($label === '') continue;

            $hosted[] = ['label' => $label, 'settingsRoute' => $descriptor['settingsRoute'] ?? null];
        }

        return $hosted;
    }

    /**
     * Turn the descriptors the payment.providers handlers returned into the
     * providers map, dropping any with an unusable id.
     *
     * @param array<int, array<string, mixed>> $descriptors One entry per handler
     * @return array<string, array{id: string, label: string, ready: bool, frontend: array<string, mixed>, settingsRoute: ?string}> keyed by id
     */
    public static function fromDescriptors(array $descriptors): array
    {
        $providers = [];
        foreach ($descriptors as $descriptor) {
            $id = (string)($descriptor['id'] ?? '');
            $usable = $id !== '' && $id !== self::NONE && !\array_key_exists($id, self::IMPLEMENTED); // @phpstan-ignore function.impossibleType (IMPLEMENTED is empty in this build; kept for providers declared there)
            if (!$usable) {
                \error_log("Ignoring payment provider descriptor with unusable id '{$id}'");
                continue;
            }

            $providers[$id] = [
                'id' => $id,
                'label' => (string)($descriptor['label'] ?? \ucfirst($id)),
                'ready' => (bool)($descriptor['ready'] ?? false),
                'frontend' => (array)($descriptor['frontend'] ?? []),
                'settingsRoute' => $descriptor['settingsRoute'] ?? null,
                'logo' => self::cleanLogo($descriptor['logo'] ?? null),
                'paymentUrl' => self::cleanPaymentUrl($descriptor['paymentUrl'] ?? null),
                'methods' => self::cleanMethods($descriptor['methods'] ?? null),
            ];
        }

        return $providers;
    }

    /**
     * The payment types a provider declares, limited to METHODS and de-duplicated, or null when it
     * declares none (so a theme can tell "unknown" from "accepts nothing").
     *
     * @return string[]|null
     */
    private static function cleanMethods(mixed $methods): ?array
    {
        if (!\is_array($methods)) return null;

        $known = \array_filter($methods, static fn($id) => \is_string($id) && \array_key_exists($id, self::METHODS));

        return \array_values(\array_unique($known));
    }

    /**
     * The payment types the selected provider accepts, or null when no provider is selected or it
     * declares none.
     *
     * @param array<string, array<string, mixed>> $external From external()
     * @return string[]|null
     */
    public static function methods(string $provider, array $external): ?array
    {
        return $external[$provider]['methods'] ?? null;
    }

    /**
     * A provider's logo as a site-relative asset path, or null. Anything that is
     * not under /assets/ is dropped, so a descriptor cannot point admin at an
     * off-site or script URL.
     */
    private static function cleanLogo(mixed $logo): ?string
    {
        $isAssetPath = \is_string($logo) && \str_starts_with($logo, '/assets/') && !\str_contains($logo, '..');

        return $isAssetPath ? $logo : null;
    }

    /**
     * A provider's dashboard link templates as ['test' => ?string, 'live' => ?string], or null.
     * Only https URLs are kept, and the only placeholders are {order_ref} (the provider's
     * order or intent id) and {capture_ref} (the provider's payment or charge id).
     *
     * @return array{test: ?string, live: ?string}|null
     */
    private static function cleanPaymentUrl(mixed $templates): ?array
    {
        if (!\is_array($templates)) return null;

        $clean = [];
        foreach (['test', 'live'] as $mode) {
            $template = $templates[$mode] ?? null;
            $usable = \is_string($template) && \str_starts_with($template, 'https://');
            $clean[$mode] = $usable ? $template : null;
        }

        return $clean['test'] === null && $clean['live'] === null ? null : $clean;
    }

    /**
     * Link to an order's payment in the provider's own dashboard, or null when the provider
     * is not installed, ships no template for the order's mode, or the order has no reference yet.
     *
     * @param array<string, array<string, mixed>> $external From external()
     */
    public static function paymentUrl(string $provider, array $external, bool $isTest, ?string $orderRef, ?string $captureRef): ?string
    {
        $templates = $external[$provider]['paymentUrl'] ?? null;
        $template = $templates[$isTest ? 'test' : 'live'] ?? null;
        if ($template === null) return null;

        $needsOrderRef = \str_contains($template, '{order_ref}');
        $needsCaptureRef = \str_contains($template, '{capture_ref}');
        $missingRef = ($needsOrderRef && ($orderRef === null || $orderRef === ''))
            || ($needsCaptureRef && ($captureRef === null || $captureRef === ''));
        if ($missingRef) return null;

        return \str_replace(
            ['{order_ref}', '{capture_ref}'],
            [\rawurlencode((string)$orderRef), \rawurlencode((string)$captureRef)],
            $template,
        );
    }

    /**
     * The logo of an installed provider, for showing next to its orders.
     * Null when the provider is not installed or ships none.
     *
     * @param array<string, array<string, mixed>> $external From external()
     */
    public static function logo(string $provider, array $external = []): ?string
    {
        return $external[$provider]['logo'] ?? null;
    }

    /**
     * Every provider that can be chosen in admin, as value => label.
     *
     * @param array<string, array<string, mixed>> $external From external()
     * @return array<string, string>
     */
    public static function all(array $external = []): array
    {
        $labels = self::IMPLEMENTED;
        foreach ($external as $id => $descriptor) {
            $labels[$id] = $descriptor['label'];
        }

        return $labels;
    }

    /**
     * The provider chosen in admin.
     *
     * Falls back to `none`, which is always a safe, working state — the
     * in-house checkout simply takes no money until a provider is chosen and
     * configured. That includes a chosen service provider whose service has
     * since been uninstalled or disabled.
     *
     * @param object|array<string, mixed> $checkoutConfig The 'checkout' block from checkout.json.php
     * @param array<string, array<string, mixed>> $external From external()
     */
    public static function configured(object|array $checkoutConfig, array $external = []): string
    {
        $config = (array)$checkoutConfig;
        $chosen = (string)($config['paymentProvider'] ?? self::NONE);

        $isImplemented = \array_key_exists(key: $chosen, array: self::all($external));
        if (!$isImplemented) {
            if ($chosen !== self::NONE) {
                \error_log("Checkout config names payment provider '{$chosen}', which is not implemented — falling back to no payment provider");
            }
            return self::NONE;
        }

        return $chosen;
    }

    /**
     * Does choosing this provider switch on discounts? Every working provider
     * prices from the same server-side totals, so all do; `none` takes no money.
     */
    public static function supportsDiscounts(string $provider): bool
    {
        return $provider !== self::NONE;
    }

    /**
     * Is this a provider we can take money with?
     *
     * @param array<string, array<string, mixed>> $external From external()
     */
    public static function isImplemented(string $provider, array $external = []): bool
    {
        return \array_key_exists(key: $provider, array: self::all($external));
    }

    /**
     * Human label for a provider value, for admin and order screens.
     *
     * @param array<string, array<string, mixed>> $external From external()
     */
    public static function label(string $provider, array $external = []): string
    {
        return self::all($external)[$provider] ?? self::PLANNED[$provider] ?? \ucfirst($provider); // @phpstan-ignore nullCoalesce.offset (PLANNED is empty in this build)
    }
}
