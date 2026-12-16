<?php

namespace App\Console\Commands;

use App\Services\DmsImporter;
use Illuminate\Console\Command;

class ImportDmsStock extends Command
{
    protected $signature = 'inventory:import-dms {--url= : DMS base URL (default: DMS_BASE_URL)}';

    protected $description = 'Import stock from the dealer management system (upsert by VIN)';

    public function handle(DmsImporter $importer): int
    {
        $url = $this->option('url') ?: config('inventory.dms.base_url');
        if (! $url) {
            $this->warn('No DMS configured (set DMS_BASE_URL); nothing to import.');

            return self::SUCCESS;
        }
        try {
            $t = $importer->run($url, (int) config('inventory.dms.timeout_seconds'));
        } catch (\Throwable $e) {
            $this->error('DMS import failed: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('DMS import: %d created, %d updated, %d sold, %d unchanged, %d skipped.',
            $t['created'], $t['updated'], $t['sold'], $t['unchanged'], $t['skipped']));

        return self::SUCCESS;
    }
}
