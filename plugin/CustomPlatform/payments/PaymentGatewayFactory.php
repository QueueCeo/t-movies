<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentGatewayInterface.php';
require_once __DIR__ . '/MullaGateway.php';
require_once __DIR__ . '/FlutterwaveGateway.php';

/**
 * Payment Gateway Factory (swappable via PAYMENT_PROVIDER env var).
 * Default primary provider: mulla (MTN MoMo Rwanda & Airtel Money Rwanda).
 * Optional fallback provider: flutterwave.
 */
class PaymentGatewayFactory
{
    public static function activeProviderCode(): string
    {
        $provider = strtolower(trim((string) (getenv('PAYMENT_PROVIDER') ?: 'mulla')));
        return in_array($provider, ['mulla', 'flutterwave'], true) ? $provider : 'mulla';
    }

    public static function create(?callable $httpTransport = null, ?string $forceProvider = null): PaymentGatewayInterface
    {
        $provider = $forceProvider !== null
            ? strtolower(trim($forceProvider))
            : self::activeProviderCode();
        return match ($provider) {
            'flutterwave' => new FlutterwaveGateway($httpTransport),
            default => new MullaGateway($httpTransport),
        };
    }
}
