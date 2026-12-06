<?php
/**
 * Legacy Incident Status Mapping Script (Reporting Phase 0.4)
 *
 * The legacy platform kept the workflow states `verification`, `responded`
 * and `evaluated` in `posts.status`, next to a separate `published` flag.
 * migrate-liberia.php copied `status` verbatim and dropped `published`, and
 * the new `posts.incident_status` column was left empty. 151 migrated posts
 * therefore carry a status value that the V5 API does not recognise
 * (`PostStatus::all()` is draft/published/archived) and no Incident Status.
 *
 * This script moves each of those posts to the new model:
 *   - posts.incident_status = verification_in_progress | responded | evaluated
 *   - posts.status          = published if the legacy `published` flag was 1,
 *                             otherwise draft
 *
 * The legacy flags come from migration/data/legacy-incident-status.csv
 * (id, legacy_status, legacy_published), generated once from the legacy dump
 * for exactly these 151 posts. It holds no personal data.
 *
 * It writes with plain SQL, so none of the post events fire (no Get Alerts
 * emails, no webhooks, `posts.updated` unchanged). The change is recorded in
 * incident_status_history with origin 'mapping'. Run it AFTER the baseline
 * migration (20261206000002), so the history keeps the original value first.
 *
 * Usage:
 *   Dry run (default, changes nothing): php migration/migrate-liberia-incident-status.php
 *   Apply:                              php migration/migrate-liberia-incident-status.php --apply
 *   Production, from the host:
 *     docker compose --env-file deploy/.env -f deploy/docker-compose.prod.yml \
 *       exec -T platform php migration/migrate-liberia-incident-status.php [--apply]
 *
 * Idempotency: only posts whose `status` still equals the legacy value are
 * changed. Rerunning after --apply finds nothing to do. A post that was
 * edited by hand in the meantime, or that already has an Incident Status, is
 * listed as skipped and left alone.
 */

$apply = in_array('--apply', $argv ?? [], true);

$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('DB_PORT') ?: '33061';
$dbName = getenv('DB_DATABASE') ?: 'ushahidi';
$dbUser = getenv('DB_USERNAME') ?: 'ushahidi';
$dbPass = getenv('DB_PASSWORD') ?: 'ushahidi';

try {
    $db = new PDO(
        "mysql:host=$dbHost;port=$dbPort;dbname=$dbName;charset=utf8mb4",
        $dbUser,
        $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage() . "\n");
}

function log_step(string $msg): void
{
    echo "[" . date('H:i:s') . "] $msg\n";
}

$incidentStatusFor = [
    'verification' => 'verification_in_progress',
    'responded'    => 'responded',
    'evaluated'    => 'evaluated',
];

$csv = __DIR__ . '/data/legacy-incident-status.csv';
if (!is_readable($csv)) {
    die("Missing $csv\n");
}
$handle = fopen($csv, 'r');
fgetcsv($handle); // header
$legacy = [];
while (($row = fgetcsv($handle)) !== false) {
    if (count($row) === 3) {
        $legacy[] = ['id' => (int) $row[0], 'status' => $row[1], 'published' => (int) $row[2]];
    }
}
fclose($handle);

$historyTable = $db->query("SHOW TABLES LIKE 'incident_status_history'")->fetchColumn();
if (!$historyTable) {
    die("incident_status_history is missing. Run the migrations first.\n");
}

log_step(($apply ? 'APPLY' : 'DRY RUN') . ': ' . count($legacy) . ' legacy posts in the CSV');

$find = $db->prepare('SELECT id, status, incident_status FROM posts WHERE id = ?');
$plan = [];
$skipped = [];

foreach ($legacy as $l) {
    if (!isset($incidentStatusFor[$l['status']])) {
        $skipped[] = [$l['id'], "unknown legacy status '{$l['status']}'"];
        continue;
    }
    $find->execute([$l['id']]);
    $post = $find->fetch(PDO::FETCH_ASSOC);
    if (!$post) {
        $skipped[] = [$l['id'], 'post not found'];
    } elseif ($post['status'] !== $l['status']) {
        $skipped[] = [$l['id'], "status is now '{$post['status']}' (already mapped or edited)"];
    } elseif ($post['incident_status'] !== null) {
        $skipped[] = [$l['id'], "already has incident_status '{$post['incident_status']}'"];
    } else {
        $plan[] = [
            'id' => $l['id'],
            'incident_status' => $incidentStatusFor[$l['status']],
            'status' => $l['published'] === 1 ? 'published' : 'draft',
            'from' => $l['status'],
        ];
    }
}

$summary = [];
foreach ($plan as $p) {
    $key = "{$p['from']} -> incident_status={$p['incident_status']}, status={$p['status']}";
    $summary[$key] = ($summary[$key] ?? 0) + 1;
}
ksort($summary);

log_step('Proposed changes: ' . count($plan));
foreach ($summary as $key => $count) {
    echo sprintf("  %4d  %s\n", $count, $key);
}
log_step('Skipped: ' . count($skipped));
foreach ($skipped as [$id, $why]) {
    echo "  post $id: $why\n";
}

if (!$apply) {
    log_step('Dry run only. Review the list above, then rerun with --apply.');
    exit(0);
}

if (!$plan) {
    log_step('Nothing to apply.');
    exit(0);
}

$update = $db->prepare(
    'UPDATE posts SET status = ?, incident_status = ? WHERE id = ? AND status = ? AND incident_status IS NULL'
);

$db->beginTransaction();
try {
    // Read by the incident_status_history triggers, same session.
    $db->exec("SET @reporting_origin = 'mapping', @reporting_actor_id = NULL");
    $changed = 0;
    foreach ($plan as $p) {
        $update->execute([$p['status'], $p['incident_status'], $p['id'], $p['from']]);
        $changed += $update->rowCount();
    }
    $db->exec('SET @reporting_origin = NULL');
    $db->commit();
    log_step("Applied: $changed posts updated.");
} catch (Throwable $e) {
    $db->rollBack();
    die("Failed, nothing changed: " . $e->getMessage() . "\n");
}
