<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Ushahidi\Addons\Reporting\Geo\Boundaries;
use Ushahidi\Tests\TestCase;

class BoundariesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Boundaries::useShapefile(null);
    }

    public function testLocatesPointsInDifferentCounties()
    {
        // Greater Monrovia, Montserrado: the small ring and the main body
        $this->assertSame(['Montserrado', 'Greater Monrovia'], Boundaries::locate(6.37, -10.76));
        $this->assertSame(['Montserrado', 'Greater Monrovia'], Boundaries::locate(6.30, -10.80));
        // Ganta area, Nimba
        $this->assertSame('Nimba', Boundaries::locate(7.24, -8.98)[0]);
        // Harper, Maryland
        $this->assertSame('Maryland', Boundaries::locate(4.38, -7.72)[0]);
    }

    public function testPointOutsideEveryPolygonIsUnplaced()
    {
        $this->assertSame(['', ''], Boundaries::locate(0.0, -30.0));
    }

    public function testAgreesWithTheExistingHelperOnSamplePoints()
    {
        foreach ([[6.37, -10.76], [7.24, -8.98], [4.38, -7.72], [6.9, -9.5]] as list($lat, $lng)) {
            $this->assertSame(
                \Ushahidi\Modules\V5\Helpers\GeoLookupHelper::lookup($lat, $lng),
                Boundaries::locate($lat, $lng),
                "($lat, $lng)"
            );
        }
    }

    public function testListsFifteenCounties()
    {
        $counties = Boundaries::counties();
        $this->assertCount(15, $counties);
        $this->assertContains('Montserrado', $counties);
    }

    public function testCanonicalNamesIgnoreCaseAndPunctuation()
    {
        $this->assertSame('Montserrado', Boundaries::canonicalCounty('  montserrado '));
        $this->assertSame('Greater Monrovia', Boundaries::canonicalDistrict('GREATER-MONROVIA'));
        $this->assertSame('', Boundaries::canonicalCounty('Atlantis'));
        $this->assertSame('', Boundaries::canonicalCounty(null));
    }

    public function testMissingShapefileGivesUnplacedNotAnError()
    {
        Boundaries::useShapefile('/nonexistent/County2');
        $this->assertSame(['', ''], Boundaries::locate(6.37, -10.76));
        $this->assertSame([], Boundaries::counties());
    }

    private function writeShapefile(array $features): string
    {
        $dir = sys_get_temp_dir() . '/boundaries_' . uniqid();
        mkdir($dir);
        $writer = new \Shapefile\ShapefileWriter($dir . '/County2.shp');
        $writer->setShapeType(\Shapefile\Shapefile::SHAPE_TYPE_POLYGON);
        $writer->addCharField('FIRST_CCNA');
        $writer->addCharField('DNAME');
        foreach ($features as list($county, $district, $rings)) {
            $polygon = new \Shapefile\Geometry\Polygon();
            foreach ($rings as $ring) {
                $points = [];
                foreach ($ring as list($x, $y)) {
                    $points[] = new \Shapefile\Geometry\Point($x, $y);
                }
                $polygon->addRing(new \Shapefile\Geometry\Linestring($points));
            }
            $polygon->setData('FIRST_CCNA', $county);
            $polygon->setData('DNAME', $district);
            $writer->writeRecord($polygon);
        }
        $writer = null;
        return $dir;
    }

    private function removeDir(string $dir): void
    {
        Boundaries::useShapefile(null);
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    public function testHoleFilledByAnotherDistrictGoesToThatDistrict()
    {
        $dir = $this->writeShapefile([
            ['A', 'Donut', [[[0, 0], [0, 10], [10, 10], [10, 0], [0, 0]], [[4, 4], [6, 4], [6, 6], [4, 6], [4, 4]]]],
            ['A', 'Filler', [[[4, 4], [4, 6], [6, 6], [6, 4], [4, 4]]]],
        ]);
        Boundaries::useShapefile($dir . '/County2');

        $this->assertSame(['A', 'Donut'], Boundaries::locate(2.0, 2.0));
        $this->assertSame(['A', 'Filler'], Boundaries::locate(5.0, 5.0));
        $this->assertSame(['', ''], Boundaries::locate(20.0, 20.0));
        $this->removeDir($dir);
    }

    public function testHoleNobodyClaimsFallsBackToTheEnclosingDistrict()
    {
        $dir = $this->writeShapefile([
            ['A', 'Donut', [[[0, 0], [0, 10], [10, 10], [10, 0], [0, 0]], [[4, 4], [6, 4], [6, 6], [4, 6], [4, 4]]]],
        ]);
        Boundaries::useShapefile($dir . '/County2');

        $this->assertSame(['A', 'Donut'], Boundaries::locate(5.0, 5.0));
        $this->removeDir($dir);
    }
}
