<?php

namespace Tests\Unit\Modules\V5\Reporting;

use PHPUnit\Framework\TestCase;
use Ushahidi\Addons\Reporting\Services\ResponseTimes;

/** Pure calculation tests: no database. */
class ResponseTimesTest extends TestCase
{
    const NOW = 2000000000;
    const H = 3600;
    private $targets = ['verify_hours' => 24, 'respond_hours' => 72];

    private function row($county, $hoursAgo, $status, $verifyAfterH = null, $respondAfterH = null)
    {
        $received = self::NOW - $hoursAgo * self::H;
        return (object) [
            'county' => $county, 'district' => '', 'received_at' => $received, 'incident_status' => $status,
            'verified_at' => $verifyAfterH === null ? null : $received + $verifyAfterH * self::H,
            'responded_at' => $respondAfterH === null ? null : $received + $respondAfterH * self::H,
        ];
    }

    private function summary(array $rows, $by = 'county')
    {
        return ResponseTimes::summarise($rows, $this->targets, self::NOW, $by);
    }

    public function testMedianAndShareWithinTargetOfMeasuredReports()
    {
        $s = $this->summary([
            $this->row('Nimba', 500, 'responded', 2, 10),
            $this->row('Nimba', 500, 'responded', 24, 80),   // exactly on target counts as within
            $this->row('Nimba', 500, 'responded', 50, 100),
            $this->row('Nimba', 500, 'unverified'),           // not measured, still waiting
        ]);
        $nimba = $s['rows'][0];
        $this->assertSame(4, $nimba['reports']);
        $this->assertSame(3, $nimba['verified']);
        $this->assertSame(24.0, $nimba['median_verify_hours']);
        $this->assertSame(66.7, $nimba['verify_within_target_percent']);
        $this->assertSame(80.0, $nimba['median_respond_hours']);
        $this->assertSame(33.3, $nimba['respond_within_target_percent']);
    }

    public function testNothingMeasuredGivesNullsNotZero()
    {
        $s = $this->summary([$this->row('Bong', 5, 'unverified')]);
        $this->assertSame(0, $s['rows'][0]['verified']);
        $this->assertNull($s['rows'][0]['median_verify_hours']);
        $this->assertNull($s['rows'][0]['verify_within_target_percent']);
    }

    public function testSkippedVerificationAndClockSkewAreHandledByTheTimestamps()
    {
        // jumped straight to responded: the query sets verified_at to the same moment
        $s = $this->summary([$this->row('Lofa', 100, 'responded', 30, 30)]);
        $this->assertSame(30.0, $s['rows'][0]['median_verify_hours']);
        $this->assertSame(30.0, $s['rows'][0]['median_respond_hours']);
        // a step stamped before the report was received is clamped to zero
        $early = $this->row('Lofa', 100, 'verified', -5);
        $this->assertSame(0.0, $this->summary([$early])['rows'][0]['median_verify_hours']);
    }

    public function testBacklogUsesCurrentStatusAndBands()
    {
        $s = $this->summary([
            $this->row('Nimba', 2, 'unverified'),                      // <1d
            $this->row('Nimba', 30, 'verification_in_progress'),       // 1-3d, overdue (>24h)
            $this->row('Nimba', 24 * 10, 'unverified'),                // 7-30d
            $this->row('Nimba', 24 * 40, 'unverified'),                // >30d
            $this->row('Nimba', 24 * 2, 'verified', 1),                // awaiting response, 1-3d, not overdue (<72h)
            $this->row('Nimba', 24 * 5, 'verified', 1),                // awaiting response, 3-7d, overdue
            $this->row('Nimba', 24 * 5, null),                         // no incident status: in neither
            $this->row('Nimba', 24 * 5, 'responded', 1, 2),
        ]);
        $this->assertSame(['lt_1d' => 1, 'd1_3' => 1, 'd3_7' => 0, 'd7_30' => 1, 'gt_30d' => 1], $s['backlog']['awaiting_verification']);
        $this->assertSame(['lt_1d' => 0, 'd1_3' => 1, 'd3_7' => 1, 'd7_30' => 0, 'gt_30d' => 0], $s['backlog']['awaiting_response']);
        $o = $s['overall'];
        $this->assertSame(4, $o['awaiting_verification']);
        $this->assertSame(3, $o['awaiting_verification_overdue']);
        $this->assertSame(2, $o['awaiting_response']);
        $this->assertSame(1, $o['awaiting_response_overdue']);
    }

    public function testBandBoundariesAreLowerInclusive()
    {
        $s = $this->summary([$this->row('A', 24, 'unverified'), $this->row('A', 72, 'unverified'), $this->row('A', 168, 'unverified'), $this->row('A', 720, 'unverified')]);
        $this->assertSame(['lt_1d' => 0, 'd1_3' => 1, 'd3_7' => 1, 'd7_30' => 1, 'gt_30d' => 1], $s['backlog']['awaiting_verification']);
    }

    public function testGroupingAndOverall()
    {
        $rows = [$this->row('Nimba', 50, 'verified', 5), $this->row('Nimba', 50, 'verified', 7), $this->row('Bong', 50, 'unverified')];
        $s = $this->summary($rows);
        $this->assertSame(['Nimba', 'Bong'], array_column($s['rows'], 'name'));
        $this->assertSame(3, $s['overall']['reports']);
        $none = $this->summary($rows, null);
        $this->assertCount(1, $none['rows']);
        $this->assertSame(6.0, $none['rows'][0]['median_verify_hours']);
    }
}
