<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Ushahidi\DataSource\Contracts\MessageStatus;
use Ushahidi\DataSource\Contracts\MessageType;
use Ushahidi\DataSource\Contracts\OutgoingDataSource;

/**
 * Sends one alert message by email or SMS. Throws when it was not sent.
 * Messages carry counts, place names and the period only, never report text
 * or reporter details.
 */
class AlertSender
{
    /** Only queues messages for a phone to collect, so a direct send never leaves. */
    const NOT_DIRECT = ['smssync'];

    /** @return array{subject: string, text: string} */
    public static function spikeMessage($event): array
    {
        $place = "{$event->district}, {$event->county}";
        $about = $event->category ? " about {$event->category}" : '';
        return [
            'subject' => "Early warning: more reports in $place",
            'text' => sprintf(
                'PBO early warning: %d reports%s in %s in the last %d day(s). Usual number: about %s. As of %s UTC.',
                $event->report_count,
                $about,
                $place,
                $event->window_days,
                round($event->expected, 1),
                gmdate('j M Y H:i', $event->started_at)
            ),
        ];
    }

    public function send(string $channel, string $address, string $subject, string $text): void
    {
        $channel === 'email' ? $this->email($address, $subject, $text) : $this->sms($address, $text);
    }

    protected function email(string $address, string $subject, string $text): void
    {
        $url = rtrim((string) env('DEFAULT_CLIENT_URL', ''), '/');
        Mail::send(
            'emails/spike-alert',
            ['text' => $text, 'url' => $url ? "$url/reporting" : null],
            function ($message) use ($address, $subject) {
                $message->to($address)->subject($subject);
            }
        );
    }

    protected function sms(string $number, string $text): void
    {
        $manager = app('datasources');
        $names = $manager->getEnabledSources();
        // prefer the gateway this deployment uses when several are switched on
        usort($names, function ($a, $b) {
            return ($b === 'httpsms') <=> ($a === 'httpsms');
        });

        foreach ($names as $name) {
            if (in_array($name, self::NOT_DIRECT, true)) {
                continue;
            }
            $source = $manager->getSource($name);
            if (!$source instanceof OutgoingDataSource || !in_array(MessageType::SMS, $source->getServices(), true)) {
                continue;
            }
            list($status) = $source->send($number, $text);
            if ($status !== MessageStatus::SENT) {
                throw new RuntimeException("The $name gateway did not send the message (status $status)");
            }
            return;
        }

        throw new RuntimeException('No SMS gateway that sends directly is switched on (Settings > Data sources)');
    }
}
