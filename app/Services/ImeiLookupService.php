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
use Illuminate\Validation\ValidationException;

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
     * Normalize a serial number (alphanumeric): trim, drop inner whitespace, upper-case.
     * Letters are preserved (unlike IMEI, which is digits only).
     */
    public function normalizeSerial(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = mb_strtoupper(preg_replace('/\s+/u', '', trim($raw)) ?? '');

        return $clean === '' ? null : $clean;
    }

    /**
     * Resolve + validate the identifiers (IMEI 1, IMEI 2, Serial Number) of a unit being saved.
     *
     * - IMEI fields are digits only. If IMEI 1 contains letters it is really a serial number
     *   (e.g. iPad Wi-Fi without IMEI) and is moved to the serial number instead of being stripped.
     * - At least one of IMEI 1 / Serial Number is required (unless $requireIdentifier is false).
     * - IMEI 1 and Serial Number must not belong to another active unit. When $existing is given
     *   (edit), a value left unchanged is not re-checked so legacy data never blocks unrelated edits.
     *
     * @param  string  $context  'create' | 'update' | 'trade_in' (picks the error message + error key)
     * @param  string  $keyPrefix  prefix for validation error keys (e.g. "unit." for nested payloads)
     * @return array{imei_1: ?string, imei_2: ?string, serial_number: ?string}
     */
    public function resolveIdentifiers(
        ?string $imei1,
        ?string $imei2,
        ?string $serial,
        string $context = 'create',
        string $keyPrefix = '',
        ?ProductUnit $existing = null,
        bool $requireIdentifier = true,
    ): array {
        $ignoreUnitId = $existing?->id;
        $key = fn (string $field) => $context === 'trade_in' ? 'trade_ins' : $keyPrefix . $field;

        $serialNorm = $this->normalizeSerial($serial);

        $imei1Raw = trim((string) $imei1);
        $imei1Norm = null;
        if ($imei1Raw !== '') {
            if (preg_match('/\p{L}/u', $imei1Raw)) {
                $asSerial = $this->normalizeSerial($imei1Raw);
                if ($serialNorm === null || $serialNorm === $asSerial) {
                    $serialNorm = $asSerial;
                } else {
                    throw ValidationException::withMessages([
                        $key('imei_1') => [__('admin.unit_imei_letters')],
                    ]);
                }
            } else {
                $imei1Norm = $this->normalize($imei1Raw) ?: null;
            }
        }

        $imei2Raw = trim((string) $imei2);
        $imei2Norm = null;
        if ($imei2Raw !== '') {
            if (preg_match('/\p{L}/u', $imei2Raw)) {
                throw ValidationException::withMessages([
                    $key('imei_2') => [__('admin.unit_imei_letters')],
                ]);
            }
            $imei2Norm = $this->normalize($imei2Raw) ?: null;
        }

        if ($requireIdentifier && $imei1Norm === null && $serialNorm === null) {
            throw ValidationException::withMessages([
                $key('imei_1') => [__($context === 'trade_in' ? 'admin.pos_trade_in_identifier_required' : 'admin.unit_identifier_required')],
            ]);
        }

        if ($imei1Norm !== null && $imei1Norm !== ($existing?->imei_1 ?: null) && $this->findActiveDuplicate($imei1Norm, $ignoreUnitId)) {
            $msg = match ($context) {
                'trade_in' => __('admin.pos_trade_in_imei_active', ['imei' => $imei1Norm]),
                'update' => __('admin.imei_used_by_other', ['imei' => $imei1Norm]),
                default => __('admin.imei_already_active', ['imei' => $imei1Norm]),
            };
            throw ValidationException::withMessages([$key('imei_1') => [$msg]]);
        }

        if ($serialNorm !== null && $serialNorm !== $this->normalizeSerial($existing?->serial_number) && $this->findActiveDuplicateSerial($serialNorm, $ignoreUnitId)) {
            $msg = match ($context) {
                'trade_in' => __('admin.pos_trade_in_serial_active', ['serial' => $serialNorm]),
                'update' => __('admin.serial_used_by_other', ['serial' => $serialNorm]),
                default => __('admin.serial_already_active', ['serial' => $serialNorm]),
            };
            throw ValidationException::withMessages([$key('serial_number') => [$msg]]);
        }

        return [
            'imei_1' => $imei1Norm,
            'imei_2' => $imei2Norm,
            'serial_number' => $serialNorm,
        ];
    }

    /**
     * Check whether a serial number currently belongs to an active/unsold unit (case-insensitive).
     */
    public function findActiveDuplicateSerial(string $serial, ?int $ignoreUnitId = null): ?ProductUnit
    {
        $query = ProductUnit::with('product')
            ->whereRaw('UPPER(serial_number) = ?', [mb_strtoupper($serial)])
            ->whereIn('status', ['available', 'reserved', 'in_service']);

        if ($ignoreUnitId !== null) {
            $query->where('id', '!=', $ignoreUnitId);
        }

        return $query->first();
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
