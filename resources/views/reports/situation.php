<?php
$day = function ($t) {
    return gmdate('j M Y', (int) $t);
};
$signed = function ($n) {
    return ($n > 0 ? '+' : '') . $n;
};
$dash = function ($v, $suffix = '') {
    return $v === null ? '-' : $v . $suffix;
};
$channelNames = ['sms' => 'SMS', 'web' => 'Web', 'imported' => 'Imported'];
$label = function ($status) {
    return $status === '' ? 'Not set' : ucfirst(str_replace('_', ' ', $status));
};
// A table of names with a bar for each count.
$bars = function (array $rows, string $heading, callable $name = null) use ($brand) {
    if (!$rows) {
        echo '<p class="muted">None.</p>';
        return;
    }
    $max = max(1, max(array_column($rows, 'reports')));
    echo '<table><thead><tr><th class="name">' . e($heading) . '</th><th class="num">Reports</th><th></th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $width = round($row['reports'] / $max * 100, 1);
        echo '<tr><td class="name">' . e($name ? $name($row) : $row['name']) . '</td><td class="num">' . (int) $row['reports']
            . '</td><td class="bar"><div style="width:' . $width . '%;background:' . e($brand['colour']) . '"></div></td></tr>';
    }
    echo '</tbody></table>';
};
$s = $r['summary'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= e($brand['title']) ?></title>
<style>
    @page { margin: 36px 36px 52px 36px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #222; }
    h1 { font-size: 18px; margin: 0; color: <?= e($brand['colour']) ?>; }
    h2 { font-size: 13px; margin: 18px 0 6px; padding-bottom: 3px; border-bottom: 1px solid <?= e($brand['colour']) ?>; color: <?= e($brand['colour']) ?>; page-break-after: avoid; }
    p { margin: 4px 0; }
    table { width: 100%; border-collapse: collapse; margin: 4px 0 10px; }
    th, td { text-align: left; padding: 3px 5px; border-bottom: 1px solid #ddd; vertical-align: middle; }
    th { font-weight: bold; }
    tr { page-break-inside: avoid; }
    .name { width: 38%; }
    .num { width: 11%; text-align: right; }
    .bar div { height: 8px; }
    .muted { color: #666; }
    .head td { border: 0; padding: 0; vertical-align: top; }
    .logo { max-height: 56px; max-width: 160px; }
    .big { font-size: 24px; font-weight: bold; }
    .footer { position: fixed; bottom: -34px; left: 0; width: 80%; font-size: 8px; color: #666; }
</style>
</head>
<body>
<div class="footer"><?= e($brand['footer'] !== '' ? $brand['footer'] : $brand['organisation']) ?></div>

<table class="head">
    <tr>
        <td>
            <h1><?= e($brand['title']) ?></h1>
            <p><strong><?= e($brand['organisation']) ?></strong></p>
            <p><?= $day($r['period']['from']) ?> to <?= $day($r['period']['to']) ?></p>
            <p class="muted"><?= e($r['scope']) ?><?php foreach ($r['filters'] as $line): ?> · <?= e($line) ?><?php endforeach; ?></p>
            <p class="muted">Data as of <?= $r['as_of'] ? gmdate('j M Y H:i', $r['as_of']) . ' UTC' : 'not yet refreshed' ?></p>
        </td>
        <td style="text-align:right">
            <?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>" alt=""><?php endif; ?>
        </td>
    </tr>
</table>

<h2>Summary</h2>
<p><span class="big"><?= (int) $s['current'] ?></span> reports, <?= $signed($s['change']) ?>
    <?php if ($s['change_percent'] !== null): ?>(<?= $signed($s['change_percent']) ?>%)<?php endif; ?>
    against <?= (int) $s['previous'] ?> from <?= $day($r['previous']['from']) ?> to <?= $day($r['previous']['to']) ?>.</p>
<?php $bars($r['channels'], 'Channel', function ($row) use ($channelNames) {
    return $channelNames[$row['name']] ?? $row['name'];
}); ?>
<?php $bars($r['statuses'], 'Incident status', function ($row) use ($label) {
    return $label($row['name']);
}); ?>

<h2>Where</h2>
<?php $bars($r['counties']['rows'], 'County'); ?>
<p class="muted">Not placed in a county: <?= (int) $r['counties']['unplaced'] ?>.</p>
<?php $bars($r['districts'], 'District (highest ten)', function ($row) {
    return $row['name'] . ', ' . $row['county'];
}); ?>

<h2>Categories</h2>
<?php $bars($r['categories'], 'Category (highest ten)'); ?>
<p class="muted">A report with several categories counts in each. No category: <?= (int) $r['uncategorised'] ?>.</p>

<h2>Rising and falling districts</h2>
<?php foreach (['Rising' => $r['rising'], 'Falling' => $r['falling']] as $heading => $rows): ?>
    <table>
        <thead><tr><th class="name"><?= $heading ?></th><th class="num">Now</th><th class="num">Before</th><th class="num">Change</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr><td class="name"><?= e($row['district'] . ', ' . $row['county']) ?></td><td class="num"><?= $row['current'] ?></td>
                <td class="num"><?= $row['previous'] ?></td><td class="num"><?= $signed($row['change']) ?></td><td></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="5" class="muted">None.</td></tr><?php endif; ?>
        </tbody>
    </table>
<?php endforeach; ?>

<h2>Response times</h2>
<?php $all = $r['response']['overall']; $targets = $r['response']['targets']; ?>
<p class="muted">Targets: verify within <?= $targets['verify_hours'] ?> hours, respond within <?= $targets['respond_hours'] ?> hours.
    Timed from <?= $all['verified'] ?> verified and <?= $all['responded'] ?> responded reports with recorded history, out of <?= $all['reports'] ?>.</p>
<?php if (!$all['verified'] && !$all['responded']): ?>
<p class="muted">No report in this period has a recorded verification or response time.</p>
<?php else: ?>
<table>
    <thead><tr><th>County</th><th class="num">Reports</th><th class="num">Hours to verify (median)</th><th class="num">Verified in target</th>
        <th class="num">Hours to respond (median)</th><th class="num">Responded in target</th></tr></thead>
    <tbody>
    <?php foreach (array_merge($r['response']['rows'], [['name' => 'All'] + $all]) as $row): ?>
        <tr><td><?= e($row['name'] !== '' ? $row['name'] : 'Not placed') ?></td><td class="num"><?= $row['reports'] ?></td>
            <td class="num"><?= $dash($row['median_verify_hours']) ?></td><td class="num"><?= $dash($row['verify_within_target_percent'], '%') ?></td>
            <td class="num"><?= $dash($row['median_respond_hours']) ?></td><td class="num"><?= $dash($row['respond_within_target_percent'], '%') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<h2>Alerts raised in the period</h2>
<table>
    <thead><tr><th>Raised</th><th>District</th><th class="num">Reports</th><th class="num">Usual</th><th>Rule</th></tr></thead>
    <tbody>
    <?php foreach ($r['alerts'] as $a): ?>
        <tr><td><?= $day($a['started_at']) ?></td><td><?= e($a['district'] . ', ' . $a['county']) ?></td><td class="num"><?= (int) $a['report_count'] ?></td>
            <td class="num"><?= round($a['expected'], 1) ?></td><td><?= e($a['rule_name']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$r['alerts']): ?><tr><td colspan="5" class="muted">None.</td></tr><?php endif; ?>
    </tbody>
</table>
</body>
</html>
