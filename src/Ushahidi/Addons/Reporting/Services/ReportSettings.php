<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\DB;

/** Small key/value store (table report_settings, JSON values). */
class ReportSettings
{
    public static function get(string $key, $default = null)
    {
        $value = DB::table('report_settings')->where('key', $key)->value('value');
        if ($value === null) {
            return $default;
        }
        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
    }

    public static function set(string $key, $value): void
    {
        DB::table('report_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
    }
}
