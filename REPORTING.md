# Reporting and Early Warning module

Implementation notes for the PBO Reporting and Early Warning work. Plan: `platform/EARLY_WARNING_IMPLEMENTATION_PLAN.md` in the parent repo. Custom files and any stock-file edits are also listed in `LIBERIA_CUSTOM.md`.

All code lives in the addon `src/Ushahidi/Addons/Reporting/`, with Phinx migrations prefixed `liberia_`.

## Local development and tests

`docker-compose.local.yml` replaces the base file's `8080:8080` with `8082:8080` (`!override`), so no port 8080 is needed:

```bash
docker compose -f docker-compose.yml -f docker-compose.local.yml up -d --build
docker exec ushahidi-platform composer install            # installs dev dependencies (phpunit); vendor/ is git-ignored
```

The local database (`ushahidi`, MariaDB on 33061) holds the migrated production data. Tests use a separate database so they never touch it:

```bash
docker exec ushahidi-mysql mariadb -uroot -proot -e "CREATE DATABASE IF NOT EXISTS ushahidi_test; GRANT ALL ON ushahidi_test.* TO 'ushahidi'@'%'"
# a fresh database needs the 'Management User' role before migration 20260824000001 (see below)
docker exec ushahidi-mysql mariadb -uroot -proot -e "INSERT IGNORE INTO ushahidi_test.roles (name, display_name, description, protected) VALUES ('Management User','Management User','test seed',0)"
docker exec -e DB_DATABASE=ushahidi_test -e DB_HOST=mysql ushahidi-platform php bin/phinx migrate -c phinx.php
docker exec -e QUEUE_DRIVER=sync -e DB_DATABASE=ushahidi_test -e DB_HOST=mysql ushahidi-platform bin/phpunit --no-coverage --filter <name>
```

Set `QUEUE_DRIVER=sync` on the command line: the container's own `QUEUE_DRIVER=redis` wins over `phpunit.xml.dist`, and queued exports would otherwise wait for a worker. Add `-e REPORTING_TEST_ROOT_PASSWORD=root` to also run the read-only-user test.

The client reads `apps/web-mzima-client/src/env.json` at run time; the committed value is `http://localhost:8080/`. For a local run, point `backend_url` at `http://localhost:8082/` and do not commit that change.

`platform_tasks` (queue worker, cron) needs the `aiocron<2` pin in the Dockerfile; without it it exits at startup with "not a valid cron interval specification".

Recreating the container (for example `up -d` after a restart) removes the dev dependencies again; rerun `docker exec ushahidi-platform composer install` before running tests.

`.env.testing` is left unchanged; the database is chosen with environment variables on the command line. `platform_tasks` does not mount the source, so rebuild it to test cron or queue changes.

## Findings from the Phase 0 setup check (0.1)

| Check | Result |
|---|---|
| Image build | `docker compose ... up --build` builds the current Dockerfile (same as production) successfully |
| Trigger privilege | The app database user (`ushahidi`, `ALL PRIVILEGES` on its database) can create and drop triggers; no SUPER needed. `log_bin` is off in compose |
| Sample test | `tests/Unit/Modules/V5/Helpers/GeoLookupHelperTest.php` passes (2 tests) |
| Existing migration problem | `20260824000001_liberia_extend_incident_status_permission_roles.php` fails on a database that does not already contain the role `Management User` (foreign key `roles_permissions_ibfk_1`). It works on the migrated production data. Not changed here; seed the role first on a fresh test database |
| composer install side effect | Installs git hooks (captainhook), including a `pre-push` hook that runs `make pre-push-test` |
| Mail | `deploy/RUNBOOK.md` records Private Email rejecting external relay (`554 5.5.1`); fix is on the mail provider's side. Must be resolved before alert emails (sub-phase 5.5) |
| SMS gateway | Live gateway for outgoing SMS not confirmed; needed before sub-phase 5.5 |

## Phase 0: status history (built)

- `incident_status_history` records every change to `posts.status` and `posts.incident_status`: `post_id`, `field`, `from_value`, `to_value`, `user_id`, `changed_at` (unix seconds, UTC), `origin`. `origin` is `live`, `baseline`, `mapping` or `recovered` (reserved for the optional recovery step, 0.7, not built).
- **Written by triggers** on `posts`, set up by migration `20261206000001`. `user_id` comes from the session variable `@reporting_actor_id`, set by the addon around authenticated Eloquent saves. Writes from V3, SMS intake, imports or raw SQL have no actor (`user_id` NULL). `origin` defaults to `live`; scripts set `@reporting_origin`.
- **Baseline and mapping rows are not real events.** `baseline` rows hold the state at go-live and `mapping` rows come from the one-off legacy mapping. Response-time metrics (Phase 3) must ignore both.
- **Incident Status can only be written through PATCH.** PUT validates `incident_status` but `Post::$fillable` does not contain it, so PUT cannot change it (test: `testMassAssignmentCannotSetIncidentStatus`). PATCH checks `Set incident status`.
- Deleting a post deletes its history (foreign key with cascade).
- Backups: `deploy/scripts/backup-db.sh` dumps with `--triggers`, so a restore brings the triggers back. After a restore from a dump taken before this migration, run the migrations again.
- Tests that go through the HTTP stack cannot wrap the test in a database transaction: the post events open a second (Kohana) connection that then waits on the first one's locks. Those tests clean up explicitly (`tests/Feature/Reporting/PostStatusHistoryApiTest.php`).

### Going live

1. Deploy the image (`deploy/scripts/deploy.sh` runs the migrations). History starts at this point.
2. Dry run the mapping and read the list: `docker compose --env-file deploy/.env -f deploy/docker-compose.prod.yml exec -T platform php migration/migrate-liberia-incident-status.php`. Expected on the migrated data: 143 `verification` to draft, 1 `verification` to published, 6 `responded` to published, 1 `evaluated` to draft.
3. Apply it with `--apply` once the list is accepted.

**Names.** The status history shows the display name (never the email) of whoever made a change, to anyone with `Access analysis`. The entry that records a report's creation, and an automatic publish by the author within 60 seconds of it, carry no user, so reporters are not identified there. The database still records them.

## Phase 1: data foundation

### Location lookup (1.1)

`Addons/Reporting/Geo/Boundaries.php` replaces per-call shapefile reads with one in-memory load and a bounding box per polygon. It decides containment from all rings of a district, not the library's outer/inner labels: even-odd first (a hole filled by another district goes to it), then, only if nothing matched, inside any ring. Reason: Greater Monrovia is a 1,483-point ring with a 214-point ring inside it that no other district claims. The old `GeoLookupHelper` only tests the ring the library labels "outer", which here is the small one, so it misses most of Greater Monrovia (for example 6.30, -10.80 returns nothing). `GeoLookupHelper` is unchanged, so Get Alerts location lookup still has that gap.

### Location audit and assignment (1.2, 1.3)

- `php artisan reporting:audit-locations [--csv=file]` compares each report's recorded county/district with the one its map point falls in. On the migrated data (5,646 reports): 3,967 agree, 576 differ by county, 558 by district only, 403 have no usable point, 141 have no place at all. The county differences are systematic (for example Rivercess recorded, Nimba by point: 126; Grand Bassa to Margibi: 102; Montserrado to Margibi: 86), which points to old boundaries or place-name geocoding rather than random noise. PBO should review the CSV before relying on district figures.
- `reporting:assign-locations [--apply]` fills only reports with an empty county and district. It never overwrites a recorded value, so the existing Analysis pages do not change.
- The setting `location_precedence` in `report_settings` is `"point"` (default) or `"recorded"`; it decides which wins in the reporting tables. Change it and run `reporting:refresh`.

### Reporting tables and refresh (1.4, 1.5)

- `report_post_facts` (one row per report: dates, county, district, channel, status, incident status; no title, content, author or contact), `report_post_categories`, `report_refresh_log` (the last `ok` row is the "as of" time, `Services/Freshness::asOf()`), `report_settings`.
- Reports are `posts.type = 'report'` and not a child of another post (42 local posts are children and are left out). Archived reports are kept with their status and filtered out by default.
- Channel: `sms` if an SMS message is linked, else `imported` if the survey is in setting `imported_form_ids` (seeded with the survey named "...2018-2022..."), else `web`.
- `php artisan reporting:refresh` rebuilds both tables beside the live ones and swaps them with one `RENAME TABLE`; a database lock stops overlapping runs. About 0.5 s for 5,646 reports. Cron entry `platform.reporting.refresh.service` in `docker/run.tasks.conf`, every `REPORTING_REFRESH_MINUTES` minutes (default 5; a normal 5-field spec, because in the 6-field seconds format of the other entries `*/300` would mean "every minute"). `platform_tasks` must be rebuilt/recreated to pick up the new cron entry.
- Tests that touch the swap (`RefreshCommandTest`) cannot use a rolled-back transaction because `RENAME TABLE` commits; they delete what they create.

### Access layer (1.6)

- `Services/ReportAccess` is the one place report data is read. It uses connection `reporting_ro` (registered by the addon): same server and database, with `DB_REPORTING_USERNAME`/`DB_REPORTING_PASSWORD` when set (a SELECT-only user, see `deploy/RUNBOOK.md` 4.7), otherwise the main user with a logged warning.
- `EXPORT_COLUMNS` is the complete list of columns an export can contain. Free text (titles, descriptions) is not exported: SMS titles can contain phone numbers.
- `ReportFilters` is the shared filter set (dates on when the incident happened, county, district, channel, status, incident status, survey, category, include archived). `ReportAccess::query($filters, $counties)` takes the user's county scope (null = all; added in 1.8).
- Every export is logged in `report_access_log`.
- `ReadOnlyConnectionTest` needs a root login to create a throwaway SELECT-only user; it is skipped unless `REPORTING_TEST_ROOT_PASSWORD` is set (local compose: `root`).

### Exports (1.7)

- `POST /api/v5/reports/exports` `{format: csv|xlsx, filters: {...}, analysis_template_id?}` creates a `report_runs` row (status `queued`) and queues `GenerateExportJob`; the response is 202 with the run. `GET /api/v5/reports/runs` (own runs; all for an admin), `GET /api/v5/reports/runs/{id}`, `GET /api/v5/reports/runs/{id}/download` (404 for anyone else's run; the file is streamed with the same login, never served as a static file). Needs `Access analysis`.
- Filters and the county scope are fixed at request time and stored in `report_runs.params`, so a later role change does not alter a queued export.
- Files are written to `storage/app/reports` (a new named volume `storage-reports` shared by `platform` and `platform_tasks`, added to `docker-compose.yml` and `deploy/docker-compose.prod.yml`). It is not under `storage/app/public`, which is web-reachable. The volume is not covered by the database backup; files can be regenerated. The task container runs as root, so it can write to the volume; php-fpm only reads.
- CSV has a UTF-8 byte order mark so Excel reads accented names correctly. Text cells starting with `= + - @` get a leading apostrophe so they cannot run as formulas.
- XLSX is written by `Export/XlsxWriter.php` (about 100 lines, `ZipArchive`, streamed, bold header). No spreadsheet library was added: `composer update` could not authenticate to GitHub for some of the repositories listed in `composer.json`, so adding a package was not possible without risking the production image build.
- `failed_jobs` (legacy layout, no `uuid`: this Laravel version's database provider does not write one) is created by migration `20261207000003`.
- Local check, with a real worker: `docker exec ushahidi-platform php artisan tinker` to insert a `report_runs` row and `GenerateExportJob::dispatch($id)`, then `docker exec ushahidi-tasks php artisan queue:work --once`.

### Regional scoping (1.8)

- Table `report_role_regions` (role, county; foreign key to `roles.name`, cascade). `Services/RegionScope::countiesFor($user)`: `admin` sees every county; a role with rows sees only those counties; a role with no rows sees every county (so a "Regional User" role keeps full access until an admin maps it); a user without a role sees nothing.
- Applied to exports (the scope is stored in `report_runs.params` at request time) and to `GET /api/v5/reports/status-history` (only changes to reports placed in the user's counties). Reports with no county ("unplaced") are hidden from a restricted user. `ReportAccess::query($filters, $counties)` is where every later report plugs the same scope in.
- Admin-only API: `GET /api/v5/reports/role-regions` (roles with their counties and the 15 county names), `PUT /api/v5/reports/role-regions` `{role, counties: []}`; an empty list removes the restriction; `admin` cannot be restricted.
- Scope covers the new reporting features only. The existing Analysis pages, Report Builder and main feed are not changed.

## Phase 2: standard reports

- All endpoints need `Access analysis`, take the shared filters as query parameters (`ReportFilters::fromRequest`: unknown channel or a bad date is a 422) and apply the user's county scope. Responses carry `as_of` (last successful refresh) and the filters used.
- `GET v5/reports/standard/place?level=county|district`: reports with no place at that level are not listed; they are returned as `unplaced` (`total - sum(rows)`).
- `GET v5/reports/standard/category`: a report in several categories is counted in each, so the rows can add up to more than `total`; `uncategorised` counts reports with none. Flag `counts_reports_once_per_category` lets the client print a note.
- `channel` always lists sms, web and imported; `status` lists published, draft, archived plus `incident_rows` (empty name = no incident status).
- `GET v5/reports/standard/compare?basis=previous|year&from=&to=[&by=county|channel|status]` needs both dates. `previous` is the same-length period ending the second before `from`; `year` is the same dates one year earlier (29 February becomes 28 February). `change_percent` is null when the comparison period has no reports.
- Saved reports: `report_definitions` (type, filters, options). Anyone with `Access analysis` can read and open one; create, edit and delete need `Manage reports` (seeded for admin; grant it to other roles under Settings > Roles). A definition holds no data, so it always runs under the viewer's own county scope.
- The tests insert rows straight into `report_post_facts` under a fixture survey id and clean up afterwards (the read connection cannot see an uncommitted transaction).

## Phase 3: response-time metrics

Definitions (3.1), implemented in `Services/ResponseTimes.php`:

- The clock starts when the report was received (`posts.created`).
- **Verified** = the first `live` history row setting `incident_status` to `verified`, `responded` or `evaluated` (a report that jumps straight to responded counts as verified then). **Responded** = the first `live` row setting `responded` or `evaluated`.
- Only the first time a step is reached counts; later reversals are ignored for timing. `baseline`, `mapping` and `recovered` rows are never timed events (a recovered row is a snapshot comparison, not an exact time). A timestamp earlier than receipt is clamped to 0.
- **Share within target** is of the reports that have been measured (an exact match counts as within). Reports still waiting are shown separately, as awaiting and overdue (age since receipt over the target). Nothing measured shows a dash, never 0%.
- **Backlog** is about now, from the current incident status: awaiting verification = `unverified` or `verification_in_progress`; awaiting response = `verified`. Reports with no incident status are in neither. Age bands: under 1 day, 1 to 3, 3 to 7, 7 to 30, over 30 days (lower bound inclusive).
- Targets are in `report_settings` key `response_targets` (default 24 h to verify, 72 h to respond; PBO's real figures are still an open input). Change them with `PUT v5/reports/response-targets` (needs `Manage reports`).
- `GET v5/reports/response?by=county|district|none[&format=csv]` takes the shared filters and county scope. The report set is those received in the period (the filters), so a report received before go-live but verified after it is timed from its original receipt.
- **Coverage:** until history has built up, few reports are timed. The screen says how many were (`verified` and `responded` counts against `reports`). On the migrated data only the 151 legacy statuses exist and they are `mapping` rows, so nothing is timed yet; the backlog (143 awaiting verification) is real.

## Phase 4: trends and drivers

`GET v5/reports/trends?window=24h|7d|30d|custom&level=county|district[&format=csv]` and `GET v5/reports/trends/drivers?window=…&county=X[&district=Y]`. Both take the shared filters, need `Access analysis` and apply the county scope.

- **Periods:** a period is compared with the period of equal length just before it. `24h`, `7d` and `30d` end at the last data refresh, not at the time of the request; `custom` uses `from` and `to`.
- **Date used:** when the incident happened, as in the other reports. A report entered late counts in the period it happened in.
- **Small bases:** no percentage when the previous period had fewer than 5 reports (`low_base`). The change and direction are still given.
- **Places:** reports with no county (or district) are in `unplaced`; rows plus unplaced equal the total.
- **Drivers:** channel and incident status add up to the place's change. A report with several categories counts in each, so categories add up as: category rows + uncategorised - counted more than once. Incident status is each report's status now, not at the time.

## Phase 5: spike alerts

**Definition.** Reports are counted by the time received, per district. A district spikes when the last `window_days` hold at least `min_count` reports AND at least `multiplier` times the usual number (the average of the `baseline_days` before, scaled to the window). Not counted: archived reports, imported surveys, reports with no district, and reports received more than 30 days after the incident (bulk back-entry).

**Default rule** (seeded by migration, editable under Reporting > Alerts): every district, all categories, 7 days, at least 5 and 2 times the usual of the 56 days before, 7 days between alerts, email and SMS to all recipients. It sends nothing until recipients are added. On the 2022 to mid-2024 data it gives about 1.6 alerts a month; a minimum of 3 gives about 5.6, of 8 about 0.3.

**Running it.** `reporting:detect-spikes` runs from cron every 15 minutes (`REPORTING_ALERT_MINUTES`) in `platform_tasks`: refresh, close ended spikes, raise new ones, queue deliveries, retry failed ones (3 attempts, 10 minutes apart, for up to 2 days). One alert stays open per rule and district while the spike lasts. `reporting:backtest-spikes <from> <to> [--min= --window= --multiplier= --baseline= --rule=]` shows what a rule would have raised, without sending.

**Delivery.** Email uses the `MAIL_*` settings; a "sent" email means the mail server accepted it, not that it arrived. SMS uses a switched-on data source that sends directly (HttpSMS first); SMSSync is skipped because it only queues for a phone to collect. The queue worker (`ENABLE_QUEUE_LISTEN`) must be running.

**Access.** Rules and recipients: `Manage alert rules`, and not for users limited to counties. History: `Access analysis`, limited to the user's counties; addresses are shown to rule managers only.

## Phase 6: PDF situation reports and scheduled delivery

**Situation report** (PDF, `dompdf` 3): totals against the previous period of equal length, channel and incident status, counties and top ten districts, categories, rising and falling districts, response times, and alerts raised. Figures come from the same services as the screens. With no dates it covers the 30 days up to the last refresh. Remote loading, scripts and embedded PHP are switched off in the PDF engine.

**On demand:** `POST v5/reports/exports {format: "pdf", filters}`, for anyone with `Access analysis`.

**Schedules** (`v5/reports/schedules`, `Manage reports`): weekly (Monday to Sunday, sent Monday) or monthly (calendar month, sent on the 1st) at a chosen UTC hour, as PDF, Excel or CSV, to up to 20 addresses. `reporting:run-schedules` runs from cron every 15 minutes. One send per schedule and period; failed addresses are retried up to 3 times, 10 minutes apart, then the creator is emailed. The report uses the creator's county scope at send time; if the creator loses access the schedule is paused. Resuming a paused schedule does not send what was missed. "Sent" means the mail server accepted it.

**Appearance** (`v5/reports/branding`): organisation, title, colour, footer and logo (PNG/JPEG, 500 KB). The logo is stored in `storage/app/reports`.

