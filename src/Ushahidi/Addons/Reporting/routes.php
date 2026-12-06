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
