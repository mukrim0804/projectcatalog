<?php

namespace App\Console\Commands;

use App\Services\PosSandboxService;
use Illuminate\Console\Command;

class PrunePosSandboxesCommand extends Command
{
    protected $signature = 'pos:prune-sandboxes {--hours= : Override TTL hours before sandboxes are deleted}';

    protected $description = 'Prune expired or excess Zero-Auth POS sandbox rows to keep the database compact';

    public function handle(PosSandboxService $sandboxService): int
    {
        $hours = $this->option('hours') !== null
            ? max(1, (int) $this->option('hours'))
            : (int) config('pos.sandbox_ttl_hours', 24);

        $deleted = $sandboxService->pruneStaleSandboxes(force: true, ttlHours: $hours);

        $this->info("Pruned {$deleted} expired/excess sandbox(es) (TTL {$hours}h).");

        return self::SUCCESS;
    }
}
