<?php

namespace Ushahidi\Addons\Reporting\Export;

use Dompdf\Dompdf;
use Dompdf\Options;
use Ushahidi\Addons\Reporting\Services\Branding;

/**
 * Renders a situation report to a PDF file. The engine may not fetch anything
 * from the network or run PHP from the document.
 */
class SituationPdf
{
    public static function html(array $report): string
    {
        return view('reports/situation', [
            'r' => $report,
            'brand' => Branding::get(),
            'logo' => Branding::logo(),
        ])->render();
    }

    public static function write(array $report, string $path): void
    {
        $cache = storage_path('app/reports/.fontcache');
        if (!is_dir($cache)) {
            @mkdir($cache, 0750, true);
        }
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        if (is_writable($cache)) {
            $options->setFontCache($cache);
        }

        $pdf = new Dompdf($options);
        $pdf->loadHtml(self::html($report), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        $pdf->getCanvas()->page_text(
            500,
            815,
            'Page {PAGE_NUM} of {PAGE_COUNT}',
            $pdf->getFontMetrics()->getFont('DejaVu Sans'),
            8,
            [0.4, 0.4, 0.4]
        );

        if (file_put_contents($path, $pdf->output()) === false) {
            throw new \RuntimeException("Cannot write $path");
        }
    }
}
