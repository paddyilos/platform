<?php

/**
 * Unit tests for Lumen implementation of Ushahidi\Core\Tool\Mailer
 *
 * @author     Ushahidi Team <team@ushahidi.com>
 * @copyright  2013 Ushahidi
 * @license    https://www.gnu.org/licenses/agpl-3.0.html GNU Affero General Public License Version 3 (AGPL3)
 */

namespace Ushahidi\Tests\Unit\Core\Tool;

use Mockery as M;
use Ushahidi\Tests\TestCase;
use Ushahidi\Core\Tool\Mailer;
use Ushahidi\Modules\V5\Models\Config;
use Ushahidi\Tests\DatabaseTransactions;

/**
 * @backupGlobals disabled
 * @preserveGlobalState disabled
 */
class MailerTest extends TestCase
{
    use DatabaseTransactions;

    public function testSend()
    {
        config([
            'mail.pretend' => true,
        ]);

        // Mailer reads the site details from the config table
        foreach ([
            'name' => 'The Site',
            'email' => 'siteemail@site.com',
            'client_url' => 'https://site.com',
        ] as $key => $value) {
            Config::updateOrCreate(
                ['group_name' => 'site', 'config_key' => $key],
                ['config_value' => json_encode($value)]
            );
        }

        $illuminateMailer = M::spy(app('mailer'));

        $mailer = new Mailer(
            $illuminateMailer
        );

        $code = 'abc123';
        $mailer->send('noone@ushahidi.com', 'Resetpassword', [
            'code' => $code,
            'user_name' => 'No One',
            'string' => base64_encode($code),
            'duration' => 30,
        ]);

        $illuminateMailer->shouldHaveReceived('send')
            ->once()
            ->with(
                'emails/forgot-password',
                M::on(function ($data) {
                    $this->assertArrayHasKey('site_name', $data);
                    $this->assertArrayHasKey('reset_code', $data);
                    $this->assertArrayHasKey('client_url', $data);

                    return true;
                }),
                M::on(function (\Closure $closure) {
                    $mock = M::mock('Illuminate\Mailer\Message');
                    $mock->shouldReceive('to')->once()->with('noone@ushahidi.com')
                         ->andReturn($mock); // simulate the chaining
                    $mock->shouldReceive('from')->once()->with('siteemail@site.com', 'The Site')
                         ->andReturn($mock); // simulate the chaining
                    $mock->shouldReceive('subject')->once()->with('The Site: Password reset')
                         ->andReturn($mock); // simulate the chaining

                    $closure($mock);

                    return true;
                })
            );
    }
}
