<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\DeviceSeries;
use App\Models\ImeiLookupCache;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Setting;
use App\Models\TacDevice;
use Illuminate\Support\Facades\Http;

class ImeiLookupService
{
    /**
     * Strip non-digit characters from an IMEI string.
     */
    public function normalize(string $raw): string
    {
        return preg_replace('/\D+/', '', $raw) ?? '';
    }

    /**
     * Validate 15-digit IMEI using Luhn checksum algorithm.
     */
    public function isValidLuhn(string $imei): bool
    {
        if (! preg_match('/^\d{15}$/', $imei)) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 15; $i++) {
            $digit = (int) $imei[$i];
            if ($i % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }

        return $sum % 10 === 0;
    }

    /**
     * Check whether an IMEI currently belongs to an active/unsold unit in inventory.
     */
    public function findActiveDuplicate(string $imei, ?int $ignoreUnitId = null): ?ProductUnit
    {
        $query = ProductUnit::with('product')
            ->where(fn ($q) => $q->where('imei_1', $imei)->orWhere('imei_2', $imei))
            ->whereIn('status', ['available', 'reserved', 'in_service']);

        if ($ignoreUnitId !== null) {
            $query->where('id', '!=', $ignoreUnitId);
        }

        return $query->first();
    }

    /**
     * Perform hybrid 3-layer lookup: Luhn + active/history check + local TAC + optional external API.
     */
    public function lookup(string $rawImei, bool $useExternalApi = false): array
    {
        $imei = $this->normalize($rawImei);
        $isValid = $this->isValidLuhn($imei);
        $tac = strlen($imei) >= 8 ? substr($imei, 0, 8) : null;

        $activeUnit = $imei ? $this->findActiveDuplicate($imei) : null;
        $historyUnit = $imei
            ? ProductUnit::withTrashed()
                ->with('product.brand', 'product.deviceSeries')
                ->where(fn ($q) => $q->where('imei_1', $imei)->orWhere('imei_2', $imei))
                ->latest()
                ->first()
            : null;

        $tacDevice = $tac ? TacDevice::find($tac) : null;
        $externalData = null;
        $source = 'manual';

        if ($tacDevice) {
            $source = 'local_tac';
        }

        if ($historyUnit) {
            $source = 'unit_history';
        }

        // Optional external lookup (cached first, then provider if configured & requested)
        if ($isValid && $useExternalApi) {
            $cached = ImeiLookupCache::where('imei', $imei)->first();
            if ($cached) {
                $externalData = $cached->payload;
                $source = 'api_cache';
            } else {
                $externalData = $this->fetchExternalProvider($imei, $tac);
                if ($externalData) {
                    $source = 'external_api';
                }
            }
        }

        $brandName = $externalData['brand'] ?? $historyUnit?->product?->brand?->name ?? $tacDevice?->brand_name;
        $modelName = $externalData['model'] ?? $historyUnit?->product?->deviceSeries?->name ?? $tacDevice?->marketing_name ?? $tacDevice?->model_name;

        $matchedBrand = $brandName
            ? Brand::whereRaw('LOWER(name) = ?', [strtolower($brandName)])->first()
            : null;

        $matchedSeries = ($matchedBrand && $modelName)
            ? DeviceSeries::where('brand_id', $matchedBrand->id)
                ->whereRaw('LOWER(name) LIKE ?', ['%' . strtolower($modelName) . '%'])
                ->first()
            : null;

        $matchedProduct = $historyUnit?->product ?? ($matchedSeries
            ? Product::where('device_series_id', $matchedSeries->id)->first()
            : null);

        return [
            'imei' => $imei,
            'tac' => $tac,
            'is_valid_luhn' => $isValid,
            'source' => $source,
            'duplicate_active' => $activeUnit !== null,
            'active_unit' => $activeUnit ? [
                'id' => $activeUnit->id,
                'product_name' => $activeUnit->product?->name,
                'branch' => $activeUnit->branch,
                'status' => $activeUnit->status,
            ] : null,
            'suggested' => [
                'brand_name' => $brandName,
                'model_name' => $modelName,
                'model_code' => $externalData['model_code'] ?? $tacDevice?->model_name,
                'brand_id' => $matchedBrand?->id,
                'device_series_id' => $matchedSeries?->id,
                'product_id' => $matchedProduct?->id,
                'storage' => $externalData['storage'] ?? $historyUnit?->storage,
                'color' => $externalData['color'] ?? $historyUnit?->color,
                'region_code' => $externalData['region_code'] ?? $historyUnit?->region_code,
                'icloud_status' => $externalData['icloud_status'] ?? $historyUnit?->icloud_status,
                'warranty_info' => $externalData['warranty_info'] ?? null,
            ],
        ];
    }

    /**
     * Save or update a local TAC entry when user records a new device model.
     */
    public function rememberTac(?string $imei, ?string $brandName, ?string $modelName): void
    {
        if (! $imei || ! $brandName || ! $modelName) {
            return;
        }

        $normalized = $this->normalize($imei);
        if (strlen($normalized) < 8) {
            return;
        }

        $tac = substr($normalized, 0, 8);
        TacDevice::firstOrCreate(
            ['tac' => $tac],
            [
                'brand_name' => $brandName,
                'model_name' => $modelName,
                'marketing_name' => $modelName,
                'device_type' => 'smartphone',
                'source' => 'learned',
            ]
        );
    }

    private function fetchExternalProvider(string $imei, ?string $tac): ?array
    {
        $provider = Setting::get('imei_api_provider', 'none');
        $apiKey = Setting::get('imei_api_key', '');

        if ($provider === 'none' || empty($apiKey)) {
            return null;
        }

        try {
            if ($provider === 'imeicheck') {
                $response = Http::timeout(8)->get('https://alpha.imeicheck.com/api/php-api/create', [
                    'key' => $apiKey,
                    'service' => 1,
                    'imei' => $imei,
                ]);
                if ($response->successful()) {
                    $json = $response->json();
                    $normalized = [
                        'brand' => $json['object']['brand'] ?? null,
                        'model' => $json['object']['name'] ?? ($json['object']['model'] ?? null),
                        'model_code' => $json['object']['model'] ?? null,
                        'storage' => $json['object']['storage'] ?? null,
                        'color' => $json['object']['color'] ?? null,
                        'icloud_status' => $json['object']['fmi'] ?? null,
                        'warranty_info' => $json['object']['warranty'] ?? null,
                    ];

                    ImeiLookupCache::updateOrCreate(
                        ['imei' => $imei],
                        ['provider' => $provider, 'payload' => $normalized, 'fetched_at' => now()]
                    );

                    if ($tac && ! empty($normalized['brand']) && ! empty($normalized['model'])) {
                        $this->rememberTac($imei, $normalized['brand'], $normalized['model']);
                    }

                    return $normalized;
                }
            }

            if ($provider === 'sickw') {
                $response = Http::timeout(8)->get('https://sickw.com/api.php', [
                    'format' => 'json',
                    'key' => $apiKey,
                    'imei' => $imei,
                    'service' => 'beta',
                ]);
                if ($response->successful()) {
                    $json = $response->json();
                    $normalized = [
                        'brand' => $json['brand'] ?? 'Apple',
                        'model' => $json['model'] ?? null,
                        'model_code' => $json['model_code'] ?? null,
                        'storage' => $json['storage'] ?? null,
                        'color' => $json['color'] ?? null,
                        'icloud_status' => $json['fmi'] ?? null,
                        'warranty_info' => $json['warranty'] ?? null,
                    ];

                    ImeiLookupCache::updateOrCreate(
                        ['imei' => $imei],
                        ['provider' => $provider, 'payload' => $normalized, 'fetched_at' => now()]
                    );

                    return $normalized;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }
}
