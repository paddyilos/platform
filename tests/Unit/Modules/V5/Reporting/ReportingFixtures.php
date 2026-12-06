<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Row builders for reporting tests. Use inside a transaction (see the
 * setUp/tearDown of the tests using this trait).
 */
trait ReportingFixtures
{
    protected $pointAttributeId;

    protected function makeForm(string $name = 'Fixture form'): int
    {
        return DB::table('forms')->insertGetId([
            'name' => $name,
            'type' => 'report',
            'created' => time(),
            'base_language' => 'en',
        ]);
    }

    protected function pointAttribute(int $formId): int
    {
        if ($this->pointAttributeId) {
            return $this->pointAttributeId;
        }
        $stageId = DB::table('form_stages')->insertGetId([
            'form_id' => $formId,
            'label' => 'Main',
            'type' => 'post',
        ]);
        return $this->pointAttributeId = DB::table('form_attributes')->insertGetId([
            'key' => 'fixture-' . uniqid(),
            'label' => 'Location',
            'input' => 'location',
            'type' => 'point',
            'form_stage_id' => $stageId,
        ]);
    }

    protected function makeReport(array $attrs = []): int
    {
        return DB::table('posts')->insertGetId(array_merge([
            'type' => 'report',
            'title' => 'fixture report',
            'status' => 'published',
            'created' => time(),
            'locale' => 'en_US',
            'base_language' => 'en_US',
        ], $attrs));
    }

    protected function addPoint(int $postId, int $formId, float $lat, float $lng): void
    {
        DB::statement(
            'INSERT INTO post_point (post_id, form_attribute_id, value, created) VALUES (?, ?, ST_GeomFromText(?), ?)',
            [$postId, $this->pointAttribute($formId), sprintf('POINT(%F %F)', $lng, $lat), time()]
        );
    }

    protected function addSms(int $postId): int
    {
        return DB::table('messages')->insertGetId([
            'post_id' => $postId,
            'type' => 'sms',
            'direction' => 'incoming',
            'status' => 'received',
            'message' => 'fixture',
            'created' => time(),
        ]);
    }

    protected function makeTag(string $name): int
    {
        return DB::table('tags')->insertGetId([
            'tag' => $name . '-' . uniqid(),
            'slug' => 'fx-' . uniqid(),
            'type' => 'category',
            'created' => time(),
            'base_language' => 'en',
        ]);
    }
}
