<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\DB;

/** When the reporting tables were last rebuilt successfully (the "as of" time). */
class Freshness
{
    /** Unix seconds of the last successful refresh, or null if there has been none. */
    public static function asOf(): ?int
    {
        $t = DB::table('report_refresh_log')->where('status', 'ok')->max('finished_at');
        return $t === null ? null : (int) $t;
    }
}
