<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentGatewayInterface.php';
require_once __DIR__ . '/FlutterwaveGateway.php';

/**
 * Payment Gateway Factory (swappable via PAYMENT_PROVIDER env var).
 */
class PaymentGatewayFactory
{
    public static function create(?callable $httpTransport = null): PaymentGatewayInterface
    {
        $provider = strtolower(trim((string) (getenv('PAYMENT_PROVIDER') ?: 'flutterwave')));
        return match ($provider) {
            'flutterwave' => new FlutterwaveGateway($httpTransport),
            default => new FlutterwaveGateway($httpTransport),
        };
    }
}
