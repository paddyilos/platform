<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\FactsBuilder;
use Ushahidi\Addons\Reporting\Services\ReportSettings;
use Ushahidi\Tests\TestCase;

class FactsBuilderTest extends TestCase
{
    use ReportingFixtures;

    private $web;
    private $historic;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $this->web = $this->makeForm('Incident Reports (fixture)');
        $this->historic = $this->makeForm('Incident Reports (fixture 2018-2022)');
        ReportSettings::set('imported_form_ids', [$this->historic]);
        ReportSettings::set('location_precedence', 'point');
        DB::table('report_post_facts')->delete();
        DB::table('report_post_categories')->delete();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function fact(int $id): ?array
    {
        $r = DB::table('report_post_facts')->where('post_id', $id)->first();
        return $r ? (array) $r : null;
    }

    public function testChannelIsSmsWhenAMessageIsLinkedImportedForHistoricSurveyElseWeb()
    {
        $sms = $this->makeReport(['form_id' => $this->web]);
        $this->addSms($sms);
        $imported = $this->makeReport(['form_id' => $this->historic]);
        $web = $this->makeReport(['form_id' => $this->web]);
        $noForm = $this->makeReport();
        $smsOnHistoric = $this->makeReport(['form_id' => $this->historic]);
        $this->addSms($smsOnHistoric);

        (new FactsBuilder())->build();

        $this->assertSame('sms', $this->fact($sms)['channel']);
        $this->assertSame('imported', $this->fact($imported)['channel']);
        $this->assertSame('web', $this->fact($web)['channel']);
        $this->assertSame('web', $this->fact($noForm)['channel']);
        $this->assertSame('sms', $this->fact($smsOnHistoric)['channel']);
    }

    public function testArchivedReportsAreKeptWithTheirStatusAndChildrenAreLeftOut()
    {
        $archived = $this->makeReport(['form_id' => $this->web, 'status' => 'archived']);
        $parent = $this->makeReport(['form_id' => $this->web]);
        $child = $this->makeReport(['form_id' => $this->web, 'parent_id' => $parent]);

        (new FactsBuilder())->build();

        $this->assertSame('archived', $this->fact($archived)['status']);
        $this->assertNotNull($this->fact($parent));
        $this->assertNull($this->fact($child));
    }

    public function testCountsMatchPostsAndNoPersonalFieldsAreStored()
    {
        $this->makeReport(['form_id' => $this->web, 'author_email' => 'reporter@example.com', 'title' => 'phone +231770000000']);
        $this->makeReport(['form_id' => $this->web]);

        $result = (new FactsBuilder())->build();

        $expected = DB::table('posts')->where('type', 'report')->whereNull('parent_id')->count();
        $this->assertSame($expected, $result['reports']);
        $this->assertSame($expected, DB::table('report_post_facts')->count());

        $columns = array_keys((array) DB::table('report_post_facts')->first());
        foreach (['title', 'content', 'author_email', 'author_realname', 'contact_id'] as $forbidden) {
            $this->assertNotContains($forbidden, $columns);
        }
    }

    public function testLocationFollowsThePointThenTheRecordedValue()
    {
        $point = $this->makeReport(['form_id' => $this->web, 'mgmt_lev_1' => 'Lofa', 'mgmt_lev_2' => 'Foya']);
        $this->addPoint($point, $this->web, 7.24, -8.98);
        $recorded = $this->makeReport(['form_id' => $this->web, 'mgmt_lev_1' => 'bong', 'mgmt_lev_2' => '']);
        $none = $this->makeReport(['form_id' => $this->web]);

        (new FactsBuilder())->build();

        $f = $this->fact($point);
        $this->assertSame(['Nimba', 'Garr-Bain', 'point', 'Lofa', 'Foya'],
            [$f['county'], $f['district'], $f['location_source'], $f['recorded_county'], $f['recorded_district']]);
        $f = $this->fact($recorded);
        $this->assertSame(['Bong', '', 'recorded'], [$f['county'], $f['district'], $f['location_source']]);
        $f = $this->fact($none);
        $this->assertSame(['', '', 'none'], [$f['county'], $f['district'], $f['location_source']]);
    }

    public function testPrecedenceSettingCanPreferTheRecordedValue()
    {
        ReportSettings::set('location_precedence', 'recorded');
        $id = $this->makeReport(['form_id' => $this->web, 'mgmt_lev_1' => 'Lofa', 'mgmt_lev_2' => 'Foya']);
        $this->addPoint($id, $this->web, 7.24, -8.98);

        (new FactsBuilder())->build();

        $this->assertSame(['Lofa', 'recorded'], [$this->fact($id)['county'], $this->fact($id)['location_source']]);
    }

    public function testOccurredAtUsesPostDateAndFallsBackToReceived()
    {
        $dated = $this->makeReport(['form_id' => $this->web, 'created' => 1700000000, 'post_date' => '2023-01-02 03:04:05']);
        $undated = $this->makeReport(['form_id' => $this->web, 'created' => 1700000000]);

        (new FactsBuilder())->build();

        $this->assertSame(strtotime('2023-01-02 03:04:05 UTC'), (int) $this->fact($dated)['occurred_at']);
        $this->assertSame(1700000000, (int) $this->fact($undated)['occurred_at']);
        $this->assertSame(1700000000, (int) $this->fact($dated)['received_at']);
    }

    public function testCategoriesAreCopiedOncePerReport()
    {
        $post = $this->makeReport(['form_id' => $this->web]);
        $tag = $this->makeTag('Fixture category');
        $this->pointAttribute($this->web);
        $stage = DB::table('form_attributes')->where('id', $this->pointAttributeId)->value('form_stage_id');
        // the same tag reached through two different survey fields must count once
        foreach (['a', 'b'] as $suffix) {
            $attr = DB::table('form_attributes')->insertGetId([
                'key' => "fx-tags-$suffix-" . uniqid(), 'label' => 'Type', 'input' => 'tags', 'type' => 'tags',
                'form_stage_id' => $stage,
            ]);
            DB::table('posts_tags')->insert([
                'post_id' => $post, 'tag_id' => $tag, 'form_attribute_id' => $attr, 'created' => time(),
            ]);
        }

        $result = (new FactsBuilder())->build();

        $rows = DB::table('report_post_categories')->where('post_id', $post)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($tag, (int) $rows[0]->tag_id);
        $this->assertGreaterThanOrEqual(1, $result['categories']);
    }
}
