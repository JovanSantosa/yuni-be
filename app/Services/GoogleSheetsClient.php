<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class GoogleSheetsClient
{
    public const PRIVATE_CREDENTIALS_PATH = 'google-service-account.json';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SHEETS_API_BASE = 'https://sheets.googleapis.com/v4/spreadsheets';

    private const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

    /**
     * Extract the Spreadsheet ID from either a full Google Sheets URL or a raw ID.
     */
    public static function extractSpreadsheetId(string $input): string
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('#/spreadsheets/d/([a-zA-Z0-9-_]+)#', $trimmed, $matches)) {
            return $matches[1];
        }

        return $trimmed;
    }

    /**
     * Load and validate the stored Service Account JSON credentials.
     *
     * @return array<string, mixed>
     */
    public function loadCredentials(): array
    {
        $raw = null;

        if (Storage::disk('local')->exists(self::PRIVATE_CREDENTIALS_PATH)) {
            $raw = Storage::disk('local')->get(self::PRIVATE_CREDENTIALS_PATH);
        } elseif ($envPath = config('services.google_sheets.credentials_path')) {
            if (is_string($envPath) && is_file($envPath)) {
                $raw = file_get_contents($envPath);
            }
        }

        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException('File Service Account JSON belum diupload.');
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            throw new RuntimeException('Format file Service Account JSON tidak valid (client_email / private_key tidak ditemukan).');
        }

        return $decoded;
    }

    public function hasCredentials(): bool
    {
        try {
            $this->loadCredentials();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function getServiceAccountEmail(): ?string
    {
        try {
            $creds = $this->loadCredentials();

            return $creds['client_email'] ?? null;
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Save uploaded or pasted Service Account JSON content safely on the private local disk.
     *
     * @return array{client_email: string, project_id: string|null}
     */
    public function saveCredentialsJson(string $jsonContent): array
    {
        $decoded = json_decode($jsonContent, true);
        if (! is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            throw new RuntimeException('File JSON bukan kredensial Service Account Google yang valid.');
        }

        // Verify the private key is usable by OpenSSL before persisting.
        $keyResource = openssl_pkey_get_private($decoded['private_key']);
        if ($keyResource === false) {
            throw new RuntimeException('Private key di dalam file JSON tidak valid atau rusak.');
        }

        Storage::disk('local')->put(self::PRIVATE_CREDENTIALS_PATH, $jsonContent);

        return [
            'client_email' => (string) $decoded['client_email'],
            'project_id' => isset($decoded['project_id']) ? (string) $decoded['project_id'] : null,
        ];
    }

    /**
     * Obtain a cached OAuth2 access token using RS256 JWT assertion.
     */
    public function getAccessToken(): string
    {
        $creds = $this->loadCredentials();
        $cacheKey = 'google_sheets_token_' . md5($creds['client_email'] . '|' . substr((string) $creds['private_key'], 0, 64));

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($creds) {
            $now = time();
            $header = $this->base64UrlEncode(json_encode([
                'alg' => 'RS256',
                'typ' => 'JWT',
            ], JSON_THROW_ON_ERROR));

            $claimSet = $this->base64UrlEncode(json_encode([
                'iss' => $creds['client_email'],
                'scope' => self::SCOPE,
                'aud' => $creds['token_uri'] ?? self::TOKEN_URL,
                'exp' => $now + 3600,
                'iat' => $now,
            ], JSON_THROW_ON_ERROR));

            $signingInput = "{$header}.{$claimSet}";
            $signature = '';
            $ok = openssl_sign($signingInput, $signature, $creds['private_key'], OPENSSL_ALGO_SHA256);

            if (! $ok) {
                throw new RuntimeException('Gagal menandatangani token JWT Service Account.');
            }

            $jwt = $signingInput . '.' . $this->base64UrlEncode($signature);

            $response = Http::asForm()
                ->timeout(20)
                ->post($creds['token_uri'] ?? self::TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

            if (! $response->successful()) {
                $err = $response->json('error_description') ?? $response->json('error') ?? $response->body();
                throw new RuntimeException("Gagal autentikasi Google OAuth2: {$err}");
            }

            $token = $response->json('access_token');
            if (! is_string($token) || $token === '') {
                throw new RuntimeException('Google OAuth2 tidak mengembalikan access_token.');
            }

            return $token;
        });
    }

    /**
     * Fetch Spreadsheet title and existing sheet tabs.
     *
     * @return array{title: string, sheets: array<string, int>}
     */
    public function getSpreadsheetMetadata(string $spreadsheetId): array
    {
        $token = $this->getAccessToken();
        $url = self::SHEETS_API_BASE . '/' . urlencode($spreadsheetId);

        $response = Http::withToken($token)
            ->timeout(20)
            ->get($url, [
                'fields' => 'properties.title,sheets.properties(sheetId,title)',
            ]);

        if (! $response->successful()) {
            $msg = $response->json('error.message') ?? $response->body();
            throw new RuntimeException("Gagal mengakses Google Spreadsheet: {$msg}");
        }

        $sheets = [];
        foreach ($response->json('sheets', []) as $sheet) {
            $title = $sheet['properties']['title'] ?? null;
            $sheetId = $sheet['properties']['sheetId'] ?? null;
            if (is_string($title) && is_int($sheetId)) {
                $sheets[$title] = $sheetId;
            }
        }

        return [
            'title' => (string) ($response->json('properties.title') ?? 'Spreadsheet'),
            'sheets' => $sheets,
        ];
    }

    /**
     * Replace contents of multiple sheets atomically: create missing sheets, clear old rows,
     * write scalar cells via RAW (preserving IMEIs & leading zeros), write image formulas via
     * USER_ENTERED on photo columns only, and format headers + photo row heights.
     *
     * @param  array<string, array<int, array<int, string|int|float|bool|null>>>  $sheetRowsMap
     * @param  array<string, array{col_index: int, formulas: array<int, string>}>  $imageColumns
     * @return array{title: string, sheets_synced: int, total_rows: int}
     */
    public function syncSheets(string $spreadsheetId, array $sheetRowsMap, array $imageColumns = []): array
    {
        $token = $this->getAccessToken();
        $meta = $this->getSpreadsheetMetadata($spreadsheetId);
        $existingSheets = $meta['sheets'];

        // 1. Create any missing sheets
        $addRequests = [];
        foreach (array_keys($sheetRowsMap) as $title) {
            if (! array_key_exists($title, $existingSheets)) {
                $addRequests[] = [
                    'addSheet' => [
                        'properties' => [
                            'title' => $title,
                        ],
                    ],
                ];
            }
        }

        if (! empty($addRequests)) {
            $this->batchUpdateSpreadsheet($spreadsheetId, $token, $addRequests);
            $meta = $this->getSpreadsheetMetadata($spreadsheetId);
            $existingSheets = $meta['sheets'];
        }

        // 2. Clear existing cell values in target tabs so removed records don't leave trailing rows
        $rangesToClear = array_map(
            fn (string $title) => $this->quoteSheetRange($title, 'A:ZZ'),
            array_keys($sheetRowsMap)
        );

        $clearResponse = Http::withToken($token)
            ->timeout(30)
            ->post(self::SHEETS_API_BASE . '/' . urlencode($spreadsheetId) . '/values:batchClear', [
                'ranges' => $rangesToClear,
            ]);

        if (! $clearResponse->successful()) {
            $msg = $clearResponse->json('error.message') ?? $clearResponse->body();
            throw new RuntimeException("Gagal membersihkan isi sheet lama: {$msg}");
        }

        // 3. Batch write all scalar rows using RAW so IMEIs/leading-zero phones stay exact strings
        $valueData = [];
        $totalRows = 0;
        foreach ($sheetRowsMap as $title => $rows) {
            $normalizedRows = array_map(
                fn (array $row) => array_map(fn ($cell) => $cell ?? '', $row),
                $rows
            );
            $totalRows += count($normalizedRows);
            $valueData[] = [
                'range' => $this->quoteSheetRange($title, 'A1'),
                'majorDimension' => 'ROWS',
                'values' => $normalizedRows,
            ];
        }

        $writeResponse = Http::withToken($token)
            ->timeout(45)
            ->post(self::SHEETS_API_BASE . '/' . urlencode($spreadsheetId) . '/values:batchUpdate', [
                'valueInputOption' => 'RAW',
                'data' => $valueData,
            ]);

        if (! $writeResponse->successful()) {
            $msg = $writeResponse->json('error.message') ?? $writeResponse->body();
            throw new RuntimeException("Gagal menulis data ke Google Sheets: {$msg}");
        }

        // 3b. Write =IMAGE(...) formulas strictly on photo preview columns using USER_ENTERED
        $formulaData = [];
        foreach ($imageColumns as $title => $cfg) {
            $formulas = $cfg['formulas'] ?? [];
            if (empty($formulas)) {
                continue;
            }
            $colLetter = $this->colIndexToLetter((int) $cfg['col_index']);
            $endRow = 1 + count($formulas);
            $formulaData[] = [
                'range' => $this->quoteSheetRange($title, "{$colLetter}2:{$colLetter}{$endRow}"),
                'majorDimension' => 'ROWS',
                'values' => array_map(fn (string $f) => [$f], array_values($formulas)),
            ];
        }

        if (! empty($formulaData)) {
            $formulaResponse = Http::withToken($token)
                ->timeout(30)
                ->post(self::SHEETS_API_BASE . '/' . urlencode($spreadsheetId) . '/values:batchUpdate', [
                    'valueInputOption' => 'USER_ENTERED',
                    'data' => $formulaData,
                ]);

            if (! $formulaResponse->successful()) {
                $msg = $formulaResponse->json('error.message') ?? $formulaResponse->body();
                throw new RuntimeException("Gagal menulis formula gambar ke Google Sheets: {$msg}");
            }
        }

        // 4. Freeze top header row, style header dark slate + white bold text, auto-resize columns, and size photo cells
        $formatRequests = [];
        foreach ($sheetRowsMap as $title => $rows) {
            $sheetId = $existingSheets[$title] ?? null;
            if (! is_int($sheetId)) {
                continue;
            }
            $colCount = max(1, count($rows[0] ?? []));

            $formatRequests[] = [
                'updateSheetProperties' => [
                    'properties' => [
                        'sheetId' => $sheetId,
                        'gridProperties' => [
                            'frozenRowCount' => 1,
                        ],
                    ],
                    'fields' => 'gridProperties.frozenRowCount',
                ],
            ];

            $formatRequests[] = [
                'repeatCell' => [
                    'range' => [
                        'sheetId' => $sheetId,
                        'startRowIndex' => 0,
                        'endRowIndex' => 1,
                        'startColumnIndex' => 0,
                        'endColumnIndex' => $colCount,
                    ],
                    'cell' => [
                        'userEnteredFormat' => [
                            'backgroundColor' => ['red' => 0.07, 'green' => 0.09, 'blue' => 0.15],
                            'textFormat' => [
                                'foregroundColor' => ['red' => 1.0, 'green' => 1.0, 'blue' => 1.0],
                                'bold' => true,
                                'fontSize' => 10,
                            ],
                            'verticalAlignment' => 'MIDDLE',
                        ],
                    ],
                    'fields' => 'userEnteredFormat(backgroundColor,textFormat,verticalAlignment)',
                ],
            ];

            $formatRequests[] = [
                'autoResizeDimensions' => [
                    'dimensions' => [
                        'sheetId' => $sheetId,
                        'dimension' => 'COLUMNS',
                        'startIndex' => 0,
                        'endIndex' => $colCount,
                    ],
                ],
            ];

            if (isset($imageColumns[$title]) && count($rows) > 1) {
                $imgColIdx = (int) $imageColumns[$title]['col_index'];
                $formatRequests[] = [
                    'updateDimensionProperties' => [
                        'range' => [
                            'sheetId' => $sheetId,
                            'dimension' => 'COLUMNS',
                            'startIndex' => $imgColIdx,
                            'endIndex' => $imgColIdx + 1,
                        ],
                        'properties' => ['pixelSize' => 140],
                        'fields' => 'pixelSize',
                    ],
                ];
                $formatRequests[] = [
                    'updateDimensionProperties' => [
                        'range' => [
                            'sheetId' => $sheetId,
                            'dimension' => 'ROWS',
                            'startIndex' => 1,
                            'endIndex' => count($rows),
                        ],
                        'properties' => ['pixelSize' => 96],
                        'fields' => 'pixelSize',
                    ],
                ];
            }
        }

        if (! empty($formatRequests)) {
            $this->batchUpdateSpreadsheet($spreadsheetId, $token, $formatRequests);
        }

        return [
            'title' => $meta['title'],
            'sheets_synced' => count($sheetRowsMap),
            'total_rows' => $totalRows,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $requests
     */
    private function batchUpdateSpreadsheet(string $spreadsheetId, string $token, array $requests): void
    {
        $response = Http::withToken($token)
            ->timeout(30)
            ->post(self::SHEETS_API_BASE . '/' . urlencode($spreadsheetId) . ':batchUpdate', [
                'requests' => $requests,
            ]);

        if (! $response->successful()) {
            $msg = $response->json('error.message') ?? $response->body();
            throw new RuntimeException("Gagal memperbarui struktur/format Google Sheets: {$msg}");
        }
    }

    private function colIndexToLetter(int $index): string
    {
        $letter = '';
        $n = $index + 1;
        while ($n > 0) {
            $mod = ($n - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $n = intdiv($n - 1, 26);
        }

        return $letter;
    }

    private function quoteSheetRange(string $title, string $range): string
    {
        $escapedTitle = str_replace("'", "''", $title);

        return "'{$escapedTitle}'!{$range}";
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
