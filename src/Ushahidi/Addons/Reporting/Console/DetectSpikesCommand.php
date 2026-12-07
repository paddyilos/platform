<?php

namespace Ushahidi\Addons\Reporting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\AlertRunner;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\SpikeDetector;

/** Refreshes the reporting tables, then raises, closes and retries spike alerts. */
class DetectSpikesCommand extends Command
{
    const LOCK = 'reporting_spikes';

    protected $signature = 'reporting:detect-spikes {--no-refresh : Use the reporting tables as they are}';

    protected $description = 'Check the early warning rules and send alerts';

    public function handle()
    {
        if ((int) DB::selectOne('SELECT GET_LOCK(?, 0) AS got', [self::LOCK])->got !== 1) {
            $this->line('Another detection run is in progress; skipping.');
            return 0;
        }

        try {
            if (!$this->option('no-refresh') && $this->call('reporting:refresh') !== 0) {
                $this->error('Refresh failed; not detecting on stale data.');
                return 1;
            }
            $done = (new AlertRunner(new SpikeDetector(new ReportAccess())))->run(time());
            $this->info("Alerts: {$done['new']} new, {$done['closed']} ended, {$done['retried']} deliveries retried");
            return 0;
        } finally {
            DB::select('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }
    }
}
