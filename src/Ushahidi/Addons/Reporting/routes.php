<?php

/**
 * Reporting and Early Warning routes (Liberia PBO custom).
 *
 * Loaded by Addons\Reporting\ServiceProvider under the `api` prefix and
 * middleware. Controllers resolve from Ushahidi\Addons\Reporting\Http.
 */

// Status change history. Gated by Permission::ACCESS_ANALYSIS in the controller.
$router->get('v5/reports/status-history', 'StatusHistoryController@index')->middleware('auth:api');

// Exports: queued, then downloaded with the same login. Gated by Permission::ACCESS_ANALYSIS.
$router->post('v5/reports/exports', 'ExportController@store')->middleware('auth:api');
$router->get('v5/reports/runs', 'ExportController@index')->middleware('auth:api');
$router->get('v5/reports/runs/{id}', 'ExportController@show')->middleware('auth:api');
$router->get('v5/reports/runs/{id}/download', 'ExportController@download')->middleware('auth:api');

// Regional scoping: which counties each role sees in reports. Admin only (checked in the controller).
$router->get('v5/reports/role-regions', 'RegionController@index')->middleware('auth:api');
$router->put('v5/reports/role-regions', 'RegionController@update')->middleware('auth:api');

// Phase 2: standard reports. Filters as query parameters; Permission::ACCESS_ANALYSIS and the user's county scope.
$router->get('v5/reports/filter-options', 'FilterOptionsController@index')->middleware('auth:api');
$router->get('v5/reports/standard/place', 'StandardReportController@place')->middleware('auth:api');
$router->get('v5/reports/standard/category', 'StandardReportController@category')->middleware('auth:api');
$router->get('v5/reports/standard/channel', 'StandardReportController@channel')->middleware('auth:api');
$router->get('v5/reports/standard/status', 'StandardReportController@status')->middleware('auth:api');
$router->get('v5/reports/standard/compare', 'StandardReportController@compare')->middleware('auth:api');

// Saved report definitions: read with Access analysis, change with Manage reports.
$router->get('v5/reports/definitions', 'ReportDefinitionController@index')->middleware('auth:api');
$router->get('v5/reports/definitions/{id}', 'ReportDefinitionController@show')->middleware('auth:api');
$router->post('v5/reports/definitions', 'ReportDefinitionController@store')->middleware('auth:api');
$router->put('v5/reports/definitions/{id}', 'ReportDefinitionController@update')->middleware('auth:api');
$router->delete('v5/reports/definitions/{id}', 'ReportDefinitionController@destroy')->middleware('auth:api');

// Phase 3: response-time metrics and their targets (targets are changed with Manage reports).
$router->get('v5/reports/response', 'ResponseMetricsController@index')->middleware('auth:api');
$router->put('v5/reports/response-targets', 'ResponseMetricsController@targets')->middleware('auth:api');

// Phase 4: rising and falling places, and what is behind a change.
$router->get('v5/reports/trends', 'TrendsController@index')->middleware('auth:api');
$router->get('v5/reports/trends/drivers', 'TrendsController@drivers')->middleware('auth:api');

// Phase 5: early warning (spike) alerts. Rules and recipients need Manage alert rules.
$router->get('v5/reports/alerts/events', 'AlertHistoryController@index')->middleware('auth:api');
$router->get('v5/reports/alerts/rules', 'AlertSettingsController@rules')->middleware('auth:api');
$router->post('v5/reports/alerts/rules', 'AlertSettingsController@storeRule')->middleware('auth:api');
$router->put('v5/reports/alerts/rules/{id}', 'AlertSettingsController@updateRule')->middleware('auth:api');
$router->delete('v5/reports/alerts/rules/{id}', 'AlertSettingsController@destroyRule')->middleware('auth:api');
$router->get('v5/reports/alerts/recipients', 'AlertSettingsController@recipients')->middleware('auth:api');
$router->post('v5/reports/alerts/recipients', 'AlertSettingsController@storeRecipient')->middleware('auth:api');
$router->put('v5/reports/alerts/recipients/{id}', 'AlertSettingsController@updateRecipient')->middleware('auth:api');
$router->delete('v5/reports/alerts/recipients/{id}', 'AlertSettingsController@destroyRecipient')->middleware('auth:api');
$router->post('v5/reports/alerts/recipients/{id}/test', 'AlertSettingsController@test')->middleware('auth:api');

// Phase 6: PDF branding and scheduled reports (Manage reports).
$router->get('v5/reports/branding', 'BrandingController@show')->middleware('auth:api');
$router->put('v5/reports/branding', 'BrandingController@update')->middleware('auth:api');
$router->post('v5/reports/branding/logo', 'BrandingController@storeLogo')->middleware('auth:api');
$router->delete('v5/reports/branding/logo', 'BrandingController@destroyLogo')->middleware('auth:api');
$router->get('v5/reports/schedules', 'ScheduleController@index')->middleware('auth:api');
$router->post('v5/reports/schedules', 'ScheduleController@store')->middleware('auth:api');
$router->put('v5/reports/schedules/{id}', 'ScheduleController@update')->middleware('auth:api');
$router->delete('v5/reports/schedules/{id}', 'ScheduleController@destroy')->middleware('auth:api');
$router->post('v5/reports/schedules/{id}/run', 'ScheduleController@run')->middleware('auth:api');
$router->get('v5/reports/schedules/{id}/sends', 'ScheduleController@sends')->middleware('auth:api');
