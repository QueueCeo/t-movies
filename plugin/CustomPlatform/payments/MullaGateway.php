<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentGatewayInterface.php';

/**
 * Mulla Payment Gateway Adapter (MTN MoMo Rwanda & Airtel Money Rwanda).
 *
 * Implements https://docs.mulla.app REST API strictly over PHP cURL with TLS verification:
 * - Auth header: x-api-secret (read strictly from MULLA_API_SECRET env var)
 * - Idempotency header on every POST: x-idempotency-key (UUIDv4)
 * - Hosted Checkout: POST /gateway/v1/charges/checkout (no provider/phone_number sent)
 * - Optional Onsite Direct Prompt: POST /gateway/v1/charges/initiate (MTN_RW / AIRTEL_RW)
 * - Server-to-Server Verification: GET /gateway/v1/charges/{charge_id}
 * - Webhook Signature Verification: HMAC-SHA512 hex via x-webhook-signature + hash_equals()
 */
class MullaGateway implements PaymentGatewayInterface
{
    public const ALLOWED_PROVIDERS = ['MTN_RW', 'AIRTEL_RW'];

    private string $apiSecret;
    private string $webhookSecret;
    private string $baseUrl;
    private string $checkoutMode;
    private string $allowedIpsRaw;
    private string $appEnv;
    private string $userAgent;
    private string $deviceId;
    /** @var callable|null */
    private $httpTransport;

    public function __construct(?callable $httpTransport = null, ?string $deviceId = null)
    {
        $this->apiSecret = trim((string) (getenv('MULLA_API_SECRET') ?: ''));
        $this->webhookSecret = trim((string) (getenv('MULLA_WEBHOOK_SECRET') ?: ''));
        $rawBase = trim((string) (getenv('MULLA_BASE_URL') ?: 'https://core.mulla.app'));
        $this->baseUrl = rtrim($rawBase, '/');
        $mode = strtolower(trim((string) (getenv('MULLA_CHECKOUT_MODE') ?: 'hosted')));
        $this->checkoutMode = in_array($mode, ['hosted', 'onsite'], true) ? $mode : 'hosted';
        $this->allowedIpsRaw = trim((string) (getenv('MULLA_ALLOWED_IPS') ?: ''));
        $this->appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: 'development')));
        $this->userAgent = self::buildDefaultUserAgent();
        $this->deviceId = self::resolveValidDeviceUuid($deviceId);
        $this->httpTransport = $httpTransport;
    }

    public static function buildDefaultUserAgent(): string
    {
        $domain = trim((string) (getenv('DOMAIN') ?: 'queuemovies.local'));
        $domain = preg_replace('/[^a-zA-Z0-9.:_-]/', '', $domain) ?: 'queuemovies.local';
        $ua = 'QueueMovies/1.0 (+https://' . $domain . ')';
        $ua = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $ua) ?: 'QueueMovies/1.0';
        return substr(trim($ua), 0, 200);
    }

    public static function isValidUuidV4(string $candidate): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', trim($candidate)) === 1;
    }

    public static function resolveValidDeviceUuid(?string $preferred = null): string
    {
        if (is_string($preferred) && self::isValidUuidV4($preferred)) {
            return strtolower(trim($preferred));
        }
        if (isset($_SESSION['qm_mulla_device_uuid']) && is_string($_SESSION['qm_mulla_device_uuid']) && self::isValidUuidV4($_SESSION['qm_mulla_device_uuid'])) {
            return strtolower(trim($_SESSION['qm_mulla_device_uuid']));
        }
        $generated = self::generateUuidV4();
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['qm_mulla_device_uuid'] = $generated;
        }
        return $generated;
    }

    public function getProviderCode(): string
    {
        return 'mulla';
    }

    public function getDisplayName(): string
    {
        return 'MTN MoMo & Airtel Money (powered by Mulla)';
    }

    public function getCheckoutMode(): string
    {
        return $this->checkoutMode;
    }

    public function getBaseUrlHost(): string
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : 'core.mulla.app';
    }

    public function getKeyMode(): string
    {
        if ($this->apiSecret === '' || stripos($this->apiSecret, 'REPLACE_WITH') !== false) {
            return 'unconfigured';
        }
        if (str_starts_with($this->apiSecret, 'sk_test_')) {
            return 'sandbox';
        }
        if (str_starts_with($this->apiSecret, 'sk_live_')) {
            return 'live';
        }
        return 'custom';
    }

    /**
     * Fails closed if a sandbox key (sk_test_) is loaded while APP_ENV=production.
     */
    public function isProductionSandboxMismatch(): bool
    {
        return ($this->appEnv === 'production' || $this->appEnv === 'prod')
            && str_starts_with($this->apiSecret, 'sk_test_');
    }

    public function isWebhookSecretConfigured(): bool
    {
        return $this->webhookSecret !== '' && stripos($this->webhookSecret, 'REPLACE_WITH') === false;
    }

    public function isConfigured(): bool
    {
        if ($this->apiSecret === '' || stripos($this->apiSecret, 'REPLACE_WITH') !== false) {
            return false;
        }
        if ($this->isProductionSandboxMismatch()) {
            return false;
        }
        if (!self::isValidHttpsUrl($this->baseUrl)) {
            return false;
        }
        return true;
    }

    public static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function isValidHttpsUrl(string $url): bool
    {
        if ($url === '' || !str_starts_with(strtolower($url), 'https://')) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && !empty($parts['host']) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    /**
     * Normalizes Rwanda MSISDN to strict E.164 +2507XXXXXXXX (required by Mulla API).
     * Accepts 078/079/072/073, 78..., +2507..., 2507... and allows manual provider toggle for ported numbers.
     *
     * @return array{ok:bool,phone?:string,suggested_provider?:string,error?:string}
     */
    public static function normalizeRwandaPhone(string $rawPhone, string $provider = ''): array
    {
        $digits = preg_replace('/[^0-9]+/', '', trim($rawPhone));
        if (!is_string($digits) || $digits === '') {
            return ['ok' => false, 'error' => 'Enter a valid Rwanda mobile number (e.g. 0788123456 or 0731234567).'];
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '07')) {
            $digits = '250' . substr($digits, 1);
        } elseif (strlen($digits) === 9 && str_starts_with($digits, '7')) {
            $digits = '250' . $digits;
        }
        if (preg_match('/^2507[2389][0-9]{7}$/', $digits) !== 1) {
            return ['ok' => false, 'error' => 'Enter a valid 10-digit Rwanda MTN (078/079) or Airtel (072/073) number.'];
        }
        $prefix = substr($digits, 0, 5);
        $suggested = in_array($prefix, ['25072', '25073'], true) ? 'AIRTEL_RW' : 'MTN_RW';
        return ['ok' => true, 'phone' => '+' . $digits, 'suggested_provider' => $suggested];
    }

    /**
     * Masks a normalized or raw phone number for safe UI display and logs (e.g. +25078****123).
     */
    public static function maskPhone(string $rawPhone): string
    {
        $digits = preg_replace('/[^0-9]+/', '', trim($rawPhone));
        if (!is_string($digits) || strlen($digits) < 6) {
            return '***';
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '07')) {
            $digits = '250' . substr($digits, 1);
        } elseif (strlen($digits) === 9 && str_starts_with($digits, '7')) {
            $digits = '250' . $digits;
        }
        return '+' . substr($digits, 0, 5) . '****' . substr($digits, -3);
    }

    /**
     * Extracts safe non-PII error code & message from Mulla JSON responses for logs and safe UI tags.
     *
     * @return array{code:string,message:string}
     */
    public static function extractSafeErrorSummary(array $json): array
    {
        $code = '';
        foreach (['code', 'error_code', 'errorCode'] as $ck) {
            if (isset($json[$ck]) && is_scalar($json[$ck]) && trim((string) $json[$ck]) !== '') {
                $code = preg_replace('/[^A-Za-z0-9_.-]/', '', trim((string) $json[$ck])) ?: '';
                break;
            }
        }
        $parts = [];
        foreach (['message', 'detail', 'error'] as $mk) {
            if (!isset($json[$mk])) {
                continue;
            }
            if (is_string($json[$mk]) && trim($json[$mk]) !== '') {
                $parts[] = trim($json[$mk]);
            } elseif (is_array($json[$mk])) {
                foreach ($json[$mk] as $sub) {
                    if (is_string($sub) && trim($sub) !== '') {
                        $parts[] = trim($sub);
                    }
                }
            }
        }
        if (isset($json['errors']) && is_array($json['errors'])) {
            foreach ($json['errors'] as $ek => $ev) {
                if (is_string($ev) && trim($ev) !== '') {
                    $parts[] = (is_string($ek) ? $ek . ': ' : '') . trim($ev);
                } elseif (is_array($ev)) {
                    $field = is_string($ev['field'] ?? null) ? $ev['field'] . ': ' : '';
                    $msg = is_string($ev['message'] ?? null) ? $ev['message'] : '';
                    if ($msg !== '') {
                        $parts[] = trim($field . $msg);
                    }
                }
            }
        }
        $msg = trim(implode(' | ', array_unique($parts)));
        // Redact any accidental API key or phone digits before logging/display
        $msg = (string) preg_replace('/sk_(live|test)_[A-Za-z0-9_-]+/i', '[REDACTED]', $msg);
        $msg = (string) preg_replace('/\+?2507[0-9]{8}/', '[PHONE]', $msg);
        $msg = trim(preg_replace('/\s+/', ' ', strip_tags($msg)) ?: '');
        if (strlen($msg) > 350) {
            $msg = substr($msg, 0, 347) . '...';
        }
        return ['code' => substr($code, 0, 48), 'message' => $msg];
    }

    /**
     * Hosted Checkout flow: POST /gateway/v1/charges/checkout.
     * Strictly uses server-derived plan amount & currency, never sends provider or phone_number.
     */
    public function createCheckoutSession(array $order, array $user, array $plan, string $redirectUrl): array
    {
        if ($this->isProductionSandboxMismatch()) {
            error_log('MullaGateway refused checkout: sandbox API key configured in production environment');
            return ['ok' => false, 'error' => 'Payment gateway environment mismatch. Contact support.'];
        }
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'Online MoMo checkout activating soon.'];
        }

        $txRef = trim((string) ($order['tx_ref'] ?? ''));
        $amount = (int) ($plan['price'] ?? 0);
        $currency = strtoupper(trim((string) ($plan['currency'] ?? 'RWF')));
        if ($txRef === '' || $amount <= 0 || $currency !== 'RWF') {
            return ['ok' => false, 'error' => 'Invalid server order parameters.'];
        }

        $idemKey = trim((string) ($order['idempotency_key'] ?? ''));
        if ($idemKey === '') {
            $idemKey = self::generateUuidV4();
        }

        $sep = str_contains($redirectUrl, '?') ? '&' : '?';
        $successUrl = $redirectUrl . $sep . 'tx_ref=' . rawurlencode($txRef) . '&mulla_return=1';
        $cancelUrl = $redirectUrl . $sep . 'tx_ref=' . rawurlencode($txRef) . '&cancelled=1';

        $payload = [
            'amount' => $amount,
            'currency' => 'RWF',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'reason' => 'Queue Movies ' . trim((string) ($plan['name'] ?? 'Pass')),
            'application' => 'Queue Movies',
            'metadata' => [
                'order_ref' => $txRef,
                'users_id' => (string) ((int) ($user['id'] ?? 0)),
                'plan_code' => (string) ($plan['code'] ?? ''),
            ],
        ];

        $resp = $this->httpRequest('POST', $this->baseUrl . '/gateway/v1/charges/checkout', $payload, $idemKey);
        if (!$resp['ok']) {
            $httpCode = (int) ($resp['status'] ?? 0);
            $curlErrno = (int) ($resp['curl_errno'] ?? 0);
            $summary = self::extractSafeErrorSummary(is_array($resp['json'] ?? null) ? $resp['json'] : []);
            error_log(sprintf(
                'MullaGateway hosted checkout failed (http=%d, curl_errno=%d, mulla_code=%s, mulla_msg=%s, plan=%s)',
                $httpCode,
                $curlErrno,
                $summary['code'] !== '' ? $summary['code'] : 'none',
                $summary['message'] !== '' ? $summary['message'] : 'none',
                (string) ($plan['code'] ?? '')
            ));
            $tag = $curlErrno !== 0 ? '[MULLA-NET]' : ('[MULLA-' . ($httpCode > 0 ? $httpCode : 'ERR') . ']');
            return ['ok' => false, 'error' => 'Unable to start Mulla checkout right now. Please try again. ' . $tag];
        }

        $data = is_array($resp['json']['data'] ?? null) ? $resp['json']['data'] : $resp['json'];
        $checkoutUrl = trim((string) ($data['checkout_url'] ?? ''));
        if (!self::isValidHttpsUrl($checkoutUrl)) {
            error_log('MullaGateway rejected non-HTTPS or missing checkout_url');
            return ['ok' => false, 'error' => 'Invalid checkout URL returned by payment gateway.'];
        }

        return [
            'ok' => true,
            'checkout_url' => $checkoutUrl,
            'checkout_id' => trim((string) ($data['id'] ?? '')),
            'charge_id' => trim((string) ($data['charge'] ?? $data['charge_id'] ?? '')),
            'reference' => trim((string) ($data['reference'] ?? '')),
            'expires_at' => trim((string) ($data['expires_at'] ?? '')),
            'idempotency_key' => $idemKey,
        ];
    }

    /**
     * Parses a nullable numeric field from a Mulla API JSON payload.
     */
    public static function parseNullableFloat($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }
        return null;
    }

    /**
     * Formats an RWF amount cleanly (integers without decimals, fractional values with 2 decimals).
     */
    public static function formatRwf(float $amount, string $currency = 'RWF'): string
    {
        $isWhole = abs($amount - round($amount)) < 0.005;
        $num = $isWhole ? number_format(round($amount), 0, '.', ',') : number_format($amount, 2, '.', ',');
        return $num . ' ' . strtoupper(trim($currency) ?: 'RWF');
    }

    /**
     * Computes customer-facing fee-included preview pricing strictly from environment config:
     * MULLA_FEE_BEARER (customer|merchant), MULLA_FEE_PERCENT, MULLA_FEE_FIXED_RWF, MULLA_FEE_ROUNDING (ceil|round|floor).
     * Never used as the request `amount` sent to Mulla — server ALWAYS sends base plan price.
     *
     * @return array{
     *   base:int,fee:?float,total:float,bearer:string,percent:?float,percent_label:string,
     *   fixed:float,rounding:string,fee_configured:bool,
     *   base_label:string,fee_label:string,total_label:string,breakdown_text:string
     * }
     */
    public static function calculateDisplayPricing(int $baseAmountRwf, string $currency = 'RWF'): array
    {
        $bearerRaw = strtolower(trim((string) (getenv('MULLA_FEE_BEARER') ?: 'customer')));
        $bearer = in_array($bearerRaw, ['customer', 'merchant'], true) ? $bearerRaw : 'customer';

        $pctRaw = trim((string) (getenv('MULLA_FEE_PERCENT') !== false ? getenv('MULLA_FEE_PERCENT') : ''));
        $fixedRaw = trim((string) (getenv('MULLA_FEE_FIXED_RWF') !== false ? getenv('MULLA_FEE_FIXED_RWF') : '0'));
        $fixed = (is_numeric($fixedRaw) && (float) $fixedRaw >= 0) ? (float) $fixedRaw : 0.0;

        $roundRaw = strtolower(trim((string) (getenv('MULLA_FEE_ROUNDING') ?: 'ceil')));
        $rounding = in_array($roundRaw, ['ceil', 'round', 'floor'], true) ? $roundRaw : 'ceil';

        $baseLabel = self::formatRwf((float) $baseAmountRwf, $currency);

        if ($bearer === 'merchant') {
            return [
                'base' => $baseAmountRwf,
                'fee' => 0.0,
                'total' => (float) $baseAmountRwf,
                'bearer' => 'merchant',
                'percent' => 0.0,
                'percent_label' => '0',
                'fixed' => 0.0,
                'rounding' => $rounding,
                'fee_configured' => true,
                'base_label' => $baseLabel,
                'fee_label' => self::formatRwf(0.0, $currency),
                'total_label' => $baseLabel,
                'breakdown_text' => $baseLabel . ' pass (0 ' . $currency . ' MoMo fee)',
            ];
        }

        if ($pctRaw === '' || !is_numeric($pctRaw) || (float) $pctRaw < 0) {
            return [
                'base' => $baseAmountRwf,
                'fee' => null,
                'total' => (float) $baseAmountRwf,
                'bearer' => 'customer',
                'percent' => null,
                'percent_label' => '',
                'fixed' => $fixed,
                'rounding' => $rounding,
                'fee_configured' => false,
                'base_label' => $baseLabel,
                'fee_label' => 'MoMo fee',
                'total_label' => $baseLabel . ' + MoMo fee',
                'breakdown_text' => $baseLabel . ' pass + MoMo fee',
            ];
        }

        $pct = (float) $pctRaw;
        $rawFee = (($baseAmountRwf * $pct) / 100.0) + $fixed;
        if ($rounding === 'floor') {
            $fee = (float) floor($rawFee);
        } elseif ($rounding === 'round') {
            $fee = (float) round($rawFee);
        } else {
            $fee = (float) ceil($rawFee);
        }
        $total = (float) $baseAmountRwf + $fee;
        $pctLabel = rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.');
        $feeLabel = self::formatRwf($fee, $currency);
        $totalLabel = self::formatRwf($total, $currency);

        return [
            'base' => $baseAmountRwf,
            'fee' => $fee,
            'total' => $total,
            'bearer' => 'customer',
            'percent' => $pct,
            'percent_label' => $pctLabel,
            'fixed' => $fixed,
            'rounding' => $rounding,
            'fee_configured' => true,
            'base_label' => $baseLabel,
            'fee_label' => $feeLabel,
            'total_label' => $totalLabel,
            'breakdown_text' => $baseLabel . ' pass + ' . $feeLabel . ' MoMo fee (' . $pctLabel . '%)',
        ];
    }

    /**
     * Reconciles Mulla's real returned charge amounts against our upfront display preview.
     * Logs [MULLA_FEE_BEARER_MISMATCH] if merchant-paid mode is detected while customer-paid was expected,
     * and [MULLA_FEE_DRIFT] if Mulla's real returned customer total differs from our preview rounding.
     *
     * @return array{
     *   base_amount:float,fee_amount:float,additional_fee:float,total_charged:float,
     *   merchant_covered:bool,from_gateway:bool,fee_drift:bool,bearer_mismatch:bool,
     *   base_label:string,fee_label:string,additional_fee_label:string,total_label:string
     * }
     */
    public static function reconcileChargeAmounts(
        int $baseAmount,
        ?float $mullaFeeAmount,
        ?float $mullaAdditionalFee,
        ?float $mullaNetAmount,
        array $previewPricing,
        string $contextRef = '',
        string $currency = 'RWF',
        bool $emitLogs = true
    ): array {
        $base = (float) $baseAmount;
        $addFee = ($mullaAdditionalFee !== null && $mullaAdditionalFee > 0) ? $mullaAdditionalFee : 0.0;
        $merchantCovered = false;
        $fromGateway = false;
        $feeDrift = false;
        $bearerMismatch = false;

        if ($mullaNetAmount !== null) {
            $fromGateway = true;
            if ($mullaNetAmount < $base - 0.005) {
                // Merchant-paid fee mode (net_amount = amount - fee): customer is charged base amount only!
                $merchantCovered = true;
                $totalCharged = $base;
                $feeShown = 0.0;
                $addFee = 0.0;
                if (($previewPricing['bearer'] ?? 'customer') === 'customer') {
                    $bearerMismatch = true;
                    if ($emitLogs) {
                        error_log(sprintf(
                            '[MULLA_FEE_BEARER_MISMATCH] order=%s base=%s net_amount=%s fee_amount=%s',
                            $contextRef !== '' ? $contextRef : 'unknown',
                            (string) $baseAmount,
                            (string) $mullaNetAmount,
                            $mullaFeeAmount !== null ? (string) $mullaFeeAmount : 'null'
                        ));
                    }
                }
            } else {
                // Customer-paid fee mode (net_amount >= amount): show Mulla's real returned numbers
                $totalCharged = $mullaNetAmount;
                $feeShown = ($mullaFeeAmount !== null && $mullaFeeAmount >= 0)
                    ? $mullaFeeAmount
                    : max(0.0, $mullaNetAmount - $base - $addFee);
                if (!empty($previewPricing['fee_configured']) && abs($totalCharged - (float) ($previewPricing['total'] ?? $base)) > 0.005) {
                    $feeDrift = true;
                    if ($emitLogs) {
                        error_log(sprintf(
                            '[MULLA_FEE_DRIFT] expected_total=%s actual_total=%s base=%s fee_amount=%s order=%s',
                            (string) ($previewPricing['total'] ?? $base),
                            (string) $totalCharged,
                            (string) $baseAmount,
                            (string) $feeShown,
                            $contextRef !== '' ? $contextRef : 'unknown'
                        ));
                    }
                }
            }
        } elseif ($mullaFeeAmount !== null && $mullaFeeAmount >= 0 && ($previewPricing['bearer'] ?? 'customer') === 'customer') {
            $fromGateway = true;
            $feeShown = $mullaFeeAmount;
            $totalCharged = $base + $feeShown + $addFee;
            if (!empty($previewPricing['fee_configured']) && abs($totalCharged - (float) ($previewPricing['total'] ?? $base)) > 0.005) {
                $feeDrift = true;
                if ($emitLogs) {
                    error_log(sprintf(
                        '[MULLA_FEE_DRIFT] expected_total=%s actual_total=%s base=%s fee_amount=%s order=%s',
                        (string) ($previewPricing['total'] ?? $base),
                        (string) $totalCharged,
                        (string) $baseAmount,
                        (string) $feeShown,
                        $contextRef !== '' ? $contextRef : 'unknown'
                    ));
                }
            }
        } else {
            // Fallback to upfront preview before gateway fee fields arrive
            $merchantCovered = (($previewPricing['bearer'] ?? 'customer') === 'merchant');
            $feeShown = $merchantCovered ? 0.0 : (float) ($previewPricing['fee'] ?? 0.0);
            $totalCharged = $merchantCovered ? $base : (float) ($previewPricing['total'] ?? $base);
        }

        return [
            'base_amount' => $base,
            'fee_amount' => $feeShown,
            'additional_fee' => $addFee,
            'total_charged' => $totalCharged,
            'merchant_covered' => $merchantCovered,
            'from_gateway' => $fromGateway,
            'fee_drift' => $feeDrift,
            'bearer_mismatch' => $bearerMismatch,
            'base_label' => self::formatRwf($base, $currency),
            'fee_label' => $merchantCovered ? ('0 ' . $currency . ' (covered by Queue Movies)') : self::formatRwf($feeShown, $currency),
            'additional_fee_label' => self::formatRwf($addFee, $currency),
            'total_label' => self::formatRwf($totalCharged, $currency),
        ];
    }

    /**
     * Optional Direct Phone Prompt flow: POST /gateway/v1/charges/initiate.
     * Strictly validates provider (MTN_RW / AIRTEL_RW) and Rwanda MSISDN (2507XXXXXXXX).
     */
    public function initiateDirectCharge(
        array $order,
        array $user,
        array $plan,
        string $provider,
        string $rawPhone
    ): array {
        if ($this->isProductionSandboxMismatch()) {
            error_log('MullaGateway refused direct charge: sandbox API key configured in production environment');
            return ['ok' => false, 'error' => 'Payment gateway environment mismatch. Contact support.'];
        }
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'Online MoMo checkout activating soon.'];
        }

        $providerCode = strtoupper(trim($provider));
        if (!in_array($providerCode, self::ALLOWED_PROVIDERS, true)) {
            return ['ok' => false, 'error' => 'Select MTN MoMo (MTN_RW) or Airtel Money (AIRTEL_RW).'];
        }

        $phoneNorm = self::normalizeRwandaPhone($rawPhone, $providerCode);
        if (!$phoneNorm['ok'] || empty($phoneNorm['phone'])) {
            return ['ok' => false, 'error' => (string) ($phoneNorm['error'] ?? 'Invalid phone number.')];
        }

        $txRef = trim((string) ($order['tx_ref'] ?? ''));
        $amount = (int) ($plan['price'] ?? 0);
        $currency = strtoupper(trim((string) ($plan['currency'] ?? 'RWF')));
        if ($txRef === '' || $amount <= 0 || $currency !== 'RWF') {
            return ['ok' => false, 'error' => 'Invalid server order parameters.'];
        }

        $idemKey = trim((string) ($order['idempotency_key'] ?? ''));
        if ($idemKey === '') {
            $idemKey = self::generateUuidV4();
        }

        $payload = [
            'provider' => $providerCode,
            'amount' => $amount,
            'phone_number' => $phoneNorm['phone'],
            'currency' => 'RWF',
            'reason' => 'Queue Movies ' . trim((string) ($plan['name'] ?? 'Pass')),
            'application' => 'Queue Movies',
            'metadata' => [
                'order_ref' => $txRef,
                'users_id' => (string) ((int) ($user['id'] ?? 0)),
                'plan_code' => (string) ($plan['code'] ?? ''),
            ],
        ];

        $resp = $this->httpRequest('POST', $this->baseUrl . '/gateway/v1/charges/initiate', $payload, $idemKey);
        if (!$resp['ok']) {
            $httpCode = (int) ($resp['status'] ?? 0);
            $curlErrno = (int) ($resp['curl_errno'] ?? 0);
            $summary = self::extractSafeErrorSummary(is_array($resp['json'] ?? null) ? $resp['json'] : []);
            error_log(sprintf(
                'MullaGateway direct charge failed (http=%d, curl_errno=%d, mulla_code=%s, mulla_msg=%s, provider=%s, phone=%s, plan=%s)',
                $httpCode,
                $curlErrno,
                $summary['code'] !== '' ? $summary['code'] : 'none',
                $summary['message'] !== '' ? $summary['message'] : 'none',
                $providerCode,
                self::maskPhone($phoneNorm['phone']),
                (string) ($plan['code'] ?? '')
            ));
            $tag = $curlErrno !== 0
                ? '[MULLA-NET]'
                : ('[MULLA-' . ($summary['code'] !== '' ? $summary['code'] : ($httpCode > 0 ? (string) $httpCode : 'ERR')) . ']');
            $friendly = 'Unable to send the Mobile Money push prompt right now. Please verify your number and network, then try again.';
            if ($curlErrno !== 0) {
                $friendly = 'Could not reach Mobile Money gateway (network timeout). Please try again in a moment.';
            } elseif ($httpCode === 401 || $httpCode === 403) {
                $friendly = 'Payment gateway authorization failed. Please contact support.';
            } elseif ($httpCode === 409) {
                $friendly = 'A duplicate payment request was detected. Please wait a moment or refresh and try again.';
            } elseif ($httpCode === 422 || $httpCode === 400) {
                $friendly = $summary['message'] !== ''
                    ? ('Payment request rejected: ' . $summary['message'])
                    : 'Mobile Money provider rejected the phone number or network. Double-check your number and selected network.';
            }
            return ['ok' => false, 'error' => $friendly . ' ' . $tag];
        }

        $data = is_array($resp['json']['data'] ?? null) ? $resp['json']['data'] : $resp['json'];
        $chargeId = trim((string) ($data['id'] ?? $data['charge'] ?? ''));
        if ($chargeId === '') {
            return ['ok' => false, 'error' => 'Gateway did not return a charge ID.'];
        }

        return [
            'ok' => true,
            'charge_id' => $chargeId,
            'reference' => trim((string) ($data['reference'] ?? '')),
            'status' => strtoupper(trim((string) ($data['status'] ?? 'PENDING'))),
            'expires_at' => trim((string) ($data['expires_at'] ?? '')),
            'idempotency_key' => $idemKey,
            'amount' => self::parseNullableFloat($data['amount'] ?? null),
            'fee_amount' => self::parseNullableFloat($data['fee_amount'] ?? null),
            'additional_fee' => self::parseNullableFloat($data['additional_fee'] ?? null),
            'net_amount' => self::parseNullableFloat($data['net_amount'] ?? null),
        ];
    }

    /**
     * Server-to-Server Charge Verification: GET /gateway/v1/charges/{charge_id}.
     */
    public function verifyTransaction(string $txRef, ?string $transactionId = null): array
    {
        if (!$this->isConfigured()) {
            return $this->failedVerify('Mulla gateway not configured', false);
        }

        $chargeId = trim((string) ($transactionId ?? ''));
        if ($chargeId === '' || preg_match('/^[a-zA-Z0-9_-]{6,128}$/', $chargeId) !== 1) {
            return $this->failedVerify('Missing or invalid Mulla charge ID', false);
        }

        $url = $this->baseUrl . '/gateway/v1/charges/' . rawurlencode($chargeId);
        $resp = $this->httpRequest('GET', $url);
        if (!$resp['ok']) {
            $httpCode = (int) ($resp['status'] ?? 0);
            $transient = ($httpCode === 0 || $httpCode === 408 || $httpCode === 429 || $httpCode >= 500);
            return $this->failedVerify('Mulla charge verification failed', $transient);
        }

        $data = is_array($resp['json']['data'] ?? null) ? $resp['json']['data'] : $resp['json'];
        if (!is_array($data) || empty($data)) {
            return $this->failedVerify('Empty Mulla charge payload', true);
        }

        $status = strtoupper(trim((string) ($data['status'] ?? '')));
        $currency = strtoupper(trim((string) ($data['currency'] ?? '')));
        $amount = (float) ($data['amount'] ?? 0);
        $id = trim((string) ($data['id'] ?? $data['charge'] ?? $chargeId));
        $reference = trim((string) ($data['reference'] ?? ''));
        $meta = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $metaOrderRef = trim((string) ($meta['order_ref'] ?? ''));

        $verified = ($status === 'SUCCESSFUL' && $currency === 'RWF' && $amount > 0);
        return [
            'ok' => true,
            'verified' => $verified,
            'status' => $status,
            'tx_ref' => $metaOrderRef !== '' ? $metaOrderRef : $reference,
            'reference' => $reference,
            'transaction_id' => $id,
            'amount' => $amount,
            'fee_amount' => self::parseNullableFloat($data['fee_amount'] ?? null),
            'additional_fee' => self::parseNullableFloat($data['additional_fee'] ?? null),
            'net_amount' => self::parseNullableFloat($data['net_amount'] ?? null),
            'currency' => $currency,
            'transient' => false,
        ];
    }

    /**
     * Verifies Mulla's x-webhook-signature header (lowercase hex HMAC-SHA512 on exact raw bytes).
     */
    public function verifyWebhookSignature(string $rawBody, array $serverHeaders): array
    {
        if (!$this->isWebhookSecretConfigured()) {
            return ['valid' => false, 'scheme' => 'mulla_unconfigured'];
        }

        $sigHeader = $serverHeaders['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';
        if (!is_string($sigHeader) || trim($sigHeader) === '') {
            return ['valid' => false, 'scheme' => 'mulla_missing'];
        }

        $candidate = strtolower(trim($sigHeader));
        // Strictly 128-char hex HMAC-SHA512 (rejects SHA-256 or malformed strings)
        if (preg_match('/^[a-f0-9]{128}$/', $candidate) !== 1) {
            return ['valid' => false, 'scheme' => 'mulla_sha512'];
        }

        $expectedHex = hash_hmac('sha512', $rawBody, $this->webhookSecret);
        return [
            'valid' => hash_equals($expectedHex, $candidate),
            'scheme' => 'mulla_sha512',
        ];
    }

    /**
     * Optional IP allowlist check when MULLA_ALLOWED_IPS is populated.
     */
    public function isAllowedWebhookIp(string $clientIp): bool
    {
        if ($this->allowedIpsRaw === '') {
            return true;
        }
        $allowed = array_values(array_filter(array_map('trim', explode(',', $this->allowedIpsRaw))));
        if (empty($allowed)) {
            return true;
        }
        return in_array(trim($clientIp), $allowed, true);
    }

    /**
     * CLI helper: registers webhook URL via POST /gateway/v1/webhooks.
     */
    public function registerWebhook(string $webhookUrl, array $events = ['charge.success', 'charge.failed']): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'status' => 400, 'json' => ['error' => 'MULLA_API_SECRET not configured or invalid for APP_ENV']];
        }
        if (!self::isValidHttpsUrl($webhookUrl)) {
            return ['ok' => false, 'status' => 400, 'json' => ['error' => 'Webhook URL must be a valid https:// URL']];
        }
        return $this->httpRequest(
            'POST',
            $this->baseUrl . '/gateway/v1/webhooks',
            ['url' => $webhookUrl, 'events' => array_values($events)],
            self::generateUuidV4()
        );
    }

    /**
     * CLI helper: fetches registered webhooks and egress_ips via GET /gateway/v1/webhooks.
     */
    public function listWebhooks(): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'status' => 400, 'json' => ['error' => 'MULLA_API_SECRET not configured or invalid for APP_ENV']];
        }
        return $this->httpRequest('GET', $this->baseUrl . '/gateway/v1/webhooks');
    }

    /**
     * @return array{ok:bool,status:int,json:array,curl_errno:int,curl_error:string}
     */
    private function httpRequest(string $method, string $url, ?array $payload = null, ?string $idempotencyKey = null): array
    {
        $headers = [
            'x-api-secret: ' . $this->apiSecret,
            'x-platform: web',
            'x-device-id: ' . $this->deviceId,
            'User-Agent: ' . $this->userAgent,
            'x-user-agent: ' . $this->userAgent,
            'Accept: application/json',
        ];
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $headers[] = 'x-idempotency-key: ' . $idempotencyKey;
            }
        }

        if ($this->httpTransport !== null) {
            $res = ($this->httpTransport)($method, $url, $payload, $headers);
            if (is_array($res)) {
                return [
                    'ok' => !empty($res['ok']),
                    'status' => (int) ($res['status'] ?? 200),
                    'json' => is_array($res['json'] ?? null) ? $res['json'] : [],
                    'curl_errno' => (int) ($res['curl_errno'] ?? 0),
                    'curl_error' => (string) ($res['curl_error'] ?? ''),
                ];
            }
            return ['ok' => false, 'status' => 500, 'json' => [], 'curl_errno' => 0, 'curl_error' => ''];
        }

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 500, 'json' => [], 'curl_errno' => 0, 'curl_error' => 'cURL extension missing'];
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_USERAGENT, $this->userAgent);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $encoded = json_encode($payload ?? [], JSON_UNESCAPED_SLASHES);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded !== false ? $encoded : '{}');
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $errstr = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return [
            'ok' => $errno === 0 && $httpCode >= 200 && $httpCode < 300 && is_array($decoded),
            'status' => $httpCode,
            'json' => is_array($decoded) ? $decoded : [],
            'curl_errno' => $errno,
            'curl_error' => $errstr,
        ];
    }

    private function failedVerify(string $err, bool $transient): array
    {
        return [
            'ok' => false,
            'verified' => false,
            'status' => 'FAILED',
            'tx_ref' => '',
            'reference' => '',
            'transaction_id' => '',
            'amount' => 0.0,
            'currency' => '',
            'transient' => $transient,
            'error' => $err,
        ];
    }
}
