<?php

namespace Ushahidi\Addons\Reporting\Geo;

use Shapefile\Geometry\MultiPolygon;
use Shapefile\ShapefileReader;

/**
 * Liberia county/district lookup for the reporting module.
 *
 * Unlike Modules\V5\Helpers\GeoLookupHelper (which re-reads the shapefile for
 * every call and ignores holes), this loads the County2 shapefile once per
 * process and keeps a bounding box per polygon.
 *
 * Containment is decided in two passes over all rings of each polygon,
 * ignoring the library's outer/inner labels (in this shapefile a district's
 * separate parts are stored as extra rings that the library labels "inner"):
 *   1. even-odd rule: disjoint parts count once, a true hole counts twice, so
 *      a hole filled by another district goes to that district;
 *   2. only if nothing matched, inside any ring of a district counts. Greater
 *      Monrovia has a 214-point ring inside its 1,483-point ring that no other
 *      district claims; without this pass reports there would be unplaced.
 * The old GeoLookupHelper only tests the ring labelled "outer", which for
 * Greater Monrovia is that small ring, so it misses most of the district.
 *
 * County2 holds one polygon feature per district (136), with the county name
 * in FIRST_CCNA and the district name in DNAME.
 */
class Boundaries
{
    /** @var array|null list of ['county','district','bbox','rings'] per polygon */
    private static $parts = null;

    /** @var string|null overrides the shapefile path (tests) */
    private static $path = null;

    /** @var array|null normalised name => canonical name */
    private static $countyNames = null;
    private static $districtNames = null;

    public static function useShapefile(?string $path): void
    {
        self::$path = $path;
        self::reset();
    }

    public static function reset(): void
    {
        self::$parts = null;
        self::$countyNames = null;
        self::$districtNames = null;
    }

    /**
     * @return array{0: string, 1: string} [$county, $district]; ['', ''] when
     *         the point is outside every polygon or the shapefile is missing.
     */
    public static function locate(float $lat, float $lng): array
    {
        $fallback = null;
        foreach (self::parts() as $part) {
            list($minX, $minY, $maxX, $maxY) = $part['bbox'];
            if ($lng < $minX || $lng > $maxX || $lat < $minY || $lat > $maxY) {
                continue;
            }
            $crossings = 0;
            foreach ($part['rings'] as $ring) {
                if (self::inRing($lng, $lat, $ring)) {
                    $crossings++;
                }
            }
            if ($crossings % 2 === 1) {
                return [$part['county'], $part['district']];
            }
            if ($crossings > 0 && $fallback === null) {
                $fallback = [$part['county'], $part['district']];
            }
        }
        return $fallback ?? ['', ''];
    }

    /** Sorted list of the county names in the shapefile. */
    public static function counties(): array
    {
        self::parts();
        $names = array_values(self::$countyNames);
        sort($names);
        return $names;
    }

    /** The shapefile's spelling of a county, or '' when it is not a known county. */
    public static function canonicalCounty(?string $name): string
    {
        self::parts();
        return self::$countyNames[self::normalise($name)] ?? '';
    }

    /** The shapefile's spelling of a district, or '' when it is not a known district. */
    public static function canonicalDistrict(?string $name): string
    {
        self::parts();
        return self::$districtNames[self::normalise($name)] ?? '';
    }

    private static function normalise(?string $name): string
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $name));
    }

    private static function parts(): array
    {
        if (self::$parts !== null) {
            return self::$parts;
        }
        self::$parts = [];
        self::$countyNames = [];
        self::$districtNames = [];

        $path = self::$path ?: storage_path('Shapefiles/liberia/County2');
        if (!file_exists($path . '.shp')) {
            return self::$parts;
        }

        try {
            $reader = new ShapefileReader($path);
            foreach ($reader as $geometry) {
                if ($geometry->isDeleted()) {
                    continue;
                }
                $county = trim((string) $geometry->getData('FIRST_CCNA'));
                $district = trim((string) $geometry->getData('DNAME'));
                self::$countyNames[self::normalise($county)] = $county;
                self::$districtNames[self::normalise($district)] = $district;

                $polygons = $geometry instanceof MultiPolygon ? $geometry->getPolygons() : [$geometry];
                foreach ($polygons as $polygon) {
                    $rings = [];
                    foreach ($polygon->getRings() as $ring) {
                        $rings[] = self::ring($ring);
                    }
                    if (!$rings) {
                        continue;
                    }
                    self::$parts[] = [
                        'county' => $county,
                        'district' => $district,
                        'bbox' => self::bbox(array_merge(...$rings)),
                        'rings' => $rings,
                    ];
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Reporting: could not read boundary shapefile: ' . $e->getMessage());
            self::$parts = [];
        }

        return self::$parts;
    }

    private static function ring($linestring): array
    {
        $ring = [];
        foreach ($linestring->getPoints() as $point) {
            $ring[] = [$point->getX(), $point->getY()];
        }
        return $ring;
    }

    private static function bbox(array $ring): array
    {
        $xs = array_column($ring, 0);
        $ys = array_column($ring, 1);
        return [min($xs), min($ys), max($xs), max($ys)];
    }

    private static function inRing(float $px, float $py, array $ring): bool
    {
        $n = count($ring);
        if ($n < 3) {
            return false;
        }
        $inside = false;
        $j = $n - 1;
        for ($i = 0; $i < $n; $i++) {
            list($xi, $yi) = $ring[$i];
            list($xj, $yj) = $ring[$j];
            if ((($yi > $py) !== ($yj > $py)) && ($px < ($xj - $xi) * ($py - $yi) / ($yj - $yi) + $xi)) {
                $inside = !$inside;
            }
            $j = $i;
        }
        return $inside;
    }
}
