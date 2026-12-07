<?php

namespace Ushahidi\Addons\Reporting\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\ScheduleRunner;

/** "Run now" for a schedule; failures are recorded and retried by the cron run. */
class RunScheduleSendJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 900;

    private $sendId;

    public function __construct(int $sendId)
    {
        $this->sendId = $sendId;
    }

    public function handle(ReportAccess $access)
    {
        (new ScheduleRunner($access))->send($this->sendId, time());
    }
}
