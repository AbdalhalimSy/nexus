<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\EmailDraft;
use App\Models\SendRequest;
use App\Services\Approvals\SendRequestService;
use App\Services\OAuth\McpOAuthServer;
use App\Services\SettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Housekeeping extends Command
{
    protected $signature = 'nexus:housekeeping';

    protected $description = 'Bounded maintenance: expire stale approvals, flag stuck sends, prune audit logs, expired cache rows and orphaned attachment files.';

    public function handle(SendRequestService $requests, SettingsService $settings): int
    {
        $swept = $requests->sweep();

        $retention = (int) $settings->get('audit_retention_days');
        $pruned = AuditLog::where('created_at', '<', now()->subDays($retention))->limit(5000)->delete();

        // The database cache store never deletes expired rows on its own.
        $cacheRows = DB::table(config('cache.stores.database.table', 'cache'))->where('expiration', '<', time())->limit(5000)->delete();

        $orphans = $this->pruneOrphanAttachments();
        $oauth = app(McpOAuthServer::class)->prune();

        $this->info(sprintf('Expired %d, stuck→uncertain %d, audit pruned %d, cache rows %d, orphan files %d, OAuth rows %d.', $swept['expired'], $swept['stuck'], $pruned, $cacheRows, $orphans, $oauth));

        return self::SUCCESS;
    }

    private function pruneOrphanAttachments(): int
    {
        $referenced = [];
        SendRequest::whereNotIn('status', ['sent'])->orWhere('updated_at', '>', now()->subDays(30))
            ->select('payload')->chunk(200, function ($rows) use (&$referenced) {
                foreach ($rows as $row) {
                    foreach ($row->payload['attachments'] ?? [] as $a) {
                        $referenced[$a['id'] ?? ''] = true;
                    }
                }
            });
        EmailDraft::whereNotNull('attachments')->select('attachments')->chunk(200, function ($rows) use (&$referenced) {
            foreach ($rows as $row) {
                foreach ($row->attachments ?? [] as $a) {
                    $referenced[$a['id'] ?? ''] = true;
                }
            }
        });

        $deleted = 0;
        $disk = Storage::disk('local');
        foreach (array_slice($disk->files('outbound'), 0, 2000) as $path) {
            $id = basename($path);
            if (! isset($referenced[$id]) && $disk->lastModified($path) < now()->subDay()->timestamp) {
                $disk->delete($path);
                $deleted++;
            }
        }

        return $deleted;
    }
}
