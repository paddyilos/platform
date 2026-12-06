<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\Request;
use Ushahidi\Addons\Reporting\Services\RegionScope;
use Ushahidi\Addons\Reporting\Services\ReportFilters;
use Ushahidi\Contracts\Permission;
use Ushahidi\Modules\V5\Http\Controllers\V5Controller;

/** Shared checks for the report endpoints: permission, filters and county scope. */
abstract class ReportsController extends V5Controller
{
    protected function requireAccessAnalysis()
    {
        $authorizer = service('authorizer.post');
        $user = $authorizer->getUser();
        if (!$authorizer->acl->hasPermission($user, Permission::ACCESS_ANALYSIS)) {
            abort(403, trans('errors.generic403'));
        }
        return $user;
    }

    protected function requireManageReports()
    {
        $authorizer = service('authorizer.post');
        $user = $authorizer->getUser();
        if (!$authorizer->acl->hasPermission($user, Permission::MANAGE_REPORTS)) {
            abort(403, trans('errors.generic403'));
        }
        return $user;
    }

    /** @return array [user, ReportFilters, ?string[] counties] */
    protected function context(Request $request): array
    {
        $user = $this->requireAccessAnalysis();
        return [$user, ReportFilters::fromRequest($request), RegionScope::countiesFor($user)];
    }
}
