<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Jobs\GenerateExportJob;

/**
 * How PDF reports look: set in the UI, stored in report_settings. The logo
 * file sits in the private reports directory, which the web and task
 * containers share.
 */
class Branding
{
    const DEFAULT_TITLE = 'Situation report';
    const DEFAULT_COLOUR = '#1f3a5f';

    public static function get(): array
    {
        $saved = (array) ReportSettings::get('branding', []);
        return [
            'organisation' => ($saved['organisation'] ?? '') ?: self::siteName(),
            'title' => ($saved['title'] ?? '') ?: self::DEFAULT_TITLE,
            'colour' => preg_match('/^#[0-9a-fA-F]{6}$/', $saved['colour'] ?? '') ? $saved['colour'] : self::DEFAULT_COLOUR,
            'footer' => (string) ($saved['footer'] ?? ''),
        ];
    }

    public static function save(array $values): void
    {
        ReportSettings::set('branding', array_merge((array) ReportSettings::get('branding', []), $values));
    }

    public static function removeLogo(): void
    {
        $name = ((array) ReportSettings::get('branding', []))['logo'] ?? null;
        if ($name) {
            @unlink(GenerateExportJob::directory() . '/' . basename($name));
            self::save(['logo' => null]);
        }
    }

    /** The logo as a data: URI, so the PDF engine never fetches anything. */
    public static function logo(): ?string
    {
        $name = ((array) ReportSettings::get('branding', []))['logo'] ?? null;
        $path = $name ? GenerateExportJob::directory() . '/' . basename($name) : null;
        if (!$path || !is_file($path)) {
            return null;
        }
        $type = substr($path, -4) === '.png' ? 'image/png' : 'image/jpeg';
        return "data:$type;base64," . base64_encode(file_get_contents($path));
    }

    private static function siteName(): string
    {
        $value = DB::table('config')->where('group_name', 'site')->where('config_key', 'name')->value('config_value');
        $decoded = json_decode((string) $value, true);
        return (string) (is_string($decoded) ? $decoded : $value) ?: 'Early Warning System';
    }
}
