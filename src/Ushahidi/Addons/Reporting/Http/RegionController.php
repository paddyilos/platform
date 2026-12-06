<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Geo\Boundaries;
use Ushahidi\Modules\V5\Http\Controllers\V5Controller;

/**
 * Admin screen data for regional scoping.
 *
 *   GET v5/reports/role-regions   roles with their counties, plus every county name
 *   PUT v5/reports/role-regions   {role, counties: []} replaces one role's counties;
 *                                 an empty list removes the restriction
 *
 * Admin only.
 */
class RegionController extends V5Controller
{
    private function requireAdmin(): void
    {
        $user = service('authorizer.post')->getUser();
        if (($user->role ?? null) !== 'admin') {
            abort(403, trans('errors.generic403'));
        }
    }

    public function index(): JsonResponse
    {
        $this->requireAdmin();

        $mapped = DB::table('report_role_regions')->orderBy('county')->get()->groupBy('role');
        $roles = DB::table('roles')->orderBy('name')->get()->map(function ($role) use ($mapped) {
            return [
                'name' => $role->name,
                'display_name' => $role->display_name,
                'counties' => isset($mapped[$role->name]) ? $mapped[$role->name]->pluck('county')->all() : [],
            ];
        })->values();

        return response()->json(['roles' => $roles, 'counties' => Boundaries::counties()]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->requireAdmin();
        $request->validate([
            'role' => 'required|string',
            'counties' => 'present|array',
            'counties.*' => 'string',
        ]);

        $role = $request->input('role');
        if ($role === 'admin') {
            return $this->error('The admin role always sees every county', 422);
        }
        if (!DB::table('roles')->where('name', $role)->exists()) {
            return $this->error('Unknown role', 404);
        }

        $known = Boundaries::counties();
        $counties = [];
        foreach ($request->input('counties') as $name) {
            $canonical = Boundaries::canonicalCounty($name);
            if ($canonical === '' || !in_array($canonical, $known, true)) {
                return $this->error("Unknown county '$name'", 422);
            }
            $counties[$canonical] = true;
        }

        DB::transaction(function () use ($role, $counties) {
            DB::table('report_role_regions')->where('role', $role)->delete();
            foreach (array_keys($counties) as $county) {
                DB::table('report_role_regions')->insert(['role' => $role, 'county' => $county]);
            }
        });

        return $this->index();
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['errors' => [['status' => $status, 'message' => $message]]], $status);
    }
}
