<?php

namespace Tests\Feature\Reporting;

use Mockery as M;
use RuntimeException;
use Ushahidi\Addons\Reporting\Services\AlertSender;
use Ushahidi\DataSource\Contracts\MessageStatus;
use Ushahidi\DataSource\Contracts\OutgoingDataSource;
use Ushahidi\Tests\TestCase;

/** The real sender with the log mail driver and a fake SMS gateway: nothing leaves. */
class AlertSenderTest extends TestCase
{
    private function gateways(array $enabled, string $status = MessageStatus::SENT)
    {
        $used = [];
        $manager = M::mock();
        $manager->shouldReceive('getEnabledSources')->andReturn($enabled);
        $manager->shouldReceive('getSource')->andReturnUsing(function ($name) use (&$used, $status) {
            $source = M::mock(OutgoingDataSource::class);
            $source->shouldReceive('getServices')->andReturn($name === 'email' ? ['email'] : ['sms']);
            $source->shouldReceive('send')->andReturnUsing(function () use (&$used, $name, $status) {
                $used[] = $name;
                return [$status, false];
            });
            return $source;
        });
        $this->app->instance('datasources', $manager);
        return function () use (&$used) {
            return $used;
        };
    }

    public function testSmsGoesThroughHttpSmsFirstAndSkipsSmsSync()
    {
        $used = $this->gateways(['email', 'smssync', 'twilio', 'httpsms']);
        (new AlertSender())->send('sms', '+231770000000', '', 'hello');
        $this->assertSame(['httpsms'], $used());
    }

    public function testNoDirectGatewayIsAnError()
    {
        $this->gateways(['email', 'smssync']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No SMS gateway');
        (new AlertSender())->send('sms', '+231770000000', '', 'hello');
    }

    public function testGatewayRefusalIsAnError()
    {
        $this->gateways(['httpsms'], MessageStatus::FAILED);
        $this->expectException(RuntimeException::class);
        (new AlertSender())->send('sms', '+231770000000', '', 'hello');
    }

    public function testEmailRendersWithTheMessage()
    {
        config(['mail.driver' => 'array']);
        $event = (object) [
            'district' => 'Kakata', 'county' => 'Margibi', 'category' => 'Security', 'report_count' => 7,
            'window_days' => 7, 'expected' => 1.5, 'started_at' => 1700000000,
        ];
        $message = AlertSender::spikeMessage($event);

        (new AlertSender())->send('email', 'fx@example.com', $message['subject'], $message['text']);

        $sent = app('mailer')->getSwiftMailer()->getTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame('Early warning: more reports in Kakata, Margibi', $sent[0]->getSubject());
        $this->assertStringContainsString('7 reports about Security in Kakata, Margibi', $sent[0]->getBody());
    }
}
