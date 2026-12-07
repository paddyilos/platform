<?php

namespace Ushahidi\Addons\Reporting\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\AlertRunner;
use Ushahidi\Addons\Reporting\Services\AlertSender;

/**
 * Sends one row of alert_deliveries and records the outcome. Failures are
 * recorded, not thrown: reporting:detect-spikes retries them.
 */
class SendAlertJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 60;

    private $deliveryId;

    public function __construct(int $deliveryId)
    {
        $this->deliveryId = $deliveryId;
    }

    public function handle(AlertSender $sender)
    {
        $delivery = DB::table('alert_deliveries')->where('id', $this->deliveryId)->first();
        if (!$delivery || $delivery->status === 'sent' || $delivery->attempts >= AlertRunner::MAX_ATTEMPTS) {
            return;
        }
        // claim it, so a job queued twice sends once
        $claimed = DB::table('alert_deliveries')
            ->where('id', $delivery->id)->where('attempts', $delivery->attempts)->where('status', '<>', 'sent')
            ->update(['status' => 'sending', 'attempts' => $delivery->attempts + 1, 'updated_at' => time()]);
        $event = DB::table('alert_events')->where('id', $delivery->event_id)->first();
        if (!$claimed || !$event) {
            return;
        }

        try {
            $message = AlertSender::spikeMessage($event);
            $sender->send($delivery->channel, $delivery->address, $message['subject'], $message['text']);
            $result = ['status' => 'sent', 'error' => null, 'sent_at' => time()];
        } catch (\Throwable $e) {
            \Log::warning("Alert delivery {$delivery->id} failed: " . $e->getMessage());
            $result = ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)];
        }
        DB::table('alert_deliveries')->where('id', $delivery->id)->update($result + ['updated_at' => time()]);
    }
}
