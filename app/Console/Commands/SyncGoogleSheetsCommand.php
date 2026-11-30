<?php

namespace App\Console\Commands;

use App\Services\GoogleSheetsSyncService;
use Illuminate\Console\Command;
use Throwable;

class SyncGoogleSheetsCommand extends Command
{
    protected $signature = 'sheets:sync';

    protected $description = 'Synchronize all Yuni Counter ERP data tabs to Google Spreadsheet';

    public function handle(GoogleSheetsSyncService $syncService): int
    {
        if (! $syncService->isConfigured()) {
            $this->warn('Google Sheets belum dikonfigurasi (Service Account JSON atau Spreadsheet ID belum ada).');

            return self::FAILURE;
        }

        try {
            $result = $syncService->syncAll();
            $this->info("Synced {$result['sheets_synced']} tabs ({$result['total_rows']} rows) to \"{$result['title']}\" at {$result['synced_at']}.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Sync failed: ' . $e->getMessage());

            return self::FAILURE;
        }
    }
}
