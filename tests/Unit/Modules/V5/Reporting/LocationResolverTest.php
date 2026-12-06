<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Ushahidi\Addons\Reporting\Geo\Boundaries;
use Ushahidi\Addons\Reporting\Geo\LocationResolver;
use Ushahidi\Tests\TestCase;

class LocationResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Boundaries::useShapefile(null);
    }

    public function testPointWinsOverARecordedValueThatDisagrees()
    {
        $r = LocationResolver::resolve('Nimba', 'Garr-Bain', 6.37, -10.76);

        $this->assertSame(['Montserrado', 'Greater Monrovia', 'point'], [$r['county'], $r['district'], $r['source']]);
        $this->assertSame('Nimba', $r['recorded_county']);
    }

    public function testRecordedValueIsUsedWhenThereIsNoPoint()
    {
        $r = LocationResolver::resolve('river cess', 'Doedain', null, null);

        $this->assertSame('recorded', $r['source']);
        $this->assertSame('Rivercess', $r['county']);
    }

    public function testRecordedValueIsUsedWhenThePointIsOutsideLiberia()
    {
        $r = LocationResolver::resolve('Bong', '', 0.0, -30.0);

        $this->assertSame(['Bong', 'recorded'], [$r['county'], $r['source']]);
    }

    public function testUnknownNamesAndNoPointAreUnplaced()
    {
        $r = LocationResolver::resolve('Atlantis', '', null, null);

        $this->assertSame(['', '', 'none'], [$r['county'], $r['district'], $r['source']]);
        $this->assertSame('', LocationResolver::resolve('', '', null, null)['county']);
    }

    public function testRecordedFirstPrecedenceCanBeChosen()
    {
        $r = LocationResolver::resolve('Nimba', 'Garr-Bain', 6.37, -10.76, 'recorded');

        $this->assertSame(['Nimba', 'recorded'], [$r['county'], $r['source']]);
        // with nothing recorded it still falls back to the point
        $this->assertSame('point', LocationResolver::resolve('', '', 6.37, -10.76, 'recorded')['source']);
    }
}
