<?php

namespace Ushahidi\Addons\Reporting\Geo;

/**
 * Decides which county and district a report is counted under.
 *
 * Default rule: the map point first; if the report has no point, or the
 * point falls outside every district, the recorded county/district
 * (posts.mgmt_lev_1/2) when they are real names from the boundary file;
 * otherwise the report is unplaced. The order can be flipped with
 * $precedence = 'recorded' (the `location_precedence` report setting), because
 * on the migrated data about one report in five has a recorded place that
 * differs from its point.
 */
class LocationResolver
{
    const POINT = 'point';
    const RECORDED = 'recorded';
    const NONE = 'none';

    /**
     * @return array{county: string, district: string, source: string,
     *               recorded_county: string, recorded_district: string}
     *         recorded_* are the canonical spellings of what is stored on the
     *         post ('' when empty or not a known name).
     */
    public static function resolve(
        ?string $recordedCounty,
        ?string $recordedDistrict,
        $lat,
        $lng,
        string $precedence = self::POINT
    ): array {
        $recCounty = Boundaries::canonicalCounty($recordedCounty);
        $recDistrict = Boundaries::canonicalDistrict($recordedDistrict);

        $fromPoint = null;
        if ($lat !== null && $lng !== null) {
            list($county, $district) = Boundaries::locate((float) $lat, (float) $lng);
            if ($county !== '') {
                $fromPoint = self::result($county, $district, self::POINT, $recCounty, $recDistrict);
            }
        }
        $fromRecorded = null;
        if ($recCounty !== '' || $recDistrict !== '') {
            $fromRecorded = self::result($recCounty, $recDistrict, self::RECORDED, $recCounty, $recDistrict);
        }

        $order = $precedence === self::RECORDED ? [$fromRecorded, $fromPoint] : [$fromPoint, $fromRecorded];
        return $order[0] ?? $order[1] ?? self::result('', '', self::NONE, $recCounty, $recDistrict);
    }

    private static function result($county, $district, $source, $recCounty, $recDistrict): array
    {
        return [
            'county' => $county,
            'district' => $district,
            'source' => $source,
            'recorded_county' => $recCounty,
            'recorded_district' => $recDistrict,
        ];
    }
}
