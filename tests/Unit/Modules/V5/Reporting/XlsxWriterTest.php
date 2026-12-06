<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Ushahidi\Addons\Reporting\Export\CellSafety;
use Ushahidi\Addons\Reporting\Export\XlsxWriter;
use Ushahidi\Tests\TestCase;

class XlsxWriterTest extends TestCase
{
    public function testColumnNames()
    {
        $this->assertSame('A', XlsxWriter::column(0));
        $this->assertSame('Z', XlsxWriter::column(25));
        $this->assertSame('AA', XlsxWriter::column(26));
        $this->assertSame('AZ', XlsxWriter::column(51));
        $this->assertSame('BA', XlsxWriter::column(52));
    }

    public function testWritesNumbersTextEscapesAndSkipsBlanks()
    {
        $path = tempnam(sys_get_temp_dir(), 'x') . '.xlsx';
        $w = new XlsxWriter($path);
        $w->addRow(['id', 'text'], true);
        $w->addRow([7, "a < b & \"c\" \x01 é", null, 'after blank']);
        $w->close();

        $zip = new \ZipArchive();
        $zip->open($path);
        $sheet = new \SimpleXMLElement($zip->getFromName('xl/worksheets/sheet1.xml'));
        $row = $sheet->sheetData->row[1];
        $this->assertSame('7', (string) $row->c[0]->v);
        $this->assertSame('a < b & "c"  é', (string) $row->c[1]->is->t); // control char dropped
        $this->assertSame('D2', (string) $row->c[2]['r']);               // blank cell leaves a gap
        $this->assertSame('1', (string) $sheet->sheetData->row[0]->c[0]['s']); // header style
        unlink($path);
    }

    public function testCellSafetyPrefixesFormulaStartsOnly()
    {
        $this->assertSame("'=SUM(A1)", CellSafety::clean('=SUM(A1)'));
        $this->assertSame("'@x", CellSafety::clean('@x'));
        $this->assertSame("'-1+1", CellSafety::clean('-1+1'));
        $this->assertSame('Nimba', CellSafety::clean('Nimba'));
        $this->assertSame(5, CellSafety::clean(5));
        $this->assertNull(CellSafety::clean(null));
    }
}
