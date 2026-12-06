<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\DB;

/**
 * Which counties a user may see in reports, exports and status history.
 *
 * A role listed in report_role_regions sees only those counties; a role with
 * no rows sees all of them; admin always sees all. Reports that could not be
 * placed in any county are hidden from a restricted user, because they cannot
 * be attributed to the user's area.
 *
 * This scopes the Reporting module only. The existing Analysis pages and the
 * main feed are unchanged.
 */
class RegionScope
{
    /** @return string[]|null null = every county */
    public static function countiesFor($user): ?array
    {
        $role = is_object($user) ? ($user->role ?? null) : null;
        if (!$role) {
            return []; // no role, no counties
        }
        if ($role === 'admin') {
            return null;
        }
        $counties = DB::table('report_role_regions')->where('role', $role)->orderBy('county')->pluck('county')->all();
        return $counties ? $counties : null;
    }
}
