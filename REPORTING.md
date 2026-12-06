# Reporting and Early Warning module

Implementation notes for the PBO Reporting and Early Warning work. Plan: `platform/EARLY_WARNING_IMPLEMENTATION_PLAN.md` in the parent repo. Custom files and any stock-file edits are also listed in `LIBERIA_CUSTOM.md`.

All code lives in the addon `src/Ushahidi/Addons/Reporting/`, with Phinx migrations prefixed `liberia_`.

## Local development and tests

Port 8080 may be taken by another project, and `docker-compose.yml` publishes the API there, so override it:

```yaml
# any path outside the repo, e.g. /tmp/ports.yml
services:
  platform:
    ports: !override
      - "8082:8080"
```

```bash
docker compose -f docker-compose.yml -f docker-compose.local.yml -f /tmp/ports.yml up -d --build
docker exec ushahidi-platform composer install            # installs dev dependencies (phpunit); vendor/ is git-ignored
```

The local database (`ushahidi`, MariaDB on 33061) holds the migrated production data. Tests use a separate database so they never touch it:

```bash
docker exec ushahidi-mysql mariadb -uroot -proot -e "CREATE DATABASE IF NOT EXISTS ushahidi_test; GRANT ALL ON ushahidi_test.* TO 'ushahidi'@'%'"
# a fresh database needs the 'Management User' role before migration 20260824000001 (see below)
docker exec ushahidi-mysql mariadb -uroot -proot -e "INSERT IGNORE INTO ushahidi_test.roles (name, display_name, description, protected) VALUES ('Management User','Management User','test seed',0)"
docker exec -e DB_DATABASE=ushahidi_test -e DB_HOST=mysql ushahidi-platform php bin/phinx migrate -c phinx.php
docker exec -e DB_DATABASE=ushahidi_test -e DB_HOST=mysql ushahidi-platform bin/phpunit --no-coverage --filter <name>
```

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

## Phase 1: data foundation

### Location lookup (1.1)

`Addons/Reporting/Geo/Boundaries.php` replaces per-call shapefile reads with one in-memory load and a bounding box per polygon. It decides containment from all rings of a district, not the library's outer/inner labels: even-odd first (a hole filled by another district goes to it), then, only if nothing matched, inside any ring. Reason: Greater Monrovia is a 1,483-point ring with a 214-point ring inside it that no other district claims. The old `GeoLookupHelper` only tests the ring the library labels "outer", which here is the small one, so it misses most of Greater Monrovia (for example 6.30, -10.80 returns nothing). `GeoLookupHelper` is unchanged, so Get Alerts location lookup still has that gap.
