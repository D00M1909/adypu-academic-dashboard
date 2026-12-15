<?php
require_once __DIR__ . '/includes/attendance.php';
require_once __DIR__ . '/includes/structure.php';
require_once __DIR__ . '/includes/calendar.php';
require_once __DIR__ . '/includes/semester.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/page.php';
require_once __DIR__ . '/includes/traffic.php';

// The numbers change whenever Google pushes, which is any time. Without this
// the host's edge serves a page rendered before the last push.
header('Cache-Control: no-store');

// The dashboard stays open to everyone; this only reads an existing session so
// the header can show whose it is. Nothing here requires a login.
auth_boot();
traffic_hit('dashboard');

// Which tree the page draws. The Knowledge Partner tab is this same page over
// partner_rows() instead of class_rows(): its own tiles, totals, charts and
// reported pill, and not one partner class inside a school number.
$isPartners = ($_GET['view'] ?? '') === 'partners';
$groups = $isPartners ? partner_groups() : SCHOOLS;
$groupRows = $isPartners ? partner_rows() : class_rows();

// The range the page is showing, and the semester it sits in. No range in the
// URL means a whole semester: the one ?sem= names, or the current one (the
// semester of the newest day with data, see resolve_semester_range()).
$days = get_attendance_days();
[$semester, $from, $to, $semSpan] = resolve_semester_range($days, $_GET['sem'] ?? null,
    row_date($_GET['from'] ?? ''), row_date($_GET['to'] ?? ''));
$semesters = semester_list($days);
// A ?sem= with no data and not the current one: still name it in the picker.
if (!in_array($semester['id'], array_column($semesters, 'id'), true)) {
    $semesters[] = $semester;
    usort($semesters, fn($a, $b) => strcmp($b['from'], $a['from']));
}
$isWholeSem = [$from, $to] === $semSpan;
$tree = $days || $isPartners ? aggregate_days($days, $from, $to, $groupRows) : get_attendance($from, $to);
$totals = attendance_totals($tree);
$rangeLabel = range_label($from, $to);
$overallPct = attendance_pct($totals);

// Only the days on screen go to the client, for the charts. A month is about
// 60KB of JSON inline; a year would be 600KB, which is the ceiling on picking
// a very long range (see the ponytail note on day_map()).
// Sent whole, one entry per lecture, because the printed report lists them.
// charts.js collapses a day to its latest reading with the same rule
// day_present() uses, so the trend line and the tiles cannot drift apart.
$classStrength = [];
foreach ($groupRows as $c) $classStrength[class_key($c)] = $c['strength'];
// Only this view's classes: the charts scope by key prefix, and at the top of
// the page the prefix is '', which would sweep the other tree's readings in.
$rangeDays = [];
foreach ($days as $d => $classes) {
    if ($d < $from || $d > $to) continue;
    $mine = array_intersect_key($classes, $classStrength);
    if ($mine) $rangeDays[$d] = $mine;
}
$dataDates = $days ? [min(array_keys($days)), max(array_keys($days))] : [$from, $to];
// The chips anchor on the semester on screen, so Latest day and 7 days on a
// past semester are its last day and last week, not this week's.
$semDates = $semSpan;

// The two daily charts always show the 30 days ending on the range's last day,
// so a single day still opens on a month of context. Same shape and the same
// per-view filter as $rangeDays; the range itself still drives every number.
$trendFrom = (new DateTimeImmutable($to))->modify('-29 days')->format('Y-m-d');
$trendDays = [];
foreach ($days as $d => $classes) {
    if ($d < $trendFrom || $d > $to) continue;
    $mine = array_intersect_key($classes, $classStrength);
    if ($mine) $trendDays[$d] = $mine;
}

// Which preset chip the current range is, so the bar shows what you are
// looking at. Date-only strings must stay date-only: parsing them in the
// browser's local timezone used to make a 7-day click become an 8-day range.
// PHP uses the dashboard's Asia/Kolkata timezone (set in attendance.php), and
// DateTimeImmutable avoids strtotime treating "-6" like a timezone offset.
$presetRanges = [
    'latest' => [$semDates[1], $semDates[1]],
    'today' => [date('Y-m-d'), date('Y-m-d')],
    '7' => [(new DateTimeImmutable($semDates[1]))->modify('-6 days')->format('Y-m-d'), $semDates[1]],
    '30' => [(new DateTimeImmutable($semDates[1]))->modify('-29 days')->format('Y-m-d'), $semDates[1]],
];
$requestedPreset = $_GET['preset'] ?? '';
if (!isset($presetRanges[$requestedPreset])) $requestedPreset = '';

// `today` and `latest` can resolve to exactly the same dates. Keep the
// explicit intent from a chip click so the control the user selected lights
// up, while direct/custom ranges still fall back to their matching chip.
$activePreset = '';
if ($requestedPreset && [$from, $to] === $presetRanges[$requestedPreset]) {
    $activePreset = $requestedPreset;
} else {
    foreach (['latest', 'today', '7', '30'] as $preset) {
        if ([$from, $to] === $presetRanges[$preset]) {
            $activePreset = $preset;
            break;
        }
    }
}
$presetClass = fn(string $p): string => 'range-preset' . ($activePreset === $p ? ' is-active' : '');

// Attendance status band. Mirrored by attClass() in js/dashboard.js — change
// both together, and --att-* in dashboard.css with them.
function att_class(int $pct): string {
    if ($pct >= 75) return 'att-good';
    if ($pct >= 70) return 'att-warn';
    return 'att-low';
}

// When the numbers on screen were last written. The edge caches pages and the
// push can silently stop (see the debugging order in the project notes), so "is this
// stale?" is the first question anyone asks of this page and it had no answer
// on it. Both writers count: the hourly Google push replaces the cache file,
// and mark.php appends to its own store.
$writeTimes = [];
foreach ([ATTENDANCE_CACHE_FILE, function_exists('store_path') ? store_path('submissions') : null] as $f) {
    if ($f !== null && is_file($f)) $writeTimes[] = filemtime($f);
}
$lastWrite = $writeTimes ? max($writeTimes) : null;
$freshness = $lastWrite === null
    ? 'No data yet'
    : 'Updated ' . (date('Y-m-d', $lastWrite) === date('Y-m-d')
        ? date('H:i', $lastWrite)
        : date('j M, H:i', $lastWrite));

// Precomputed so the section heading can say how many schools actually
// reported before the grid that proves it is rendered.
$schoolTotals = [];
$reportingSchools = 0;
foreach ($groups as $sid => $sch) {
    $schoolTotals[$sid] = attendance_totals([$sid => $tree[$sid] ?? []]);
    if ($schoolTotals[$sid]['reported'] > 0) $reportingSchools++;
}

// "School of Engineering" -> "Engineering"; the tile has no room for the prefix.
$groupNoun = $isPartners ? 'partner' : 'school';

// The tabs are links, so switching keeps the range on screen.
$tabHref = fn(bool $partners): string => '?' . http_build_query(array_filter([
    'view' => $partners ? 'partners' : null,
    'sem' => $_GET['sem'] ?? null,
    'from' => $_GET['from'] ?? null, 'to' => $_GET['to'] ?? null, 'preset' => $_GET['preset'] ?? null,
]));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ADYPU Academic Dashboard</title>
<link rel="icon" href="img/favicon.png?v=<?= filemtime(__DIR__ . '/img/favicon.png') ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&family=IBM+Plex+Mono:wght@600;700&family=Playfair+Display:wght@700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="css/dashboard.css?v=<?= filemtime(__DIR__ . '/css/dashboard.css') ?>">
<meta name="theme-color" content="#7f1420">
<script>
// Inline and before the body on purpose: every range change is a full page
// load, and resolving the theme from a deferred script would flash white each
// time. data-theme is always set to a concrete value, so the stylesheet needs
// one selector rather than a media query saying the same thing again.
try {
  document.documentElement.dataset.theme = localStorage.getItem('adypu-theme')
    || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
} catch (e) {
  document.documentElement.dataset.theme = 'light';
}
</script>
</head>
<body>

<svg style="display:none" aria-hidden="true">
  <defs>
    <symbol id="icon-eng" viewBox="0 0 24 24">
      <path d="M11 10.27 7 3.34" />
      <path d="m11 13.73-4 6.93" />
      <path d="M12 22v-2" />
      <path d="M12 2v2" />
      <path d="M14 12h8" />
      <path d="m17 20.66-1-1.73" />
      <path d="m17 3.34-1 1.73" />
      <path d="M2 12h2" />
      <path d="m20.66 17-1.73-1" />
      <path d="m20.66 7-1.73 1" />
      <path d="m3.34 17 1.73-1" />
      <path d="m3.34 7 1.73 1" />
      <circle cx="12" cy="12" r="2" />
      <circle cx="12" cy="12" r="8" />
    </symbol>
    <symbol id="icon-holiday" viewBox="0 0 24 24">
      <rect width="18" height="18" x="3" y="4" rx="2" />
      <path d="M16 2v4" />
      <path d="M8 2v4" />
      <path d="M3 10h18" />
      <path d="m9.5 13.5 5 5" />
      <path d="m14.5 13.5-5 5" />
    </symbol>
    <symbol id="icon-event" viewBox="0 0 24 24">
      <path d="M4 22V4" />
      <path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1" />
    </symbol>
    <symbol id="icon-audit" viewBox="0 0 24 24">
      <rect width="8" height="4" x="8" y="2" rx="1" />
      <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2" />
      <path d="m9 14 2 2 4-4" />
    </symbol>
    <symbol id="icon-exam" viewBox="0 0 24 24">
      <path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8" />
      <path d="M8 8h4" />
      <path d="M8 12h3" />
      <path d="M8 16h5" />
      <path d="M18.4 2.6a2.1 2.1 0 0 1 3 3L16 11l-4 1 1-4Z" />
    </symbol>
    <symbol id="icon-mark" viewBox="0 0 24 24">
      <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7" />
      <path d="m9 11 3 3L22 4" />
    </symbol>
    <symbol id="icon-rooms" viewBox="0 0 24 24">
      <rect width="18" height="18" x="3" y="4" rx="2" />
      <path d="M16 2v4" />
      <path d="M8 2v4" />
      <path d="M3 10h18" />
      <path d="M10 10v11" />
    </symbol>
    <symbol id="icon-mgmt" viewBox="0 0 24 24">
      <path d="M3 3v16a2 2 0 0 0 2 2h16" />
      <path d="M18 17V9" />
      <path d="M13 17V5" />
      <path d="M8 17v-3" />
    </symbol>
    <symbol id="icon-law" viewBox="0 0 24 24">
      <path d="M12 3v18" />
      <path d="m19 8 3 8a5 5 0 0 1-6 0zV7" />
      <path d="M3 7h1a17 17 0 0 0 8-2 17 17 0 0 0 8 2h1" />
      <path d="m5 8 3 8a5 5 0 0 1-6 0zV7" />
      <path d="M7 21h10" />
    </symbol>
    <symbol id="icon-design" viewBox="0 0 24 24">
      <path d="M12 22a1 1 0 0 1 0-20 10 9 0 0 1 10 9 5 5 0 0 1-5 5h-2.25a1.75 1.75 0 0 0-1.4 2.8l.3.4a1.75 1.75 0 0 1-1.4 2.8z" />
      <circle cx="13.5" cy="6.5" r=".5" fill="currentColor" />
      <circle cx="17.5" cy="10.5" r=".5" fill="currentColor" />
      <circle cx="6.5" cy="12.5" r=".5" fill="currentColor" />
      <circle cx="8.5" cy="7.5" r=".5" fill="currentColor" />
    </symbol>
    <symbol id="icon-science" viewBox="0 0 24 24">
      <path d="M14 2v6a2 2 0 0 0 .245.96l5.51 10.08A2 2 0 0 1 18 22H6a2 2 0 0 1-1.755-2.96l5.51-10.08A2 2 0 0 0 10 8V2" />
      <path d="M6.453 15h11.094" />
      <path d="M8.5 2h7" />
    </symbol>
    <symbol id="icon-arch" viewBox="0 0 24 24">
      <path d="M10 18v-7" />
      <path d="M11.119 2.205a2 2 0 0 1 1.762 0l7.84 3.846A.5.5 0 0 1 20.5 7h-17a.5.5 0 0 1-.22-.949z" />
      <path d="M14 18v-7" />
      <path d="M18 18v-7" />
      <path d="M3 22h18" />
      <path d="M6 18v-7" />
    </symbol>
    <symbol id="icon-hosp" viewBox="0 0 24 24">
      <path d="M3 20a1 1 0 0 1-1-1v-1a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v1a1 1 0 0 1-1 1Z" />
      <path d="M20 16a8 8 0 1 0-16 0" />
      <path d="M12 4v4" />
      <path d="M10 4h4" />
    </symbol>
    <symbol id="icon-lib" viewBox="0 0 24 24">
      <path d="M12 5v16" />
      <path d="M20.001 19A2 2 0 0022 17V5a2 2 0 00-1.999-2L16 3.002A5 5 0 0012 5a5 5 0 00-4-2H4a2 2 0 00-2 2v12a2 2 0 001.999 2H8a5 5 0 014 2 5 5 0 014-2z" />
    </symbol>
    <symbol id="icon-film" viewBox="0 0 24 24">
      <path d="m12.296 3.464 3.02 3.956" />
      <path d="M20.2 6 3 11l-.9-2.4c-.3-1.1.3-2.2 1.3-2.5l13.5-4c1.1-.3 2.2.3 2.5 1.3z" />
      <path d="M3 11h18v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
      <path d="m6.18 5.276 3.1 3.899" />
    </symbol>
    <symbol id="icon-user" viewBox="0 0 24 24">
      <path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2" />
      <circle cx="12" cy="7" r="4" />
    </symbol>
    <symbol id="icon-out" viewBox="0 0 24 24">
      <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
      <path d="m16 17 5-5-5-5" />
      <path d="M21 12H9" />
    </symbol>
    <symbol id="icon-user-check" viewBox="0 0 24 24">
      <path d="m16 11 2 2 4-4" />
      <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
      <circle cx="9" cy="7" r="4" />
    </symbol>
    <symbol id="icon-refresh" viewBox="0 0 24 24">
      <path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8" />
      <path d="M21 3v5h-5" />
      <path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16" />
      <path d="M8 16H3v5" />
    </symbol>
    <symbol id="icon-x" viewBox="0 0 24 24">
      <path d="M18 6 6 18" />
      <path d="m6 6 12 12" />
    </symbol>
    <symbol id="icon-chevron" viewBox="0 0 24 24">
      <path d="m9 18 6-6-6-6" />
    </symbol>
    <symbol id="icon-term" viewBox="0 0 24 24">
      <rect width="18" height="18" x="3" y="4" rx="2" />
      <path d="M16 2v4" />
      <path d="M8 2v4" />
      <path d="M3 10h18" />
      <path d="M8 14h.01" />
      <path d="M12 14h.01" />
      <path d="M16 14h.01" />
      <path d="M8 18h.01" />
      <path d="M12 18h.01" />
    </symbol>
    <symbol id="icon-check" viewBox="0 0 24 24">
      <path d="M20 6 9 17l-5-5" />
    </symbol>
    <symbol id="icon-caret" viewBox="0 0 24 24">
      <path d="m6 9 6 6 6-6" />
    </symbol>
    <symbol id="icon-sun" viewBox="0 0 24 24">
      <circle cx="12" cy="12" r="4" />
      <path d="M12 2v2" />
      <path d="M12 20v2" />
      <path d="m4.93 4.93 1.41 1.41" />
      <path d="m17.66 17.66 1.41 1.41" />
      <path d="M2 12h2" />
      <path d="M20 12h2" />
      <path d="m6.34 17.66-1.41 1.41" />
      <path d="m19.07 4.93-1.41 1.41" />
    </symbol>
    <symbol id="icon-chart" viewBox="0 0 24 24">
      <path d="M3 3v18h18" />
      <path d="m19 9-5 5-4-4-3 3" />
    </symbol>
    <symbol id="icon-print" viewBox="0 0 24 24">
      <path d="M6 9V2h12v7" />
      <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
      <rect x="6" y="14" width="12" height="8" />
    </symbol>
    <symbol id="icon-moon" viewBox="0 0 24 24">
      <path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z" />
    </symbol>
  </defs>
</svg>

<?php
// The semester switcher, in the header beside the theme toggle: the semester
// is the scope of everything below it, chips and dates included, so it sits
// above them rather than among them. A <details> like the account menu (and
// closed by the same script in js/theme.js); each entry is a plain link to the
// whole of that semester.
$termLink = fn(array $s): string => '?' . http_build_query(array_filter([
    'view' => $isPartners ? 'partners' : null, 'sem' => $s['id'],
]));
ob_start(); ?>
<details class="account-menu term-menu no-print">
  <summary class="term-trigger" aria-label="Semester: <?= htmlspecialchars($semester['label']) ?>. Change semester">
    <svg class="term-icon" aria-hidden="true"><use href="#icon-term"/></svg>
    <span class="term-label"><span class="term-kind"><?= htmlspecialchars(strtok($semester['label'], ' ')) ?><span class="term-sem"> Sem</span></span> <span class="term-year"><?= htmlspecialchars($semester['year']) ?></span></span>
    <svg class="account-caret" aria-hidden="true"><use href="#icon-caret"/></svg>
  </summary>
  <div class="account-panel term-panel">
    <p class="term-panel-head">Semester</p>
    <?php foreach (semester_menu($days, $semesters) as $s): $on = $s['id'] === $semester['id']; ?>
    <a href="<?= htmlspecialchars($termLink($s)) ?>"<?= $on ? ' aria-current="true"' : '' ?>>
      <span class="term-option">
        <span class="term-option-name"><?= htmlspecialchars($s['label']) ?><?php if ($s['current']): ?><span class="term-now">Current</span><?php endif; ?></span>
        <span class="term-option-meta"><?= htmlspecialchars($s['span']) ?> &middot; <?= $s['days'] ? $s['days'] . ' day' . ($s['days'] === 1 ? '' : 's') . ' of data' : 'No data yet' ?></span>
      </span>
      <svg class="term-check" aria-hidden="true"><use href="#icon-check"/></svg>
    </a>
    <?php endforeach; ?>
  </div>
</details>
<?php site_header(SITE_NAME, 'attendance', ob_get_clean()); ?>

<main>

  <form class="range-bar<?= $isWholeSem ? ' is-sem' : '' ?>" method="get" id="range-form">
    <input type="hidden" name="preset" id="range-preset" value="<?= htmlspecialchars($activePreset) ?>">
    <?php if ($isPartners): ?><input type="hidden" name="view" value="partners"><?php endif; ?>
    <div class="range-presets">
      <button class="<?= $presetClass('latest') ?>" type="button" data-preset="latest" aria-pressed="<?= $activePreset === 'latest' ? 'true' : 'false' ?>"><?php /* Five chips have to fit one row on a 375px phone, or the dock grows a
             whole line. Only this label is long enough to matter. */ ?><span class="chip-wide">Latest day</span><span class="chip-narrow">Latest</span></button>
      <button class="<?= $presetClass('today') ?>" type="button" data-preset="today" aria-pressed="<?= $activePreset === 'today' ? 'true' : 'false' ?>">Today</button>
      <button class="<?= $presetClass('7') ?>" type="button" data-preset="7" aria-pressed="<?= $activePreset === '7' ? 'true' : 'false' ?>">7 days</button>
      <button class="<?= $presetClass('30') ?>" type="button" data-preset="30" aria-pressed="<?= $activePreset === '30' ? 'true' : 'false' ?>">30 days</button>
      <?php /* A fifth chip on a phone, and nothing at all on a desktop that has
               room for the inputs themselves. */ ?>
      <button class="range-preset range-more no-print" id="range-more" type="button" aria-expanded="false" aria-controls="range-dates">Dates</button>
    </div>
    <button class="range-summary" id="stat-summary" type="button">
      <span class="range-summary-top">
        <span class="range-summary-scope" id="stat-scope">Present &middot; <?= htmlspecialchars($rangeLabel) ?></span>
        <span class="range-updated" title="When the data behind this page was last written"><?= htmlspecialchars($freshness) ?></span>
      </span>
      <span class="range-summary-figures">
        <span class="range-summary-count" id="stat-count"<?= $totals['reported'] ? '' : ' hidden' ?>><span id="stat-present"><?= $totals['present'] ?></span><span class="range-summary-sep">/</span><span id="stat-strength"><?= $totals['strength_reported'] ?></span></span>
        <?php if ($totals['reported']): ?>
        <span class="att-pct <?= att_class($overallPct) ?>" id="stat-pct"><?= $overallPct ?>%</span>
        <?php else: ?>
        <span class="range-summary-empty" id="stat-pct">No reports yet</span>
        <?php endif; ?>
        <span class="range-summary-coverage"><span id="stat-reported"><?= $totals['reported'] ?></span> of <span id="stat-classes"><?= $totals['classes'] ?></span> reported</span>
        <svg class="range-summary-icon" aria-hidden="true"><use href="#icon-chevron"/></svg>
      </span>
      <?php /* Enrolment, from the structure rather than any form. Only the
               classes a school gave a real count for, so the class count
               rides along whenever that is not all of them, the same way
               attendance says how many reported. Rescoped by updateStats(). */ ?>
      <span class="range-summary-enrolled" id="stat-enrolled">
        <span id="stat-enrolled-figure"<?= $totals['enrolled_classes'] ? '' : ' hidden' ?>><span class="range-summary-enrolled-count" id="stat-enrolled-count"><?= $totals['enrolled'] ?></span> students enrolled</span>
        <span id="stat-enrolled-cover"<?= $totals['enrolled_classes'] && $totals['enrolled_classes'] < $totals['classes'] ? '' : ' hidden' ?>>&middot; <span id="stat-enrolled-classes"><?= $totals['enrolled_classes'] ?></span> of <span id="stat-enrolled-of"><?= $totals['classes'] ?></span> classes</span>
        <span id="stat-enrolled-none"<?= $totals['enrolled_classes'] ? ' hidden' : '' ?>>Enrolment not known yet</span>
      </span>
    </button>
    <div class="range-dates" id="range-dates">
      <label for="range-from">From</label>
      <input type="date" id="range-from" name="from" value="<?= htmlspecialchars($from) ?>" min="<?= htmlspecialchars($dataDates[0]) ?>" max="<?= htmlspecialchars(date('Y-m-d')) ?>">
      <label for="range-to">To</label>
      <input type="date" id="range-to" name="to" value="<?= htmlspecialchars($to) ?>" min="<?= htmlspecialchars($dataDates[0]) ?>" max="<?= htmlspecialchars(date('Y-m-d')) ?>">
      <?php /* No Apply: a date applies as soon as it is complete (js/dashboard.js).
               This invisible one keeps Enter submitting, since a form with two
               fields and no submit button ignores it. */ ?>
      <button class="sr-only" type="submit" tabindex="-1">Show this range</button>
      <?php /* The report page is the PDF now: pick schools, years and which
               classes, then Export PDF there. Partners have no report yet, so
               their tab keeps printing the page as it stands. */ ?>
      <?php if ($isPartners): ?>
      <button class="range-export no-print" id="range-export" type="button" title="In the print dialog, choose Save as PDF: the Windows Print to PDF driver ignores the page orientation and the file name."><svg aria-hidden="true"><use href="#icon-print"/></svg>Export PDF</button>
      <?php else: ?>
      <a class="range-export no-print" id="range-report" href="report.php?<?= htmlspecialchars(http_build_query(['from' => $from, 'to' => $to])) ?>" title="Pick schools, years and classes, then save it as a PDF"><svg aria-hidden="true"><use href="#icon-print"/></svg>Report / PDF</a>
      <?php endif; ?>
    </div>
    <span class="print-range">Date range: <?= htmlspecialchars($rangeLabel) ?> &middot; <?= htmlspecialchars($freshness) ?></span>
  </form>

  <?php /* Partners keep their own calendar, so a school holiday says nothing here. */ ?>
  <?php $calendar = $isPartners ? [] : calendar_all(); ?>
  <?= calendar_strips($calendar, $from, $to) ?>

  <div id="tab-adypu" class="tab-panel">
    <nav class="breadcrumb" id="breadcrumb" aria-label="Drill-down path" hidden></nav>

    <section class="tile-section" id="schools-section">
      <div class="section-title">
        <?php /* Moved here from the header: it filters this grid and everything
                 under it, and in the header it read as a page of its own. Links,
                 so switching keeps the range on screen. */ ?>
        <nav class="scope-tabs" aria-label="View">
          <h2 class="sr-only"><?= $isPartners ? 'Knowledge partners' : 'Schools' ?></h2>
          <a href="<?= htmlspecialchars($tabHref(false)) ?>"<?= $isPartners ? '' : ' aria-current="page"' ?>>Schools</a>
          <a href="<?= htmlspecialchars($tabHref(true)) ?>"<?= $isPartners ? ' aria-current="page"' : '' ?>>Knowledge partners</a>
        </nav>
        <?php /* How many schools filed anything, not just how many exist. Eight
                 "Not reported" tiles beside one real number made the page read
                 as empty when it was not; the heading now says which it is. */ ?>
        <span class="section-meta" id="schools-meta"><?= $reportingSchools ?> of <?= count($groups) ?> reporting</span>
      </div>
      <div class="tile-grid schools-grid" id="schools-grid" data-reporting="<?= $reportingSchools ?>">
        <?php foreach ($groups as $id => $school):
          $st = $schoolTotals[$id];
          $stPct = attendance_pct($st);
        ?>
        <button class="tile school-tile<?= $st['reported'] === 0 ? ' tile-quiet' : '' ?>" type="button" data-school="<?= htmlspecialchars($id) ?>">
          <?php /* A partner has no school symbol, and one shared handshake on
                   eleven tiles told them apart by nothing; its initial does. */ ?>
          <?php if ($isPartners): ?>
          <span class="tile-monogram" aria-hidden="true"><?= htmlspecialchars(mb_substr($school['name'], 0, 1)) ?></span>
          <?php else: ?>
          <svg class="tile-icon-svg"><use href="#icon-<?= htmlspecialchars($id) ?>"/></svg>
          <?php endif; ?>
          <span class="tile-label"><?= htmlspecialchars($school['name']) ?></span>
          <?php if ($st['classes'] === 0): ?>
          <span class="tile-stat tile-unreported">No programs yet</span>
          <span class="division-bar"><span class="division-bar-fill" style="width:0"></span></span>
          <?php /* "Students" is real headcounts only, as in the summary card:
                   a school with none says just "Not reported". */ ?>
          <?php elseif ($st['reported'] === 0 && $st['enrolled_classes'] === 0): ?>
          <span class="tile-stat tile-unreported">Not reported</span>
          <span class="division-bar"><span class="division-bar-fill" style="width:0"></span></span>
          <?php elseif ($st['reported'] === 0): ?>
          <span class="tile-stat tile-unreported"><?= $st['enrolled'] ?> students</span>
          <span class="division-bar"><span class="division-bar-fill" style="width:0"></span></span>
          <span class="tile-meta">Not reported</span>
          <?php else: ?>
          <span class="tile-stat"><?= $st['present'] ?><span class="tile-stat-sep">/</span><?= $st['strength_reported'] ?> &middot; <span class="att-pct <?= att_class($stPct) ?>"><?= $stPct ?>%</span></span>
          <span class="division-bar"><span class="division-bar-fill <?= att_class($stPct) ?>" style="width:<?= $stPct ?>%"></span></span>
          <span class="tile-meta<?= $st['reported'] < $st['classes'] ? ' tile-meta-gap' : '' ?>"><?= $st['reported'] ?> of <?= $st['classes'] ?> classes reported</span>
          <?php endif; ?>
        </button>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="tile-section" id="years-section" hidden>
      <div class="section-title">
        <h2>Years</h2>
        <span class="section-meta" id="years-meta"></span>
      </div>
      <div class="tile-grid years-grid" id="years-grid"></div>
    </section>

    <section class="tile-section" id="branches-section" hidden>
      <div class="section-title">
        <h2><?= $isPartners ? 'Programs' : 'Branches' ?></h2>
        <span class="section-meta" id="branches-meta"></span>
      </div>
      <div class="tile-grid branches-grid" id="branches-grid"></div>
    </section>

    <section class="tile-section" id="divisions-section" hidden>
      <div class="section-title">
        <h2>Divisions</h2>
        <span class="section-meta" id="divisions-meta"></span>
      </div>
      <div class="tile-grid divisions-grid" id="divisions-grid"></div>
    </section>

    <section class="tile-section">
      <div class="section-title">
        <h2>Insights</h2>
        <span class="section-meta" id="charts-scope"></span>
      </div>
      <div class="chart-grid">
        <figure class="chart-card">
          <figcaption>Present vs absent</figcaption>
          <div class="chart-body" id="chart-donut"></div>
        </figure>
        <figure class="chart-card">
          <figcaption>Attendance by day <span class="chart-caption-note">Last 30 days</span></figcaption>
          <div class="chart-body" id="chart-trend"></div>
        </figure>
        <figure class="chart-card">
          <figcaption>Classes reporting each day <span class="chart-caption-note">Last 30 days</span></figcaption>
          <div class="chart-body" id="chart-compliance"></div>
        </figure>
        <figure class="chart-card chart-wide">
          <figcaption><span id="chart-compare-title">Compare schools</span> <span class="chart-caption-note">Click one to open it</span></figcaption>
          <div class="chart-body" id="chart-compare"></div>
        </figure>
        <?php /* A row of its own, so the two cards share the full width
                 rather than leave a hole in the grid above. */ ?>
        <div class="chart-row">
          <figure class="chart-card">
            <figcaption>Attendance by lecture hour</figcaption>
            <div class="chart-body" id="chart-hours"></div>
          </figure>
          <figure class="chart-card">
            <figcaption>Attendance by weekday <span class="chart-caption-note">Last 30 days</span></figcaption>
            <div class="chart-body" id="chart-weekdays"></div>
          </figure>
        </div>
      </div>
    </section>

    <!-- Every class under the current selection, filled by js/charts.js. Shown
         only when the selection still has more than one group under it (a
         school, or a year of a school that has branches): drill as far as a
         branch and the divisions grid above already is this table, so printing
         both would say everything twice. -->
    <section class="tile-section" id="breakdown-section" hidden>
      <div class="section-title">
        <h2>Class breakdown</h2>
        <span class="section-meta" id="breakdown-meta"></span>
      </div>
      <table class="report-table">
        <thead>
          <tr>
            <th scope="col">Class</th>
            <th scope="col">Lectures</th>
            <th scope="col">Present</th>
            <th scope="col">Attendance</th>
          </tr>
        </thead>
        <tbody id="breakdown-rows"></tbody>
      </table>
    </section>

    <!-- The range, day by day. Filled by js/charts.js from the same scoped
         series the trend chart draws, so it follows the drill-down; hidden on a
         single-day range, where it would only repeat the stat tiles. Its real
         job is the PDF: a chart shows the shape of a fortnight, but a report
         has to state the numbers it was read from. -->
    <section class="tile-section" id="daybyday-section" hidden>
      <div class="section-title">
        <h2>Day by day</h2>
        <span class="section-meta" id="daybyday-meta"></span>
      </div>
      <table class="report-table">
        <thead>
          <tr>
            <th scope="col">Date</th>
            <th scope="col">Classes reported</th>
            <th scope="col">Present</th>
            <th scope="col">Attendance</th>
          </tr>
        </thead>
        <tbody id="daybyday-rows"></tbody>
      </table>
    </section>
  </div>

</main>

<?php site_footer(); ?>

<div id="division-modal" class="modal-backdrop" hidden>
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modal-title">
    <div class="modal-header">
      <div class="modal-heading">
        <h2 id="modal-title">Division-wise Attendance</h2>
        <p class="modal-subtitle" id="modal-subtitle"></p>
      </div>
      <div class="modal-actions">
        <button id="modal-refresh" class="icon-btn" type="button" aria-label="Refresh"><svg><use href="#icon-refresh"/></svg></button>
        <button id="modal-close" class="icon-btn" type="button" aria-label="Close"><svg><use href="#icon-x"/></svg></button>
      </div>
    </div>
    <div class="division-grid" id="division-grid"></div>
    <div class="division-total" id="division-total"></div>
  </div>
</div>

<script>
  window.ATTENDANCE_DATA = <?= json_encode($tree) ?>;
  <?php
  // On the partner view these are the partners, which is all the scripts need.
  // Whether a strength is invented rides on each division ('estimated'), so
  // every tile, row and table can tell it from a counted one without a lookup.
  ?>
  window.SCHOOLS = <?= json_encode($groups) ?>;
  window.DASHBOARD_VIEW = <?= json_encode([
      'partners' => $isPartners, 'noun' => $groupNoun,
      // How the drill-down walks the schools that are not year > branch
      // (structure.php says which, and why).
      'programFirst' => PROGRAM_FIRST_SCHOOLS, 'flatYears' => (object) FLAT_YEARS,
  ]) ?>;
  window.ATTENDANCE_RANGE = <?= json_encode([
      'from' => $from, 'to' => $to, 'label' => $rangeLabel,
      'latest' => $semDates[1], 'earliest' => $dataDates[0],
      'semester' => $semester['id'],
  ]) ?>;
  // Per-day, per-class present counts for the range on screen, and every
  // class's strength: between them the charts can rescope to any drill-down
  // without another request.
  window.ATTENDANCE_DAYS = <?= json_encode((object) $rangeDays) ?>;
  window.CLASS_STRENGTH = <?= json_encode($classStrength) ?>;
  // The last 30 days to the range's end, for Attendance by day and Classes
  // reporting each day only.
  window.TREND_DAYS = <?= json_encode((object) $trendDays) ?>;
  window.CALENDAR_DAYS = <?= json_encode((object) calendar_chart_days($calendar, (new DateTimeImmutable($to))->modify('-29 days')->format('Y-m-d'), $to)) ?>;
</script>
<script src="js/theme.js?v=<?= filemtime(__DIR__ . '/js/theme.js') ?>"></script>
<script src="js/charts.js?v=<?= filemtime(__DIR__ . '/js/charts.js') ?>"></script>
<script src="js/dashboard.js?v=<?= filemtime(__DIR__ . '/js/dashboard.js') ?>"></script>
</body>
</html>
