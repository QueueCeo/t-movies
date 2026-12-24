<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentGatewayInterface.php';

/**
 * Flutterwave Payment Gateway Adapter (MTN MoMo Rwanda, Airtel Money Rwanda & Cards).
 *
 * Reads FLW_PUBLIC_KEY, FLW_SECRET_KEY, FLW_SECRET_HASH, FLW_API_VERSION strictly from env.
 * Supports optional injectable HTTP transport callable for automated unit/CLI verification.
 */
class FlutterwaveGateway implements PaymentGatewayInterface
{
    private string $publicKey;
    private string $secretKey;
    private string $secretHash;
    private string $apiVersion;
    /** @var callable|null */
    private $httpTransport;

    public function __construct(?callable $httpTransport = null)
    {
        $this->publicKey = trim((string) (getenv('FLW_PUBLIC_KEY') ?: ''));
        $this->secretKey = trim((string) (getenv('FLW_SECRET_KEY') ?: ''));
        $this->secretHash = trim((string) (getenv('FLW_SECRET_HASH') ?: ''));
        $ver = strtolower(trim((string) (getenv('FLW_API_VERSION') ?: 'v4')));
        $this->apiVersion = in_array($ver, ['v3', 'v4'], true) ? $ver : 'v4';
        $this->httpTransport = $httpTransport;
    }

    public function getProviderCode(): string
    {
        return 'flutterwave';
    }

    public function getDisplayName(): string
    {
        return 'Flutterwave (MTN MoMo, Airtel Money & Card)';
    }

    public function isConfigured(): bool
    {
        if ($this->publicKey === '' || $this->secretKey === '' || $this->secretHash === '') {
            return false;
        }
        foreach ([$this->publicKey, $this->secretKey, $this->secretHash] as $val) {
            if (stripos($val, 'REPLACE_WITH') !== false) {
                return false;
            }
        }
        return true;
    }

    public function getSecretHash(): string
    {
        return $this->secretHash;
    }

    public function createCheckoutSession(array $order, array $user, array $plan, string $redirectUrl): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'Online checkout activating soon'];
        }

        $appName = 'Queue Movies';
        if (class_exists('CustomPlatformPlans')) {
            $appName = (string) (CustomPlatformPlans::getBrand()['app_name'] ?? 'Queue Movies');
        }

        $email = trim((string) ($user['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = 'user' . ((int) ($user['id'] ?? 0)) . '@queuemovies.local';
        }

        $payload = [
            'tx_ref' => (string) $order['tx_ref'],
            'amount' => (int) $order['expected_amount'],
            'currency' => strtoupper((string) ($order['currency'] ?? 'RWF')),
            'redirect_url' => $redirectUrl,
            'payment_options' => 'mobilemoneyrwanda,card',
            'customer' => [
                'email' => $email,
                'name' => trim((string) ($user['name'] ?? 'Queue Movies Member')) ?: 'Queue Movies Member',
            ],
            'meta' => [
                'user_id' => (int) ($user['id'] ?? 0),
                'plan_code' => (string) $plan['code'],
                'duration_days' => (int) $plan['duration_days'],
                'max_devices' => (int) $plan['max_devices'],
            ],
            'customizations' => [
                'title' => $appName . ' — ' . (string) $plan['name'],
                'description' => (string) ($plan['tagline'] ?? 'HD Streaming Pass'),
            ],
        ];

        $endpoint = 'https://api.flutterwave.com/v3/payments';
        $resp = $this->request('POST', $endpoint, $payload);
        if (!$resp['ok']) {
            return ['ok' => false, 'error' => 'Unable to start payment session. Please try again.'];
        }

        $data = $resp['json'];
        $link = trim((string) ($data['data']['link'] ?? ''));
        if (($data['status'] ?? '') !== 'success' || $link === '' || !preg_match('#^https://#i', $link)) {
            return ['ok' => false, 'error' => 'Payment gateway did not return a valid checkout link.'];
        }

        return ['ok' => true, 'checkout_url' => $link];
    }

    public function verifyTransaction(string $txRef, ?string $transactionId = null): array
    {
        $cleanRef = trim($txRef);
        $cleanId = $transactionId !== null ? trim($transactionId) : '';

        if ($cleanRef === '' && $cleanId === '') {
            return $this->failedVerify('Missing tx_ref and transaction_id');
        }
        if ($this->httpTransport === null && $this->secretKey === '') {
            return $this->failedVerify('Flutterwave secret key not configured');
        }

        if ($cleanId !== '' && preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $cleanId)) {
            $url = 'https://api.flutterwave.com/v3/transactions/' . rawurlencode($cleanId) . '/verify';
        } else {
            $url = 'https://api.flutterwave.com/v3/transactions/verify_by_reference?tx_ref=' . rawurlencode($cleanRef);
        }

        $resp = $this->request('GET', $url, null);
        if (!$resp['ok']) {
            return $this->failedVerify('Gateway verification request failed');
        }

        $body = $resp['json'];
        $txData = is_array($body['data'] ?? null) ? $body['data'] : [];
        $txStatus = strtolower(trim((string) ($txData['status'] ?? '')));
        $respRef = trim((string) ($txData['tx_ref'] ?? $txData['reference'] ?? ''));
        $respId = trim((string) ($txData['id'] ?? $cleanId));
        $respAmount = (float) ($txData['amount'] ?? 0);
        $respCurrency = strtoupper(trim((string) ($txData['currency'] ?? '')));

        $isSuccessful = (($body['status'] ?? '') === 'success')
            && in_array($txStatus, ['successful', 'succeeded', 'completed'], true);

        return [
            'ok' => true,
            'verified' => $isSuccessful,
            'status' => $txStatus,
            'tx_ref' => $respRef,
            'transaction_id' => $respId,
            'amount' => $respAmount,
            'currency' => $respCurrency,
        ];
    }

    public function verifyWebhookSignature(string $rawBody, array $serverHeaders): array
    {
        if ($this->secretHash === '') {
            return ['valid' => false, 'scheme' => 'unconfigured'];
        }

        // Flutterwave v4: base64(HMAC-SHA256(rawBody, secretHash)) in `flutterwave-signature`
        $flwV4 = trim((string) ($serverHeaders['HTTP_FLUTTERWAVE_SIGNATURE'] ?? ''));
        if ($flwV4 !== '') {
            $expectedB64 = base64_encode(hash_hmac('sha256', $rawBody, $this->secretHash, true));
            return [
                'valid' => hash_equals($expectedB64, $flwV4),
                'scheme' => 'flutterwave_v4',
            ];
        }

        // Flutterwave v3 fallback: exact constant-time match of `verif-hash` against FLW_SECRET_HASH
        $verifHash = trim((string) ($serverHeaders['HTTP_VERIF_HASH'] ?? ''));
        if ($verifHash !== '') {
            return [
                'valid' => hash_equals($this->secretHash, $verifHash),
                'scheme' => 'flutterwave_v3',
            ];
        }

        return ['valid' => false, 'scheme' => 'none'];
    }

    /**
     * @return array{ok:bool,status:int,json:array}
     */
    private function request(string $method, string $url, ?array $payload): array
    {
        if (is_callable($this->httpTransport)) {
            $res = ($this->httpTransport)($method, $url, $payload, $this->apiVersion);
            if (is_array($res)) {
                return [
                    'ok' => !empty($res['ok']),
                    'status' => (int) ($res['status'] ?? 200),
                    'json' => is_array($res['json'] ?? null) ? $res['json'] : [],
                ];
            }
            return ['ok' => false, 'status' => 500, 'json' => []];
        }

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 500, 'json' => []];
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $headers = [
            'Authorization: Bearer ' . $this->secretKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $encoded = json_encode($payload ?? [], JSON_UNESCAPED_SLASHES);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded !== false ? $encoded : '{}');
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return [
            'ok' => $httpCode >= 200 && $httpCode < 300 && is_array($decoded),
            'status' => $httpCode,
            'json' => is_array($decoded) ? $decoded : [],
        ];
    }

    private function failedVerify(string $err): array
    {
        return [
            'ok' => false,
            'verified' => false,
            'status' => 'failed',
            'tx_ref' => '',
            'transaction_id' => '',
            'amount' => 0.0,
            'currency' => '',
            'error' => $err,
        ];
    }
}
