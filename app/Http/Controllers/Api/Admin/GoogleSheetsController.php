<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\ExcelExportService;
use App\Services\GoogleSheetsClient;
use App\Services\GoogleSheetsSyncService;
use Illuminate\Http\Request;
use Throwable;

class GoogleSheetsController extends Controller
{
    public function status(GoogleSheetsClient $client, GoogleSheetsSyncService $syncService)
    {
        $spreadsheetId = $syncService->getSpreadsheetId();
        $lastSummaryRaw = Setting::get('google_sheets_last_summary', '');
        $lastSummary = is_string($lastSummaryRaw) && $lastSummaryRaw !== ''
            ? json_decode($lastSummaryRaw, true)
            : null;

        return response()->json([
            'data' => [
                'has_credentials' => $client->hasCredentials(),
                'service_account_email' => $client->getServiceAccountEmail(),
                'spreadsheet_id' => $spreadsheetId,
                'spreadsheet_url' => $spreadsheetId !== ''
                    ? "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/edit"
                    : null,
                'auto_sync' => $syncService->isAutoSyncEnabled(),
                'is_configured' => $syncService->isConfigured(),
                'last_synced_at' => Setting::get('google_sheets_last_synced_at', null),
                'last_error' => Setting::get('google_sheets_last_error', ''),
                'last_summary' => is_array($lastSummary) ? $lastSummary : null,
            ],
        ]);
    }

    public function saveConfig(
        Request $request,
        GoogleSheetsClient $client,
        GoogleSheetsSyncService $syncService
    ) {
        $data = $request->validate([
            'spreadsheet_id' => ['nullable', 'string', 'max:500'],
            'auto_sync' => ['nullable', 'boolean'],
            'credentials_file' => ['nullable', 'file', 'max:512'],
            'credentials_json' => ['nullable', 'string'],
        ]);

        try {
            $savedEmail = $client->getServiceAccountEmail();

            if ($request->hasFile('credentials_file')) {
                $content = file_get_contents($request->file('credentials_file')->getRealPath());
                $saved = $client->saveCredentialsJson((string) $content);
                $savedEmail = $saved['client_email'];
            } elseif (! empty($data['credentials_json'])) {
                $saved = $client->saveCredentialsJson((string) $data['credentials_json']);
                $savedEmail = $saved['client_email'];
            }

            if (array_key_exists('spreadsheet_id', $data)) {
                $extracted = GoogleSheetsClient::extractSpreadsheetId((string) ($data['spreadsheet_id'] ?? ''));
                Setting::set('google_sheets_spreadsheet_id', $extracted);
            }

            if ($request->has('auto_sync')) {
                Setting::set('google_sheets_auto_sync', $request->boolean('auto_sync') ? '1' : '0');
            }

            Setting::set('google_sheets_last_error', '');

            return response()->json([
                'message' => __('admin.sheets_config_saved'),
                'data' => [
                    'has_credentials' => $client->hasCredentials(),
                    'service_account_email' => $savedEmail,
                    'spreadsheet_id' => $syncService->getSpreadsheetId(),
                    'auto_sync' => $syncService->isAutoSyncEnabled(),
                    'is_configured' => $syncService->isConfigured(),
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function testConnection(Request $request, GoogleSheetsSyncService $syncService)
    {
        $request->validate([
            'spreadsheet_id' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $syncService->testConnection($request->input('spreadsheet_id'));

            return response()->json([
                'message' => __('admin.sheets_connected', ['title' => $result['title']]),
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function syncNow(GoogleSheetsSyncService $syncService, ActivityLogger $logger)
    {
        try {
            $result = $syncService->syncAll();

            $logger->log(
                module: 'system',
                action: 'sheets_synced',
                description: "Sinkronisasi manual Google Sheets ({$result['sheets_synced']} tab, {$result['total_rows']} baris)",
                subjectLabel: $result['title'] ?? 'Google Sheets',
                properties: [
                    'sheets_synced' => $result['sheets_synced'] ?? 0,
                    'total_rows' => $result['total_rows'] ?? 0,
                ],
            );

            return response()->json([
                'message' => __('admin.sheets_synced', [
                    'sheets' => $result['sheets_synced'],
                    'rows' => $result['total_rows'],
                    'title' => $result['title'],
                ]),
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function exportExcel(ExcelExportService $excelExport, ActivityLogger $logger)
    {
        $path = $excelExport->exportFullWorkbook();

        $logger->log(
            module: 'system',
            action: 'excel_exported',
            description: 'Mengunduh backup lengkap Excel (.xlsx)',
            subjectLabel: basename($path),
        );
        $filename = 'YuniCounter-ERP-' . now('Asia/Taipei')->format('Y-m-d_His') . '.xlsx';

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
