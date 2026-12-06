<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Tests\TestCase;

class AssignLocationsCommandTest extends TestCase
{
    use ReportingFixtures;

    private $formId;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $this->formId = $this->makeForm();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function place(int $id): array
    {
        $p = DB::table('posts')->where('id', $id)->first();
        return [$p->mgmt_lev_1, $p->mgmt_lev_2, $p->updated];
    }

    public function testDryRunChangesNothing()
    {
        $id = $this->makeReport(['form_id' => $this->formId]);
        $this->addPoint($id, $this->formId, 7.24, -8.98);

        $this->artisan('reporting:assign-locations')->assertExitCode(0);

        $this->assertSame(['', '', null], $this->place($id));
    }

    public function testFillsEmptyValuesOnlyAndLeavesRecordedOnesAlone()
    {
        $empty = $this->makeReport(['form_id' => $this->formId, 'updated' => 123]);
        $this->addPoint($empty, $this->formId, 7.24, -8.98);
        $recorded = $this->makeReport(['form_id' => $this->formId, 'mgmt_lev_1' => 'Lofa', 'mgmt_lev_2' => 'Foya']);
        $this->addPoint($recorded, $this->formId, 7.24, -8.98);
        $noPoint = $this->makeReport(['form_id' => $this->formId]);
        $ocean = $this->makeReport(['form_id' => $this->formId]);
        $this->addPoint($ocean, $this->formId, 0.0, -30.0);

        $this->artisan('reporting:assign-locations', ['--apply' => true])->assertExitCode(0);

        $this->assertSame(['Nimba', 'Garr-Bain', 123], $this->place($empty)); // `updated` untouched
        $this->assertSame(['Lofa', 'Foya', null], $this->place($recorded));
        $this->assertSame(['', '', null], $this->place($noPoint));
        $this->assertSame(['', '', null], $this->place($ocean));
    }

    public function testRerunChangesNothingFurther()
    {
        $id = $this->makeReport(['form_id' => $this->formId]);
        $this->addPoint($id, $this->formId, 7.24, -8.98);

        $this->artisan('reporting:assign-locations', ['--apply' => true])->assertExitCode(0);
        $after = $this->place($id);
        $this->artisan('reporting:assign-locations', ['--apply' => true])->assertExitCode(0);

        $this->assertSame($after, $this->place($id));
    }
}
