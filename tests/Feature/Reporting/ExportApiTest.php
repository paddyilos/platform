<?php

namespace Tests\Feature\Reporting;

use Illuminate\Support\Facades\DB;
use Tests\Unit\Modules\V5\Reporting\ReportingFixtures;
use Ushahidi\Addons\Reporting\Jobs\GenerateExportJob;
use Ushahidi\Addons\Reporting\Services\FactsBuilder;
use Ushahidi\Addons\Reporting\Services\ReportSettings;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (ushahidi_test, see REPORTING.md). The export job
 * reads on a second connection, so fixtures must be committed: no wrapping
 * transaction; everything created here is removed in tearDown.
 */
class ExportApiTest extends TestCase
{
    use ReportingFixtures;

    private $formId;
    private $users = [];
    private $roles = [];
    private $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->formId = $this->makeForm('Export fixture');
        ReportSettings::set('imported_form_ids', []);
        ReportSettings::set('location_precedence', 'point');
    }

    protected function tearDown(): void
    {
        DB::table('posts')->where('form_id', $this->formId)->delete();
        DB::table('forms')->where('id', $this->formId)->delete();
        DB::table('report_runs')->whereIn('user_id', array_merge([1], $this->users))->delete();
        DB::table('report_access_log')->whereIn('user_id', array_merge([1], $this->users))->delete();
        DB::table('users')->whereIn('id', $this->users)->delete();
        DB::table('roles_permissions')->whereIn('role', $this->roles)->delete();
        DB::table('roles')->whereIn('name', $this->roles)->delete();
        (new FactsBuilder());
        DB::table('report_post_facts')->where('form_id', $this->formId)->delete();
        foreach (glob(GenerateExportJob::directory() . '/*') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function admin()
    {
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');
    }

    private function analyst(string $permission = 'Access analysis'): int
    {
        $role = 'fx_role_' . uniqid();
        DB::table('roles')->insert(['name' => $role, 'display_name' => $role, 'description' => 'fixture', 'protected' => 0]);
        $this->roles[] = $role;
        if ($permission) {
            DB::table('roles_permissions')->insert(['role' => $role, 'permission' => $permission]);
        }
        $id = DB::table('users')->insertGetId([
            'email' => 'export-test-' . uniqid() . '@example.com', 'realname' => 'Export Test',
            'password' => 'x', 'role' => $role, 'created' => time(),
        ]);
        $this->users[] = $id;
        $this->actingAs(new GenericUser(['id' => $id, 'role' => $role]), 'api');
        return $id;
    }

    private function reports(int $n, array $extra = []): void
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = array_merge([
                'type' => 'report', 'title' => 'phone +231770000000', 'content' => 'secret narrative',
                'author_email' => 'reporter@example.com', 'status' => 'published', 'created' => time(),
                'locale' => 'en_US', 'base_language' => 'en_US', 'form_id' => $this->formId,
            ], $extra);
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('posts')->insert($chunk);
        }
        $this->rebuild();
    }

    private function rebuild(): void
    {
        $this->artisan('reporting:refresh')->assertExitCode(0);
    }

    private function runExport(string $format, array $body = []): array
    {
        $response = $this->postJson('/api/v5/reports/exports', ['format' => $format] + $body)->assertStatus(202);
        $id = $response->json('id');
        $run = $this->getJson("/api/v5/reports/runs/$id")->assertStatus(200)->json();
        return $run;
    }

    private function csvLines(int $runId): array
    {
        $content = $this->get("/api/v5/reports/runs/$runId/download")->assertStatus(200)->baseResponse->getFile()->getContent();
        return array_values(array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $content))));
    }

    public function testRequiresLoginAndPermission()
    {
        $this->postJson('/api/v5/reports/exports', ['format' => 'csv'])->assertStatus(401);

        $this->analyst('');
        $this->postJson('/api/v5/reports/exports', ['format' => 'csv'])->assertStatus(403);
    }

    public function testRejectsAnUnknownFormatOrFilter()
    {
        $this->admin();
        $this->postJson('/api/v5/reports/exports', ['format' => 'docx'])->assertStatus(422);
        $this->postJson('/api/v5/reports/exports', ['format' => 'csv', 'filters' => ['channel' => 'pigeon']])->assertStatus(422);
    }

    public function testCsvExportCompletesWithTheExpectedRowsAndNoPersonalData()
    {
        $this->admin();
        $this->reports(3);
        $this->reports(1, ['status' => 'archived']);

        $run = $this->runExport('csv', ['filters' => ['form_id' => $this->formId]]);

        $this->assertSame('done', $run['status']);
        $this->assertSame(3, $run['row_count']);
        $lines = $this->csvLines($run['id']);
        $this->assertCount(4, $lines);
        $this->assertSame('post_id,survey,received_at,occurred_at,county,district,location_source,channel,status,incident_status,categories', $lines[0]);
        $all = implode("\n", $lines);
        foreach (['+231770000000', 'secret narrative', 'reporter@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function testExportIsNotCappedAtThreeThousandRows()
    {
        $this->admin();
        $this->reports(3100);

        $run = $this->runExport('csv', ['filters' => ['form_id' => $this->formId]]);

        $this->assertSame(3100, $run['row_count']);
        $this->assertCount(3101, $this->csvLines($run['id']));
    }

    public function testXlsxExportIsAValidWorkbookWithOneRowPerReport()
    {
        $this->admin();
        $this->reports(5);

        $run = $this->runExport('xlsx', ['filters' => ['form_id' => $this->formId]]);

        $this->assertSame('done', $run['status']);
        $file = $this->get("/api/v5/reports/runs/{$run['id']}/download")->assertStatus(200)->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        foreach (['[Content_Types].xml', 'xl/workbook.xml', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'] as $part) {
            $this->assertNotFalse($zip->getFromName($part), "$part missing");
        }
        $sheet = new \SimpleXMLElement($zip->getFromName('xl/worksheets/sheet1.xml'));
        $this->assertCount(6, $sheet->sheetData->row); // header + 5
        $this->assertSame('post_id', (string) $sheet->sheetData->row[0]->c[0]->is->t);
        $this->assertSame('Export fixture', (string) $sheet->sheetData->row[1]->c[1]->is->t);
    }

    public function testFormulaLookingTextIsNeutralised()
    {
        $this->admin();
        $this->reports(1);
        $tag = $this->makeTag('=HYPERLINK("http://evil")');
        $post = DB::table('posts')->where('form_id', $this->formId)->value('id');
        $this->pointAttribute($this->formId);
        $attr = DB::table('form_attributes')->insertGetId([
            'key' => 'fx-tags-' . uniqid(), 'label' => 'Type', 'input' => 'tags', 'type' => 'tags',
            'form_stage_id' => DB::table('form_attributes')->where('id', $this->pointAttributeId)->value('form_stage_id'),
        ]);
        DB::table('posts_tags')->insert(['post_id' => $post, 'tag_id' => $tag, 'form_attribute_id' => $attr, 'created' => time()]);
        $this->rebuild();

        $run = $this->runExport('csv', ['filters' => ['form_id' => $this->formId]]);

        $this->assertStringContainsString("'=HYPERLINK", implode("\n", $this->csvLines($run['id'])));
        DB::table('posts_tags')->where('post_id', $post)->delete();
        DB::table('tags')->where('id', $tag)->delete();
    }

    public function testAnotherUserCannotSeeOrDownloadMyRun()
    {
        $this->analyst();
        $this->reports(1);
        $run = $this->runExport('csv', ['filters' => ['form_id' => $this->formId]]);

        $this->analyst();
        $this->getJson("/api/v5/reports/runs/{$run['id']}")->assertStatus(404);
        $this->get("/api/v5/reports/runs/{$run['id']}/download")->assertStatus(404);
        $this->assertSame([], $this->getJson('/api/v5/reports/runs')->json('results'));

        $this->admin();
        $this->getJson("/api/v5/reports/runs/{$run['id']}")->assertStatus(200);
    }

    public function testAnalysisTemplateFiltersAreApplied()
    {
        $this->admin();
        $this->reports(2, ['status' => 'draft']);
        $this->reports(3, ['status' => 'published']);
        $templateId = DB::table('analysis_templates')->insertGetId([
            'name' => 'fixture template', 'user_id' => 1, 'form_id' => $this->formId,
            'status_filter' => json_encode(['draft']), 'created' => time(), 'updated' => time(),
        ]);

        $run = $this->runExport('csv', ['analysis_template_id' => $templateId]);
        DB::table('analysis_templates')->where('id', $templateId)->delete();

        $this->assertSame(2, $run['row_count']);
    }

    public function testAFailedExportIsRecordedAsFailed()
    {
        $this->admin();
        $id = DB::table('report_runs')->insertGetId([
            'user_id' => 1, 'type' => 'export', 'format' => 'csv',
            'params' => json_encode(['filters' => ['channel' => ['bogus']]]),
            'status' => 'queued', 'created_at' => time(),
        ]);

        try {
            GenerateExportJob::dispatch($id);
            $this->fail('expected the job to throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('bogus', $e->getMessage());
        }

        $run = $this->getJson("/api/v5/reports/runs/$id")->assertStatus(200)->json();
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString('bogus', $run['error']);
        $this->get("/api/v5/reports/runs/$id/download")->assertStatus(404);
    }

    public function testExportsAreLoggedForReview()
    {
        $this->admin();
        $this->reports(1);
        $before = DB::table('report_access_log')->where('action', 'export')->count();

        $run = $this->runExport('csv', ['filters' => ['form_id' => $this->formId]]);

        $this->assertSame($before + 1, DB::table('report_access_log')->where('action', 'export')->count());
        $this->assertSame(1, (int) DB::table('report_access_log')->orderByDesc('id')->value('row_count'));
    }
}
