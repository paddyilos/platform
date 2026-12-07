<?php

namespace Ushahidi\Addons\Reporting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\ScheduleRunner;

/** Sends the scheduled reports that are due and retries failed ones. */
class RunSchedulesCommand extends Command
{
    const LOCK = 'reporting_schedules';

    protected $signature = 'reporting:run-schedules';

    protected $description = 'Email the scheduled reports that are due';

    public function handle()
    {
        if ((int) DB::selectOne('SELECT GET_LOCK(?, 0) AS got', [self::LOCK])->got !== 1) {
            $this->line('Another run is in progress; skipping.');
            return 0;
        }
        try {
            $done = (new ScheduleRunner(new ReportAccess()))->run(time());
            $this->info("Schedules: {$done['due']} newly due, {$done['sent']} sent, {$done['failed']} failed");
            return 0;
        } finally {
            DB::select('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }
    }
}
