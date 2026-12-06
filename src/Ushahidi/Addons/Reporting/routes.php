<?php

/**
 * Reporting and Early Warning routes (Liberia PBO custom).
 *
 * Loaded by Addons\Reporting\ServiceProvider under the `api` prefix and
 * middleware. Controllers resolve from Ushahidi\Addons\Reporting\Http.
 */

// Status change history. Gated by Permission::ACCESS_ANALYSIS in the controller.
$router->get('v5/reports/status-history', 'StatusHistoryController@index')->middleware('auth:api');
