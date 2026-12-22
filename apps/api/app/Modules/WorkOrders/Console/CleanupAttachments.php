<?php

namespace App\Modules\WorkOrders\Console;

use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\StorageKey;
use App\Modules\WorkOrders\Jobs\CleanupCompanyAttachments;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * `attachments:cleanup` (hourly, BR-WO-42): finds the companies that have attachments to clean and queues ONE job for each. The command sees ids only:
 * the companies come from a function that answers with their ids and nothing else (`attachment_cleanup_companies`, which sees every row to say who
 * has something old) and from the bucket itself (the companies that have objects, for the files whose rows are already gone). What is cleaned, and
 * the tenant it is cleaned in, is the job's.
 */
class CleanupAttachments extends Command
{
    protected $signature = 'attachments:cleanup';

    protected $description = 'Queue the cleanup of attachments never confirmed, removed, stuck in verification or without a row, one job per company';

    public function handle(ObjectStore $store): int
    {
        $now = CarbonImmutable::now();
        $rows = DB::select('select company_id from attachment_cleanup_companies(?, ?)', [
            $now->subHours((int) config('serviceflow.files.cleanup.pending_ttl_hours'))->toIso8601String(),
            $now->subMinutes((int) config('serviceflow.files.cleanup.stuck_minutes'))->toIso8601String(),
        ]);

        $companies = array_map(fn (object $row): string => (string) $row->company_id, $rows);
        foreach ($store->foldersUnder(StorageKey::ROOT) as $folder) {
            if (Str::isUuid($folder)) {
                $companies[] = strtolower($folder);
            }
        }

        $companies = array_values(array_unique($companies));
        foreach ($companies as $companyId) {
            dispatch(new CleanupCompanyAttachments($companyId));
        }

        $this->info('Queued the cleanup of '.count($companies).' companies.');

        return self::SUCCESS;
    }
}
