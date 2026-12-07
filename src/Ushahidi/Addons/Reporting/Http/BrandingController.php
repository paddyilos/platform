<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Ushahidi\Addons\Reporting\Jobs\GenerateExportJob;
use Ushahidi\Addons\Reporting\Services\Branding;
use Ushahidi\Addons\Reporting\Services\RegionScope;

/**
 * How PDF reports look.
 *
 *   GET|PUT      v5/reports/branding         {organisation, title, colour, footer}
 *   POST|DELETE  v5/reports/branding/logo    PNG or JPEG, up to 500 KB
 *
 * Needs Manage reports. It applies to everyone's reports, so users limited to
 * some counties cannot change it.
 */
class BrandingController extends ReportsController
{
    public function show(): JsonResponse
    {
        $this->requireManageReports();
        return $this->respond();
    }

    public function update(Request $request): JsonResponse
    {
        $this->requireBrandingChange();
        $in = $this->check($request, [
            'organisation' => 'nullable|string|max:150',
            'title' => 'nullable|string|max:150',
            'colour' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'footer' => 'nullable|string|max:250',
        ]);
        Branding::save(array_map('strval', $in));
        return $this->respond();
    }

    public function storeLogo(Request $request): JsonResponse
    {
        $this->requireBrandingChange();
        $this->check($request, ['logo' => 'required|file|mimes:png,jpg,jpeg|max:500']);
        $file = $request->file('logo');
        $info = @getimagesize($file->getRealPath());
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true) || $info[0] > 4000 || $info[1] > 4000) {
            abort(422, 'The logo must be a PNG or JPEG image no larger than 4000 pixels each way.');
        }
        $name = 'branding-logo-' . bin2hex(random_bytes(6)) . ($info[2] === IMAGETYPE_PNG ? '.png' : '.jpg');
        $dir = GenerateExportJob::directory();
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (!@copy($file->getRealPath(), "$dir/$name")) {
            abort(500, 'The logo could not be saved.');
        }
        Branding::removeLogo();
        Branding::save(['logo' => $name]);
        return $this->respond();
    }

    public function destroyLogo(): JsonResponse
    {
        $this->requireBrandingChange();
        Branding::removeLogo();
        return $this->respond();
    }

    private function requireBrandingChange(): void
    {
        if (RegionScope::countiesFor($this->requireManageReports()) !== null) {
            abort(403, trans('errors.generic403'));
        }
    }

    private function respond(): JsonResponse
    {
        return response()->json(Branding::get() + ['logo' => Branding::logo()]);
    }
}
