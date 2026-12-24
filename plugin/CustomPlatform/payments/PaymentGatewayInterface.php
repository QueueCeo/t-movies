<?php
declare(strict_types=1);

/**
 * Swappable Payment Gateway Adapter Interface.
 *
 * Allows switching between Flutterwave, Paypack, pawaPay, or direct MTN/Airtel
 * adapters via PAYMENT_PROVIDER env var without modifying subscribe.php or DB logic.
 */
interface PaymentGatewayInterface
{
    public function getProviderCode(): string;

    public function getDisplayName(): string;

    public function isConfigured(): bool;

    /**
     * Initiates a hosted checkout session using strictly server-determined plan amounts & currency.
     *
     * @param array{tx_ref:string,expected_amount:int,currency:string,plan_code:string} $order
     * @param array{id:int,email:string,name:string,phone?:string} $user
     * @param array{code:string,name:string,price:int,currency:string,duration_days:int,max_devices:int} $plan
     * @return array{ok:bool,checkout_url?:string,error?:string}
     */
    public function createCheckoutSession(array $order, array $user, array $plan, string $redirectUrl): array;

    /**
     * Performs server-to-server transaction verification against the payment gateway.
     *
     * @return array{ok:bool,verified:bool,status:string,tx_ref:string,transaction_id:string,amount:float,currency:string,error?:string}
     */
    public function verifyTransaction(string $txRef, ?string $transactionId = null): array;

    /**
     * Verifies an inbound webhook HTTP signature using constant-time comparison.
     *
     * @return array{valid:bool,scheme:string}
     */
    public function verifyWebhookSignature(string $rawBody, array $serverHeaders): array;
}
