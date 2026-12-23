<?php
declare(strict_types=1);

/**
 * Centralized Subscription Plans & Platform Policy Loader.
 *
 * Single source of truth sourced strictly from repository-root brand.json.
 * Never trust client-submitted prices, currencies, durations, or device limits.
 */
class CustomPlatformPlans
{
    private static ?array $brandCache = null;

    public static function getBrand(): array
    {
        if (self::$brandCache !== null) {
            return self::$brandCache;
        }
        $brandPath = dirname(__DIR__, 3) . '/brand.json';
        if (is_readable($brandPath)) {
            $decoded = json_decode((string) file_get_contents($brandPath), true);
            if (is_array($decoded)) {
                self::$brandCache = $decoded;
                return self::$brandCache;
            }
        }
        self::$brandCache = [];
        return self::$brandCache;
    }

    public static function currency(): string
    {
        $cur = strtoupper(trim((string) (self::getBrand()['currency'] ?? 'RWF')));
        return preg_match('/^[A-Z]{3}$/', $cur) ? $cur : 'RWF';
    }

    public static function freeRequiresLogin(): bool
    {
        $brand = self::getBrand();
        if (array_key_exists('free_requires_login', $brand)) {
            return (bool) $brand['free_requires_login'];
        }
        return false;
    }

    public static function offlineMaxTitles(): int
    {
        $val = (int) (self::getBrand()['offline_max_titles'] ?? 5);
        return max(1, min(25, $val));
    }

    public static function offlineMaxDays(): int
    {
        $val = (int) (self::getBrand()['offline_max_days'] ?? 7);
        return max(1, min(30, $val));
    }

    /**
     * Returns all valid plans keyed by plan code (daily, weekly, monthly).
     *
     * @return array<string, array{code:string,name:string,price:int,currency:string,duration_days:int,max_devices:int,badge:string,tagline:string}>
     */
    public static function all(): array
    {
        $defaults = [
            'daily' => [
                'code' => 'daily',
                'name' => 'Daily Pass',
                'price' => 500,
                'currency' => 'RWF',
                'duration_days' => 1,
                'max_devices' => 1,
                'badge' => '24 HOURS',
                'tagline' => 'Full HD streaming for 24 hours on 1 device',
            ],
            'weekly' => [
                'code' => 'weekly',
                'name' => 'Weekly Pass',
                'price' => 3000,
                'currency' => 'RWF',
                'duration_days' => 7,
                'max_devices' => 1,
                'badge' => 'POPULAR',
                'tagline' => '7 days of unlimited movies & series on 1 device',
            ],
            'monthly' => [
                'code' => 'monthly',
                'name' => 'Monthly Pass',
                'price' => 10000,
                'currency' => 'RWF',
                'duration_days' => 30,
                'max_devices' => 2,
                'badge' => 'BEST VALUE',
                'tagline' => '30 days unlimited + watch on 2 devices at once',
            ],
        ];

        $rawPlans = self::getBrand()['plans'] ?? null;
        if (!is_array($rawPlans) || empty($rawPlans)) {
            return $defaults;
        }

        $out = [];
        $defaultCur = self::currency();
        foreach ($rawPlans as $key => $cfg) {
            if (!is_array($cfg)) {
                continue;
            }
            $code = strtolower(trim((string) ($cfg['code'] ?? $key)));
            if ($code === '' || !preg_match('/^[a-z0-9_-]{2,32}$/', $code)) {
                continue;
            }
            $base = $defaults[$code] ?? [
                'code' => $code,
                'name' => ucfirst($code) . ' Pass',
                'price' => 0,
                'currency' => $defaultCur,
                'duration_days' => 1,
                'max_devices' => 1,
                'badge' => '',
                'tagline' => '',
            ];
            $price = max(1, (int) ($cfg['price'] ?? $base['price']));
            $days = max(1, min(366, (int) ($cfg['duration_days'] ?? $base['duration_days'])));
            $devices = max(1, min(10, (int) ($cfg['max_devices'] ?? $base['max_devices'])));
            $cur = strtoupper(trim((string) ($cfg['currency'] ?? $defaultCur)));
            if (!preg_match('/^[A-Z]{3}$/', $cur)) {
                $cur = $defaultCur;
            }
            $out[$code] = [
                'code' => $code,
                'name' => trim((string) ($cfg['name'] ?? $base['name'])),
                'price' => $price,
                'currency' => $cur,
                'duration_days' => $days,
                'max_devices' => $devices,
                'badge' => trim((string) ($cfg['badge'] ?? $base['badge'])),
                'tagline' => trim((string) ($cfg['tagline'] ?? $base['tagline'])),
            ];
        }

        return !empty($out) ? $out : $defaults;
    }

    public static function get(string $planCode): ?array
    {
        $code = strtolower(trim($planCode));
        $plans = self::all();
        return $plans[$code] ?? null;
    }

    public static function formatAmount(int $amount, string $currency = 'RWF'): string
    {
        return number_format($amount) . ' ' . strtoupper(trim($currency));
    }
}
