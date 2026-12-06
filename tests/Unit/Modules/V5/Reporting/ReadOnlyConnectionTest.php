<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Tests\TestCase;

/**
 * Creates a SELECT-only database user with the server's root account, so it is
 * skipped unless REPORTING_TEST_ROOT_PASSWORD is set (local compose: "root").
 */
class ReadOnlyConnectionTest extends TestCase
{
    private $root;

    protected function setUp(): void
    {
        parent::setUp();
        $password = getenv('REPORTING_TEST_ROOT_PASSWORD');
        if ($password === false) {
            $this->markTestSkipped('REPORTING_TEST_ROOT_PASSWORD not set');
        }
        $c = config('database.connections.' . config('database.default'));
        $this->root = new \PDO("mysql:host={$c['host']};port={$c['port']}", 'root', $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db = $c['database'];
        $this->root->exec("CREATE USER IF NOT EXISTS 'ushahidi_ro_test'@'%' IDENTIFIED BY 'ro_test_pw'");
        $this->root->exec("GRANT SELECT ON `$db`.* TO 'ushahidi_ro_test'@'%'");
        config(['database.connections.reporting_ro.username' => 'ushahidi_ro_test']);
        config(['database.connections.reporting_ro.password' => 'ro_test_pw']);
        config(['database.connections.reporting_ro.username_is_read_only' => true]);
        DB::purge('reporting_ro');
    }

    protected function tearDown(): void
    {
        if ($this->root) {
            $this->root->exec("DROP USER IF EXISTS 'ushahidi_ro_test'@'%'");
        }
        DB::purge('reporting_ro');
        parent::tearDown();
    }

    public function testReadsWorkButWritesAreRefused()
    {
        $conn = (new ReportAccess())->connection();

        $this->assertIsNumeric($conn->table('report_post_facts')->count());

        $this->expectException(\Illuminate\Database\QueryException::class);
        $conn->table('report_settings')->insert(['key' => 'should_fail', 'value' => '1']);
    }

    public function testEveryWriteStatementKindIsRefused()
    {
        $conn = (new ReportAccess())->connection();
        foreach ([
            "DELETE FROM report_post_facts",
            "UPDATE posts SET title = 'x'",
            "DROP TABLE report_settings",
            "CREATE TABLE zz_ro_check (a int)",
        ] as $sql) {
            try {
                $conn->statement($sql);
                $this->fail("Statement was allowed: $sql");
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('denied', strtolower($e->getMessage()));
            }
        }
    }
}
