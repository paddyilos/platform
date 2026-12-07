<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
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

    /**
     * Like $request->validate(), but the 422 says what is wrong: the
     * platform's error handler drops the per-field list, and the app ships no
     * validation wording.
     */
    protected function check(Request $request, array $rules): array
    {
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            abort(422, self::describe($validator->failed()));
        }
        return $validator->validated();
    }

    /** @param array $failed Validator::failed(): field => [Rule => parameters] */
    private static function describe(array $failed): string
    {
        $field = (string) array_key_first($failed);
        $rule = (string) array_key_first($failed[$field]);
        $limit = $failed[$field][$rule][0] ?? '';
        $name = ucfirst(str_replace('_', ' ', preg_replace('/\.\d+$/', '', $field)));

        switch ($rule) {
            case 'Required':
                return "$name is required.";
            case 'RequiredWithout':
                return 'Give an email address or a phone number.';
            case 'Min':
                return "$name must be at least $limit.";
            case 'Max':
                return "$name must be at most $limit" . ($field === 'logo' ? ' KB.' : '.');
            case 'Email':
                return "$name: enter a valid email address.";
            case 'Mimes':
                return "$name must be a PNG or JPEG image.";
            default:
                return "$name is not valid.";
        }
    }
}
