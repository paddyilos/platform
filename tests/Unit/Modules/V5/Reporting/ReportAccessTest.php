<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\FactsBuilder;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\ReportFilters;
use Ushahidi\Addons\Reporting\Services\ReportSettings;
use Ushahidi\Tests\TestCase;

/**
 * Reads go through the default connection here so the rows created inside the
 * test transaction are visible; the read-only user is tested in
 * ReadOnlyConnectionTest.
 */
class ReportAccessTest extends TestCase
{
    use ReportingFixtures;

    private $formId;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $this->formId = $this->makeForm('Access fixture');
        ReportSettings::set('imported_form_ids', []);
        ReportSettings::set('location_precedence', 'point');
        DB::table('report_post_facts')->delete();
        DB::table('report_post_categories')->delete();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    /** ReportAccess that reads on the default connection (inside the transaction). */
    private function access(): ReportAccess
    {
        return new class extends ReportAccess {
            public function connection(): \Illuminate\Database\Connection
            {
                return DB::connection();
            }
        };
    }

    private function seedReports(): array
    {
        $a = $this->makeReport(['form_id' => $this->formId, 'status' => 'published', 'post_date' => '2026-03-10 12:00:00']);
        $this->addPoint($a, $this->formId, 7.24, -8.98);          // Nimba
        $b = $this->makeReport(['form_id' => $this->formId, 'status' => 'draft', 'post_date' => '2026-04-10 12:00:00']);
        $this->addPoint($b, $this->formId, 6.37, -10.76);         // Montserrado
        $this->addSms($b);
        $c = $this->makeReport(['form_id' => $this->formId, 'status' => 'archived', 'post_date' => '2026-04-11 12:00:00']);
        $d = $this->makeReport(['form_id' => $this->formId, 'status' => 'published', 'post_date' => '2026-04-12 12:00:00']); // unplaced
        (new FactsBuilder())->build();
        return compact('a', 'b', 'c', 'd');
    }

    private function ids(ReportFilters $f, ?array $counties = null): array
    {
        $ids = $this->access()->query($f, $counties)->pluck('f.post_id')->map('intval')->all();
        sort($ids);
        return $ids;
    }

    public function testArchivedAreExcludedByDefaultAndIncludedOnRequest()
    {
        $p = $this->seedReports();

        $this->assertSame([$p['a'], $p['b'], $p['d']], $this->ids(ReportFilters::fromArray([])));
        $this->assertSame([$p['a'], $p['b'], $p['c'], $p['d']], $this->ids(ReportFilters::fromArray(['include_archived' => 'true'])));
    }

    public function testFilters()
    {
        $p = $this->seedReports();

        $this->assertSame([$p['a']], $this->ids(ReportFilters::fromArray(['county' => 'Nimba'])));
        $this->assertSame([$p['b']], $this->ids(ReportFilters::fromArray(['channel' => 'sms'])));
        $this->assertSame([$p['b']], $this->ids(ReportFilters::fromArray(['status' => 'draft'])));
        $this->assertSame([$p['b'], $p['d']], $this->ids(ReportFilters::fromArray(['from' => '2026-04-01'])));
        $this->assertSame([$p['a']], $this->ids(ReportFilters::fromArray(['to' => '2026-03-10'])));
        $this->assertSame([$p['a'], $p['b']], $this->ids(ReportFilters::fromArray(['county' => 'Nimba,Montserrado'])));
    }

    public function testCountyScopeHidesOtherCountiesAndUnplacedReports()
    {
        $p = $this->seedReports();

        $this->assertSame([$p['a']], $this->ids(ReportFilters::fromArray([]), ['Nimba']));
        $this->assertSame([], $this->ids(ReportFilters::fromArray([]), []));
    }

    public function testBadFiltersAreRejected()
    {
        $this->expectException(\InvalidArgumentException::class);
        ReportFilters::fromArray(['channel' => 'carrier-pigeon']);
    }

    public function testExportRowsHaveExactlyTheWhitelistedColumnsAndNoPersonalData()
    {
        $id = $this->makeReport([
            'form_id' => $this->formId,
            'title' => 'caller +231770000000',
            'content' => 'secret narrative',
            'author_email' => 'reporter@example.com',
            'author_realname' => 'Jane Reporter',
        ]);
        (new FactsBuilder())->build();

        $rows = [];
        $count = $this->access()->eachExportRow(ReportFilters::fromArray([]), null, function ($row) use (&$rows) {
            $rows[] = $row;
        });

        $this->assertSame($count, count($rows));
        $mine = array_values(array_filter($rows, function ($r) use ($id) {
            return (int) $r['post_id'] === $id;
        }))[0];
        $this->assertSame(array_keys(ReportAccess::EXPORT_COLUMNS), array_keys($mine));
        $this->assertSame('Access fixture', $mine['survey']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $mine['received_at']);
        $dump = json_encode($mine);
        foreach (['+231770000000', 'secret narrative', 'reporter@example.com', 'Jane Reporter'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function testExportStreamsMoreThanOneChunk()
    {
        $rows = [];
        for ($i = 0; $i < 2105; $i++) {
            $rows[] = [
                'type' => 'report', 'title' => 'bulk', 'status' => 'published', 'created' => time(),
                'locale' => 'en_US', 'base_language' => 'en_US', 'form_id' => $this->formId,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('posts')->insert($chunk);
        }
        (new FactsBuilder())->build();
        $expected = DB::table('report_post_facts')->where('status', '<>', 'archived')->count();

        $seen = 0;
        $count = $this->access()->eachExportRow(ReportFilters::fromArray([]), null, function () use (&$seen) {
            $seen++;
        });

        $this->assertGreaterThan(2000, $expected);
        $this->assertSame($expected, $count);
        $this->assertSame($expected, $seen);
    }

    public function testLogRecordsWhoAndWhat()
    {
        $this->access()->log(1, 'export', ['county' => ['Nimba']], 12);

        $row = DB::table('report_access_log')->orderByDesc('id')->first();
        $this->assertSame(['export', 12, '{"county":["Nimba"]}'], [$row->action, (int) $row->row_count, $row->params]);
        $this->assertSame(1, (int) $row->user_id);
    }
}
