<?php
// The Exams tab: the exam schedule, who is on invigilation duty at each paper,
// and whether they reported by the reporting time (includes/exams.php).
// Anyone may look; an admin or the exam cell list changes things (exam_can_edit(),
// with exam_can_mark() the hook for a future exam cell coordinator). Views:
//   By exam         the schedule by date, with who is allocated (the default)
//   Faculty duties  every faculty member and the duties they hold
//   Report          attendance over a date and time window, printable
// ?e=<id> is one exam: its duties, and the attendance form.

require_once __DIR__ . '/includes/exams.php';
require_once __DIR__ . '/includes/exams-doc.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/page.php';
require_once __DIR__ . '/includes/traffic.php';

header('Cache-Control: no-store');
auth_boot();
traffic_hit('exams');
$me = auth_user() ?? [];
$canEdit = $me && exam_can_edit($me);
$isAdmin = !empty($me['admin']);
$canMark = $me && exam_can_mark($me);

$t = timetable_read();
$faculty = $t ? timetable_faculty($t) : [];
$data = exam_data();
$emails = exam_emails(auth_data()['users'], $faculty);
$today = date('Y-m-d');

$e = fn($v): string => htmlspecialchars((string) $v);
$validDate = fn(string $d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4)) ? $d : '';
$validTime = fn(string $v): string => preg_match('/^\d{2}:\d{2}$/', $v) && exam_min($v) >= 0 ? $v : '';
$schoolName = fn(string $id): string => SCHOOLS[$id]['name'] ?? $id;
$short = fn(string $id): string => preg_replace('/^School of /', '', $schoolName($id));
$day = fn(string $d): string => $d === '' ? '' : date('D j M Y', strtotime($d));

$eid = (string) ($_GET['e'] ?? $_POST['e'] ?? '');
$exam = $data['exams'][$eid] ?? null;
if ($eid !== '' && $exam === null) http_response_code(404);

$school = (string) ($_GET['school'] ?? '');
if (!isset(SCHOOLS[$school])) $school = '';
$from = $validDate((string) ($_GET['from'] ?? ''));
$to = $validDate((string) ($_GET['to'] ?? ''));
$tFrom = $validTime((string) ($_GET['tfrom'] ?? ''));
$tTo = $validTime((string) ($_GET['tto'] ?? ''));
$alloc = in_array($_GET['alloc'] ?? '', ['full', 'short'], true) ? (string) $_GET['alloc'] : '';
// The status every view can be narrowed to: Not marked, On time, Late, Absent.
$st = isset(EXAM_STATUS_LABEL[$_GET['st'] ?? '']) ? (string) $_GET['st'] : '';
// Upcoming (today on, the default), past (read only), or both.
$when = in_array($_GET['when'] ?? '', ['past', 'all'], true) ? (string) $_GET['when'] : '';
// The semester the site is on bounds the schedule when no dates are given. A
// semester already over has no upcoming exams, so it opens on all of them.
$sem = semester_shown();
if ($from === '' && $to === '' && $eid === '') {
    [$from, $to] = [$sem['from'], $sem['to']];
    if (!isset($_GET['when']) && $sem['to'] < $today) $when = 'all';
}

$tabs = ['exams' => 'By exam', 'chart' => 'Duty chart', 'faculty' => 'Faculty duties', 'report' => 'Report'];
$view = (string) ($_GET['view'] ?? '');
if ($view === 'roster') $view = 'chart'; // the old Duty roster tab's links
$view = isset($tabs[$view]) || $view === 'letter' ? $view : 'exams';

// The filters every view carries, as a query string.
$keep = fn(array $more = []): string => http_build_query(array_filter($more + ['school' => $school, 'from' => $from, 'to' => $to, 'alloc' => $alloc,
    'st' => $st, 'when' => $when, 'tfrom' => $tFrom, 'tto' => $tTo], fn($v) => $v !== ''));
$hasStatus = fn(array $rows): array => $st === '' ? $rows : array_values(array_filter($rows, fn($r) => $r['duty']['status'] === $st));

// --- Changes, all back to a GET ---------------------------------------------
$error = '';
$info = [];
$here = fn(array $q): string => 'exams.php?' . http_build_query($q);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $back = $exam ? ['e' => $eid] : [];
    $needsMark = $action === 'mark';
    $back += array_filter(['st' => (string) ($_POST['st'] ?? '')], fn($v) => isset(EXAM_STATUS_LABEL[$v]));
    if (!$me) {
        $error = 'Please sign in to change anything here.';
    } elseif (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        // PHP drops the whole post, csrf included, when it is over post_max_size.
        $error = 'That file is too big to upload. Please keep it under 2 MB.';
    } elseif (!csrf_ok()) {
        $error = 'That form expired. Please try again.';
    } elseif ($needsMark ? !$canMark : !$canEdit) {
        $error = 'Only an admin can change exams.';
    } elseif ($exam && exam_is_past($exam) && in_array($action, ['update', 'delete', 'assign', 'mark', 'auto'], true)) {
        $error = 'This exam is over. Past exams are kept as they were and cannot be changed.';
    } else {
        $by = (string) $me['email'];
        $done = $action;
        switch ($action) {
            case 'add':
                $error = exam_add($_POST + ['need' => (int) ($_POST['need'] ?? 0)], $by);
                break;
            case 'import':
                $f = $_FILES['file'] ?? [];
                if (empty($f['tmp_name']) || ($f['error'] ?? 0) !== UPLOAD_ERR_OK) {
                    $error = 'Please choose a .csv or .xlsx file to upload.';
                } elseif (!preg_match('/\.(csv|xlsx)$/i', (string) $f['name'])) {
                    $error = 'The schedule must be a .csv or .xlsx file.';
                } else {
                    try {
                        [$added, $updated, $problems] = exam_import(exam_read_rows($f['tmp_name'], (string) $f['name']), $faculty, $by, !empty($_POST['sample']), (string) ($_POST['school'] ?? ''));
                        $info = ['added' => $added, 'updated' => $updated, 'problems' => $problems];
                        $data = exam_data();
                    } catch (Throwable $x) {
                        $error = 'That file could not be read. Download the format and try again.';
                    }
                }
                break;
            case 'auto':
                $ids = array_keys(exam_list($data, $school, $from, $to));
                if ($exam) $ids = [$eid];
                $n = exam_auto_allocate($t ?: [], $faculty, $ids, $by);
                $back += ['n' => $n];
                break;
            case 'sample':
                if ($data['exams']) { $error = 'Sample data is only loaded onto an empty schedule.'; break; }
                $back += ['n' => exam_sample($t ?: [], $faculty, $by)];
                break;
            case 'clear_sample':
                exam_clear_sample();
                break;
            case 'staff':
                if (!$isAdmin) { $error = 'Only an admin can change who runs exams.'; break; }
                $bad = exam_set_staff((string) ($_POST['staff'] ?? ''));
                if ($bad) $error = 'Not an email, so left out: ' . implode(', ', $bad) . '. The rest were saved.';
                break;
            case 'sign':
                $sk = (string) ($_POST['sign_school'] ?? '');
                exam_set_signatories(isset(SCHOOLS[$sk]) ? $sk : '', (array) ($_POST['sign_role'] ?? []), (array) ($_POST['sign_name'] ?? []));
                $back = ['view' => 'chart'] + array_filter(['school' => isset(SCHOOLS[$sk]) ? $sk : '']);
                break;
            case 'update':
                if (!$exam) { $error = 'That exam is gone.'; break; }
                $error = exam_update($eid, $_POST + ['need' => (int) ($_POST['need'] ?? 0)]);
                break;
            case 'delete':
                if (!$exam) { $error = 'That exam is gone.'; break; }
                exam_delete($eid);
                $back = [];
                break;
            case 'assign':
                if (!$exam) { $error = 'That exam is gone.'; break; }
                $error = exam_assign($eid, (string) ($_POST['person'] ?? ''), $faculty, (string) ($_POST['role'] ?? ''), (string) ($_POST['email'] ?? ''), $by);
                break;
            case 'mark':
                if (!$exam) { $error = 'That exam is gone.'; break; }
                if (isset($_POST['remove'])) {
                    $rid = (string) $_POST['remove'];
                    if (($data['duties'][$rid]['exam'] ?? '') === $eid) exam_unassign($rid);
                    $done = 'remove';
                } elseif (isset($_POST['quick'])) {
                    // One-click buttons: "<duty id>:<status>".
                    [$qid, $qs] = explode(':', (string) $_POST['quick'], 2) + ['', ''];
                    $back += ['n' => exam_set_status($eid, $qid, $qs, $emails, $by)];
                    $done = 'quick';
                } else {
                    exam_remarks($eid, (array) ($_POST['remark'] ?? []), $by);
                }
                break;
            default:
                $error = 'Unknown action.';
        }
        if ($error === '' && $action !== 'import') {
            header('Location: ' . $here($back + ['done' => $done]));
            exit;
        }
    }
    $data = exam_data();
    $exam = $data['exams'][$eid] ?? null;
}

// A past exam is shown, never changed: no edit, duty or attendance controls.
$locked = $exam !== null && exam_is_past($exam);
if ($locked) $canEdit = $canMark = false;

// --- The lists ---------------------------------------------------------------
$list = exam_list($data, $school, $from, $to);
if ($when === '') $list = array_filter($list, fn($x) => !exam_is_past($x));
if ($when === 'past') $list = array_reverse(array_filter($list, fn($x) => exam_is_past($x)), true);
if ($alloc !== '') $list = array_filter($list, fn($x) => ($alloc === 'short') === (exam_short($data, $x['id']) > 0));
if ($st !== '') $list = array_filter($list, fn($x) => in_array($st, array_column(exam_duties_of($data, $x['id']), 'status'), true));
$scopeRows = exam_report_rows($data, $school, $from, $to, '', '');
// A faculty member's key in every per-person list: their timetable id, or
// their name as written when it matched no one.
$personKey = fn(array $duty): string => $duty['person'] !== '' ? $duty['person'] : 'name:' . strtolower($duty['name']);
$counts = exam_counts($scopeRows);
$hasSample = (bool) array_filter($data['exams'], fn($x) => !empty($x['sample']));

// --- Exports -------------------------------------------------------------------
$csv = function (string $name, array $rows) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $out = fopen('php://output', 'w');
    // Excel reads a CSV as the local code page unless it starts with a BOM.
    fwrite($out, "\xEF\xBB\xBF");
    foreach ($rows as $r) fputcsv($out, $r, ',', '"', '');
    fclose($out);
    exit;
};
// An Excel file, header bold and each status cell coloured the way the page
// colours it, so it can be forwarded as it is. Built in cache/ (the one
// folder this host lets us write and is not data/) and deleted once sent.
$xlsx = function (string $name, array $rows, array $cols = []) use ($csv) {
    $cols = $cols ?: (count($rows[0] ?? []) === 8 ? [30, 24, 8, 9, 8, 8, 11, 90] : [16, 20, 10, 24, 26, 34, 14, 26, 16, 12, 10, 30]);
    if (!class_exists('ZipArchive')) $csv(preg_replace('/\.xlsx$/', '.csv', $name), array_map(fn($r) => array_map(fn($c) => is_array($c) ? $c[1] : $c, $r), $rows));
    require_once __DIR__ . '/includes/xlsx-write.php';
    $tmp = __DIR__ . '/cache/export-' . bin2hex(random_bytes(6)) . '.xlsx';
    write_xlsx($tmp, ['Exam duties' => ['cols' => $cols, 'rows' => $rows]]);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
};
// The roster: every exam in the list, one row per duty (an exam nobody is on
// yet still gets its row).
$rosterRows = [];
foreach ($list as $id => $x) {
    $ds = exam_duties_of($data, $id);
    if ($st !== '') $ds = array_filter($ds, fn($d) => $d['status'] === $st);
    if (!$ds) $rosterRows[] = ['exam' => $x, 'duty' => []];
    foreach ($ds as $did => $d) $rosterRows[] = ['id' => $did, 'exam' => $x, 'duty' => $d];
}
// Faculty duties: only people who actually hold a duty in this window. The
// school filter is the exam's school; a status keeps those with one such duty.
$facPeople = [];
foreach (exam_report_rows($data, $school, $from, $to, '', '') as $r) {
    $k = $personKey($r['duty']);
    $facPeople[$k] ??= ['name' => $r['duty']['name'], 'schools' => [], 'rows' => []];
    $facPeople[$k]['schools'][] = $r['exam']['school'];
    $facPeople[$k]['rows'][] = $r;
}
if ($st !== '') $facPeople = array_filter($facPeople, fn($p) => in_array($st, array_map(fn($r) => $r['duty']['status'], $p['rows']), true));
uasort($facPeople, fn($a, $b) => [-count($a['rows']), timetable_person($a['name'])] <=> [-count($b['rows']), timetable_person($b['name'])]);
$repRows = $hasStatus(exam_report_rows($data, $school, $from, $to, $tFrom, $tTo));
$letterKey = (string) ($_GET['p'] ?? '');
$letterRows = $view === 'letter' ? array_values(array_filter($hasStatus(exam_report_rows($data, $school, $from, $to, '', '')), fn($r) => $personKey($r['duty']) === $letterKey)) : [];

// The one document the Export menu hands out for this view (includes/exams-doc.php).
$rangeLabel = $from !== '' || $to !== '' ? ($from !== '' ? $day($from) : 'start') . ' to ' . ($to !== '' ? $day($to) : 'end') : '';
$scope = implode(', ', array_filter([$school !== '' ? $schoolName($school) : 'All schools', $rangeLabel,
    $view === 'report' && ($tFrom !== '' || $tTo !== '') ? 'starting ' . exam_clock($tFrom ?: '00:00') . ' to ' . exam_clock($tTo ?: '23:59') : '',
    $st !== '' ? EXAM_STATUS_LABEL[$st] : '']));
$fileBit = ($school ?: 'all-schools') . ($st !== '' ? "-$st" : '') . "-$today";
if ($exam !== null) {
    $doc = exam_doc_sheet($exam, exam_duties_of($data, $eid));
} elseif ($view === 'faculty') {
    $doc = exam_doc_faculty($facPeople, $scope, $fileBit);
} elseif ($view === 'report') {
    $doc = exam_doc_report($repRows, $scope, $fileBit);
} elseif ($view === 'letter') {
    $d0 = $letterRows[0]['duty'] ?? ['name' => '', 'email' => '', 'person' => ''];
    $doc = exam_doc_letter($d0['name'], $letterRows, $d0['email'] !== '' ? $d0['email'] : (string) ($emails[$d0['person']] ?? ''), $scope);
} elseif ($view === 'chart') {
    $doc = exam_doc_chart($data, $list, $st, $scope, $fileBit);
    $doc['cols'] = array_merge([7, 30], array_fill(0, max(0, count($doc['sheet'][1] ?? []) - 3), 13), [8]);
} else {
    $doc = exam_doc_roster($rosterRows, $scope, $fileBit);
}
// Every document but a duty letter is signed off by the exam cell's signatories.
if ($view !== 'letter' || $exam !== null) {
    $doc['sign'] = exam_signatories($data, $exam !== null ? $exam['school'] : $school);
    $doc['text'] = rtrim($doc['text']) . "

" . exam_doc_sign_text($doc['sign']);
}
$export = (string) ($_GET['export'] ?? '');
if ($export === 'xlsx') $xlsx($doc['file'], $doc['sheet'], $doc['cols'] ?? []);
// The upload's own format, for an admin to fill in or re-upload.
if ($export === 'template') $csv('exam-schedule-' . ($school ?: 'all-schools') . "-$today.csv", exam_export_rows($data, $list));
$printDoc = !empty($_GET['doc']);

// --- Page ----------------------------------------------------------------------
$pill = fn(string $s): string => '<span class="status exm-st-' . $s . '">' . $e(EXAM_STATUS_LABEL[$s] ?? $s) . '</span>';
$span = fn(array $x): string => exam_clock($x['start']) . ' - ' . exam_clock($x['end']);
$titleBits = $exam ? ['Exam', $exam['subject'], $exam['class']] : ['Exam duties', $view === 'letter' ? ($letterRows[0]['duty']['name'] ?? 'Duty letter') : $tabs[$view], $st !== '' ? EXAM_STATUS_LABEL[$st] : '', $school !== '' ? $short($school) : '', $rangeLabel,
    $view === 'report' && ($tFrom !== '' || $tTo !== '') ? trim("$tFrom to $tTo") : '', date('j M Y')];
// The title is the saved PDF's file name, so the document's own when printing one.
page_head($printDoc ? $doc['title'] . ' - ' . $doc['scope'] . ' - ' . date('j M Y') : implode(' - ', array_filter($titleBits)), 'page-wide page-audit page-exams' . ($printDoc ? ' exm-print-doc' : ''), 'exams');
page_notice('warn', $error);
if ($info) {
    page_notice('ok', "Schedule uploaded: {$info['added']} added, {$info['updated']} updated.");
    foreach (array_slice($info['problems'], 0, 20) as $p) page_notice('warn', $p);
    if (count($info['problems']) > 20) page_notice('warn', 'And ' . (count($info['problems']) - 20) . ' more.');
}
$done = (string) ($_GET['done'] ?? '');
$n = (int) ($_GET['n'] ?? 0);
if ($error === '' && !$info && $done !== '') page_notice('ok', match ($done) {
    'add' => 'Exam added.', 'auto' => $n ? "Allocated $n invigilator" . ($n === 1 ? '' : 's') . '.' : 'Nobody free was found to allocate.',
    'sample' => "Loaded $n sample exams. They can be removed again.", 'clear_sample' => 'Sample data removed.',
    'quick' => 'Status updated.' . ($n ? ' A late email is queued; it is sent within a few minutes.' : ''), 'update' => 'Exam details saved.',
    'sign' => 'Signatures saved.', 'delete' => 'Exam deleted.', 'assign' => 'Invigilator added.', 'remove' => 'Invigilator removed.',
    'mark' => 'Remarks saved.',
    default => 'Saved.',
});
// The one Export menu: the same five ways out on every view, each for exactly
// what the view shows with its filters.
$query = $_GET;
unset($query['done'], $query['n'], $query['export'], $query['doc']);
$selfUrl = fn(array $more): string => 'exams.php?' . http_build_query($query + $more);
$exportMenu = '<details class="exm-export no-print"><summary class="range-export"><svg aria-hidden="true"><use href="#icon-download"/></svg>Export</summary><div class="exm-export-menu">'
    . '<a href="' . $e($selfUrl(['doc' => 1])) . '" target="_blank" rel="noopener"><strong>PDF</strong><small>A clean printable page, opens in a new tab</small></a>'
    . '<a href="' . $e($selfUrl(['export' => 'xlsx'])) . '"><strong>Excel</strong><small>The same, as a spreadsheet</small></a>'
    . '<button type="button" data-copy="exm-share-text"><strong>Copy as text</strong><small>To paste into an email or chat</small></button>'
    . '<a href="' . $e('mailto:' . rawurlencode($doc['email']) . '?subject=' . rawurlencode($doc['subject']) . '&body=' . rawurlencode($doc['text'])) . '"><strong>Email</strong><small>' . ($doc['email'] !== '' ? 'To ' . $e($doc['email']) : 'Opens your mail app') . '</small></a>'
    . '<a href="' . $e('https://wa.me/?text=' . rawurlencode($doc['text'])) . '" target="_blank" rel="noopener"><strong>WhatsApp</strong><small>Send as a message</small></a>'
    . '</div><textarea id="exm-share-text" class="sr-only" readonly aria-hidden="true" tabindex="-1">' . $e($doc['text']) . '</textarea></details>';

if ($printDoc): ?>
<div class="exm-print-bar no-print">
  <a class="btn-quiet" href="<?= $e($selfUrl([])) ?>">Back to the page</a>
  <button class="btn-primary" type="button" onclick="window.print()">Print / save as PDF</button>
  <?= $exportMenu ?>
</div>
<?= exam_doc_html($doc) ?>
<script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });</script>
<script src="js/exams.js?v=<?= filemtime(__DIR__ . '/js/exams.js') ?>"></script>
<?php page_foot(); exit; endif;
?>
<svg style="display:none" aria-hidden="true"><defs>
  <symbol id="icon-print" viewBox="0 0 24 24"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></symbol>
  <symbol id="icon-lock" viewBox="0 0 24 24"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></symbol>
  <symbol id="icon-download" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/></symbol>
</defs></svg>
<div class="aud-head">
  <div>
    <h2>Exam duties</h2>
    <p class="aud-sub">Invigilation allocation and attendance &middot; as of <?= $e(date('D j M Y')) ?></p>
  </div>
  <div class="aud-head-end">
    <nav class="tt-seg page-tabs no-print" aria-label="Section">
      <?php foreach ($tabs as $k => $l): ?>
      <a href="exams.php?<?= $e($keep(['view' => $k === 'exams' ? '' : $k])) ?>"<?= $k === $view && $exam === null ? ' aria-current="page"' : '' ?>><?= $l ?></a>
      <?php endforeach; ?>
    </nav>
    <?= $exportMenu ?>
  </div>
</div>

<?php
$tileCounts = $exam ? exam_counts(array_map(fn($did) => ['duty' => $data['duties'][$did], 'exam' => $exam], array_keys(exam_duties_of($data, $eid)))) : $counts;
?>
<?php $needed = $tileCounts['duties'] - $tileCounts['na']; // a reserve not called on is nobody's attendance ?>
<div class="aud-due exm-due<?= in_array($view, ['chart', 'letter'], true) && !$exam ? ' no-print' : '' ?>">
  <span class="aud-due-cell"><small>Exams</small><strong><?= $exam ? 1 : count(exam_list($data, $school, $from, $to)) ?></strong><em><?= $exam ? $e($exam['subject']) : 'on the schedule' ?></em></span>
  <span class="aud-due-cell"><small>Duties allocated</small><strong><?= $tileCounts['duties'] ?></strong><em><?= $tileCounts['allocated'] ?> not marked<?= $tileCounts['na'] ? ', ' . $tileCounts['na'] . ' not applicable' : '' ?></em></span>
  <span class="aud-due-cell is-ontime"><small>On time</small><strong><?= $tileCounts['ontime'] ?></strong><em><?= $needed ? round(100 * $tileCounts['ontime'] / $needed) . '%' : '-' ?></em></span>
  <span class="aud-due-cell is-late"><small>Late</small><strong><?= $tileCounts['late'] ?></strong><em><?= $needed ? round(100 * $tileCounts['late'] / $needed) . '%' : '-' ?></em></span>
  <span class="aud-due-cell is-pending"><small>Absent</small><strong><?= $tileCounts['absent'] ?></strong><em><?= $needed ? round(100 * $tileCounts['absent'] / $needed) . '%' : '-' ?></em></span>
</div>

<?php
// The filter form every list view carries. $with picks the extra controls.
$filterForm = function (string $viewKey, array $with) use ($e, $school, $from, $to, $tFrom, $tTo, $alloc, $st, $when, $schoolName): void { ?>
  <form class="aud-filters exm-filters" method="get"><input type="hidden" name="view" value="<?= $e($viewKey) ?>">
    <?php if (in_array('when', $with, true)): ?>
    <label><span class="sr-only">Which exams</span><select name="when" onchange="this.form.submit()" class="exm-when<?= $when === 'past' ? ' is-past' : '' ?>">
      <option value="">Upcoming exams</option>
      <option value="past"<?= $when === 'past' ? ' selected' : '' ?>>Past exams (read only)</option>
      <option value="all"<?= $when === 'all' ? ' selected' : '' ?>>All exams</option>
    </select></label>
    <?php endif; ?>
    <label><span class="sr-only">School</span><select name="school" onchange="this.form.submit()">
      <option value="">Every school</option>
      <?php foreach (SCHOOLS as $id => $sc): ?><option value="<?= $e($id) ?>"<?= $id === $school ? ' selected' : '' ?>><?= $e($sc['name']) ?></option><?php endforeach; ?>
    </select></label>
    <label class="exm-date"><span class="sr-only">From date</span><input type="date" name="from" value="<?= $e($from) ?>" aria-label="From date" onchange="this.form.submit()"></label>
    <label class="exm-date"><span class="sr-only">To date</span><input type="date" name="to" value="<?= $e($to) ?>" aria-label="To date" onchange="this.form.submit()"></label>
    <?php if (in_array('time', $with, true)): ?>
    <label class="exm-date"><span class="sr-only">From time</span><input type="time" name="tfrom" value="<?= $e($tFrom) ?>" aria-label="From time" onchange="this.form.submit()"></label>
    <label class="exm-date"><span class="sr-only">To time</span><input type="time" name="tto" value="<?= $e($tTo) ?>" aria-label="To time" onchange="this.form.submit()"></label>
    <?php endif; ?>
    <?php if (in_array('alloc', $with, true)): ?>
    <label><span class="sr-only">Allocation</span><select name="alloc" onchange="this.form.submit()">
      <option value="">All exams</option>
      <option value="full"<?= $alloc === 'full' ? ' selected' : '' ?>>Fully allocated</option>
      <option value="short"<?= $alloc === 'short' ? ' selected' : '' ?>>Not allocated (short of invigilators)</option>
    </select></label>
    <?php endif; ?>
    <label><span class="sr-only">Status</span><select name="st" onchange="this.form.submit()" class="exm-st-pick<?= $st !== '' ? ' is-' . $e($st) : '' ?>">
      <option value="">Every status</option>
      <?php foreach (EXAM_STATUS_LABEL as $k => $l): ?><option value="<?= $k ?>"<?= $k === $st ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
    </select></label>
    <?php if (!empty($with['p'])): ?><input type="hidden" name="p" value="<?= $e($with['p']) ?>"><?php endif; ?>
    <noscript><button class="btn-quiet" type="submit">Show</button></noscript>
  </form>
<?php };
?>

<?php if ($eid !== '' && $exam === null): ?>
  <p class="evr-back no-print"><a href="exams.php"><svg aria-hidden="true"><use href="#icon-back"/></svg>All exams</a></p>
  <p class="card">That exam is not on the schedule any more.</p>

<?php elseif ($exam !== null):
  // ---------------------------------------------------------------- one exam
  $allDuties = exam_duties_of($data, $eid);
  $duties = $st === '' ? $allDuties : array_filter($allDuties, fn($d) => $d['status'] === $st);
  $need = (int) $exam['need'];
  $gap = exam_short($data, $eid);
  $cands = $canEdit ? exam_candidates($t ?: [], $faculty, $data, $exam) : [];
  // The day's other sittings, each by the paper carrying its duties (the
  // first paper when none does), so the afternoon is one tap from the morning.
  $others = [];
  foreach (exam_list($data, $exam['school'], $exam['date'], $exam['date']) as $oid => $o) {
      $k = $o['start'] . '-' . $o['end'];
      if ($k === $exam['start'] . '-' . $exam['end']) continue;
      if (!isset($others[$k]) || (!exam_duties_of($data, $others[$k]['id']) && exam_duties_of($data, $oid))) $others[$k] = $o;
  }
?>
  <p class="evr-back no-print"><a href="exams.php?<?= $e($keep()) ?>"><svg aria-hidden="true"><use href="#icon-back"/></svg>All exams</a></p>
  <section class="card aud-course">
    <div class="aud-course-head">
      <div>
        <h2><?= $e($exam['subject']) ?> <?php if (!$need && !$allDuties): ?><span class="status exm-st-allocated">No invigilators set</span><?php else: ?><span class="status <?= $gap ? 'exm-short' : 'exm-st-ontime' ?>"><?= count($allDuties) ?>/<?= $need ?> invigilators</span><?php endif; ?></h2>
        <p class="aud-meta"><?= $e($exam['class']) ?> &middot; <?= $e($schoolName($exam['school'])) ?></p>
        <p class="aud-meta"><?= $e($day($exam['date'])) ?> &middot; <?= $e($span($exam)) ?> &middot; report by <strong><?= $e(exam_clock($exam['report'])) ?></strong><?= $exam['room'] !== '' ? ' &middot; Room ' . $e($exam['room']) : '' ?></p>
        <?php if (!empty($exam['sample'])): ?><p class="aud-meta">Sample data</p><?php endif; ?>
        <?php if ($others): ?><p class="exm-sitting-jump no-print">Other sittings this day: <?php foreach ($others as $o): ?><a href="exams.php?<?= $e(http_build_query(['e' => $o['id']])) ?>"><?= $e($span($o)) ?><?= exam_duties_of($data, $o['id']) ? ' &middot; ' . count(exam_duties_of($data, $o['id'])) . ' on duty' : '' ?></a><?php endforeach; ?></p><?php endif; ?>
        <?php if ($locked): ?><p class="exm-locked"><svg aria-hidden="true"><use href="#icon-lock"/></svg>This exam is over. It is kept as it was and cannot be changed.</p><?php endif; ?>
      </div>
      <?php if ($canEdit): ?>
      <div class="exm-actions no-print">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="e" value="<?= $e($eid) ?>">
          <button class="btn-quiet" name="action" value="auto" type="submit"<?= $gap ? '' : ' disabled' ?>>Auto-fill</button></form>
        <form method="post" onsubmit="return confirm('Delete this exam and its duties?')"><?= csrf_field() ?><input type="hidden" name="e" value="<?= $e($eid) ?>">
          <button class="btn-quiet aud-remove" name="action" value="delete" type="submit">Delete exam</button></form>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($canEdit): ?>
    <details class="exm-edit no-print">
      <summary>Edit exam details</summary>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="e" value="<?= $e($eid) ?>"><input type="hidden" name="action" value="update">
        <div class="exm-grid">
          <label>Date<input type="date" name="date" value="<?= $e($exam['date']) ?>" required></label>
          <label>Start<input type="time" name="start" value="<?= $e($exam['start']) ?>" required></label>
          <label>End<input type="time" name="end" value="<?= $e($exam['end']) ?>" required></label>
          <label>Reporting<input type="time" name="report" value="<?= $e($exam['report']) ?>"></label>
          <label>School<select name="school" required><?php foreach (SCHOOLS as $id => $sc): ?><option value="<?= $e($id) ?>"<?= $id === $exam['school'] ? ' selected' : '' ?>><?= $e($sc['name']) ?></option><?php endforeach; ?></select></label>
          <label>Class<input type="text" name="class" value="<?= $e($exam['class']) ?>" maxlength="80" required></label>
          <label>Subject<input type="text" name="subject" value="<?= $e($exam['subject']) ?>" maxlength="120" required></label>
          <label>Room<input type="text" name="room" value="<?= $e($exam['room']) ?>" maxlength="40"></label>
          <label>Invigilators needed<input type="number" name="need" min="0" max="40" value="<?= (int) $exam['need'] ?>"></label>
        </div>
        <button class="btn-quiet" type="submit">Save details</button>
      </form>
    </details>
    <?php endif; ?>
  </section>

  <div class="aud-tools no-print">
    <form class="aud-filters" method="get"><input type="hidden" name="e" value="<?= $e($eid) ?>">
      <label><span class="sr-only">Status</span><select name="st" onchange="this.form.submit()">
        <option value="">Every status</option>
        <?php foreach (EXAM_STATUS_LABEL as $k => $l): ?><option value="<?= $k ?>"<?= $k === $st ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
      </select></label>
    </form>
  </div>

  <?php if ($canMark && $duties): ?><form method="post" class="exm-mark" id="exm-mark"><?= csrf_field() ?><input type="hidden" name="e" value="<?= $e($eid) ?>"><input type="hidden" name="st" value="<?= $e($st) ?>"><input type="hidden" name="action" value="mark"><button class="sr-only" type="submit" tabindex="-1" aria-hidden="true">Save attendance</button><?php endif; ?>
  <section class="card">
    <h2>Invigilators <span class="count-pill"><?= count($duties) ?><?= $st !== '' ? ' ' . $e(strtolower(EXAM_STATUS_LABEL[$st])) : '' ?></span></h2>
    <?php if (!$duties): ?><p class="field-help"><?= $allDuties ? 'Nobody here has this status.' : 'Nobody is allocated yet.' . ($canEdit ? ' Add someone below or use Auto-fill.' : '') ?></p><?php else: ?>
    <div class="stat-table-wrap"><table class="stat-table aud-table exm-table">
      <thead><tr><th>Name</th><?php if ($canMark): ?><th class="aud-left no-print">Update</th><?php endif; ?><th class="aud-left">Role</th><th class="aud-left">Status</th><th class="aud-left">Present at</th><th class="aud-left">Remark</th><th class="aud-left">Email</th><?php if ($canMark): ?><th class="no-print"></th><?php endif; ?></tr></thead>
      <tbody>
        <?php foreach ($duties as $did => $d):
          $mail = $data['mail'][$did] ?? null;
          $addr = $d['email'] !== '' ? $d['email'] : (string) ($emails[$d['person']] ?? ''); ?>
        <tr class="exm-row-<?= $e($d['status']) ?>">
          <th><?= $e($d['name']) ?></th>
          <?php if ($canMark): ?>
          <td class="aud-left no-print"><span class="exm-quick">
            <?php foreach (EXAM_MARKS as $k => $l): $on = $k === 'present' ? in_array($d['status'], ['ontime', 'late'], true) : $d['status'] === $k; ?>
            <button class="exm-q exm-q-<?= $k ?><?= $k === 'present' && $d['status'] === 'late' ? ' is-late' : '' ?>" name="quick" value="<?= $e("$did:$k") ?>" type="submit" formnovalidate<?= $on ? ' aria-pressed="true"' : '' ?><?= $k === 'present' && $on ? ' disabled' : '' ?>><?= $l ?></button>
            <?php endforeach; ?>
          </span></td>
          <?php endif; ?>
          <td class="aud-left"><?= $e($d['role']) ?></td>
          <td class="aud-left"><?= $pill($d['status']) ?></td>
          <td class="aud-left"><?= $e(exam_arrived($d, $exam) ?: '-') ?></td>
          <?php if ($canMark): ?>
          <td class="aud-left"><input type="text" name="remark[<?= $e($did) ?>]" value="<?= $e($d['remark']) ?>" maxlength="500" placeholder="Remark" aria-label="Remark for <?= $e($d['name']) ?>"></td>
          <?php else: ?>
          <td class="aud-left"><?= $d['remark'] !== '' ? $e($d['remark']) : '-' ?></td>
          <?php endif; ?>
          <td class="aud-left exm-mail">
            <?php if ($mail): ?><?= $mail['sent'] !== '' ? 'Late email sent ' . $e($mail['sent']) : 'Late email queued' ?>
            <?php elseif ($addr !== ''): ?><?= $canEdit ? $e($addr) : 'Email on file' ?>
            <?php else: ?>No email on file<?php endif; ?>
          </td>
          <?php if ($canMark): ?><td class="no-print"><button class="btn-quiet aud-remove" name="remove" value="<?= $e($did) ?>" type="submit" formnovalidate onclick="return confirm('Remove <?= $e(addslashes($d['name'])) ?> from this exam?')">Remove</button></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <?php if ($canMark && $duties): ?>
    <p class="field-help no-print">Reporting time is <?= $e(exam_clock($exam['report'])) ?>. Present records the time it is clicked: after the reporting time it counts as late, and a late duty with an email on file is sent a notice. The time cannot be typed or changed. Not applicable is for a reserve invigilator who was not called on.</p>
    <button class="btn-quiet no-print exm-save" type="submit">Save remarks</button>
    <?php endif; ?>
  </section>
  <?php if ($canMark && $duties): ?></form><?php endif; ?>

  <?php if ($canEdit): ?>
  <form class="card exm-add no-print" method="post"><?= csrf_field() ?><input type="hidden" name="e" value="<?= $e($eid) ?>"><input type="hidden" name="action" value="assign">
    <h2>Add an invigilator</h2>
    <div class="exm-grid">
      <label>Faculty<select name="person" required>
        <option value="">Pick someone</option>
        <?php foreach ($cands as $pid => $c): ?><option value="<?= $e($pid) ?>"><?= $e($c['name'] . (!$c['own'] ? ' (other school)' : '') . ($c['busy'] !== '' ? ' - busy: ' . $c['busy'] : '') . ($c['load'] ? ' - ' . $c['load'] . ' duties' : '')) ?></option><?php endforeach; ?>
      </select></label>
      <label>Role<select name="role"><?php foreach (EXAM_ROLES as $r): ?><option><?= $e($r) ?></option><?php endforeach; ?></select></label>
      <label>Email <span class="label-hint">(optional)</span><input type="email" name="email" placeholder="name@adypu.edu.in"></label>
    </div>
    <button class="btn-quiet" type="submit">Add invigilator</button>
  </form>
  <?php endif; ?>

<?php elseif ($view === 'faculty'):
  // ---------------------------------------------------------------- faculty duties
  // Only people who actually hold a duty in this window: the school filter is
  // the exam's school, and a status shows those with at least one such duty.
  $people = $facPeople;
?>
  <div class="aud-tools no-print"><?php $filterForm('faculty', []); ?></div>
  <section class="card">
    <h2>Faculty on duty <span class="count-pill"><?= count($people) ?></span></h2>
    <?php if (!$people): ?><p class="field-help">Nobody on duty matches.</p><?php else: ?>
    <div class="stat-table-wrap"><table class="stat-table aud-table exm-table">
      <thead><tr><th>Faculty</th><th class="aud-left">School</th><th>Duties</th><th>On time</th><th>Late</th><th>Absent</th><th class="aud-left">Exams</th><th class="no-print"></th></tr></thead>
      <tbody>
        <?php foreach ($people as $k => $p): $c = exam_counts($p['rows']); ?>
        <tr class="<?= $c['absent'] ? 'exm-row-absent' : ($c['late'] ? 'exm-row-late' : ($c['ontime'] === $c['duties'] ? 'exm-row-ontime' : '')) ?>"><th><?= $e($p['name']) ?></th>
          <td class="aud-left"><?= $e(implode(', ', array_map($short, array_values(array_unique($p['schools']))))) ?></td>
          <td><?= $c['duties'] ?></td><td><?= $c['ontime'] ?></td><td class="<?= $c['late'] ? 'exm-n-late' : '' ?>"><?= $c['late'] ?></td><td class="<?= $c['absent'] ? 'exm-n-absent' : '' ?>"><?= $c['absent'] ?></td>
          <td class="aud-left exm-exams"><?php foreach ($p['rows'] as $r): ?><a class="exm-chip exm-st-<?= $e($r['duty']['status']) ?>" href="exams.php?e=<?= $e($r['exam']['id']) ?>" title="<?= $e(EXAM_STATUS_LABEL[$r['duty']['status']]) ?>"><?= $e($r['exam']['subject']) ?> <small><?= $e(date('j M', strtotime($r['exam']['date']))) ?></small></a><?php endforeach; ?></td>
          <td class="no-print"><a class="btn-quiet exm-letter-link" href="exams.php?<?= $e($keep(['view' => 'letter', 'p' => $k, 'st' => ''])) ?>">Duty letter</a></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>

<?php elseif ($view === 'report'):
  // ---------------------------------------------------------------- report
  $rows = $repRows;
  $rc = exam_counts($rows);
  $people = exam_report_people($rows);
  $by = fn(string $s): array => array_filter($rows, fn($r) => $r['duty']['status'] === $s);
  $when = fn(array $r): string => $day($r['exam']['date']) . ', ' . exam_clock($r['exam']['start']);
?>
  <div class="aud-tools no-print">
    <?php $filterForm('report', ['time']); ?>
  </div>
  <p class="aud-sub aud-who exm-scope"><?= $school !== '' ? $e($schoolName($school)) : 'Every school' ?><?= $rangeLabel !== '' ? ' &middot; ' . $e($rangeLabel) : '' ?><?= $tFrom !== '' || $tTo !== '' ? ' &middot; starting ' . $e($tFrom ?: '00:00') . ' to ' . $e($tTo ?: '23:59') : '' ?></p>
  <?php if (!$rows): ?><p class="card">No duties match this report.</p><?php else: ?>
  <section class="card">
    <h2>By faculty <span class="count-pill"><?= count($people) ?></span></h2>
    <div class="stat-table-wrap"><table class="stat-table aud-table exm-table">
      <thead><tr><th>Faculty</th><th>Duties</th><th>Attended</th><th>Late</th><th>Missed</th><th>Not marked</th></tr></thead>
      <tbody>
        <?php foreach ($people as $p): ?>
        <tr class="<?= $p['absent'] ? 'exm-row-absent' : ($p['late'] ? 'exm-row-late' : ($p['ontime'] === $p['duties'] ? 'exm-row-ontime' : '')) ?>"><th><?= $e($p['name']) ?></th><td><?= $p['duties'] ?></td><td><?= $p['ontime'] + $p['late'] ?></td><td class="<?= $p['late'] ? 'exm-n-late' : '' ?>"><?= $p['late'] ?></td><td class="<?= $p['absent'] ? 'exm-n-absent' : '' ?>"><?= $p['absent'] ?></td><td><?= $p['allocated'] ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>

  <?php foreach ([['absent', 'Missed'], ['late', 'Late'], ['ontime', 'Attended on time'], ['na', 'Not applicable (reserve)'], ['allocated', 'Not marked yet']] as [$k, $label]): $set = $by($k);
    if (($st !== '' && $st !== $k) || (in_array($k, ['allocated', 'na'], true) && !$set)) continue; ?>
  <section class="card exm-sec-<?= $k ?>">
    <h2><?= $e($label) ?> <span class="count-pill"><?= count($set) ?></span></h2>
    <?php if (!$set): ?><p class="field-help">None.</p><?php else: ?>
    <div class="stat-table-wrap"><table class="stat-table aud-table exm-table">
      <thead><tr><th>Date and time</th><th class="aud-left">Exam</th><th class="aud-left">Faculty</th><?php if ($k === 'late' || $k === 'ontime'): ?><th class="aud-left">Reporting</th><th class="aud-left">Present at</th><?php endif; ?><th class="aud-left">Remark</th></tr></thead>
      <tbody>
        <?php foreach ($set as $r): ?>
        <tr class="exm-row-<?= $e($k) ?>"><td class="aud-left"><?= $e($when($r)) ?></td>
          <td class="aud-left"><a href="exams.php?e=<?= $e($r['exam']['id']) ?>"><?= $e(exam_label($r['exam'])) ?></a></td>
          <td class="aud-left"><?= $e($r['duty']['name']) ?></td>
          <?php if ($k === 'late' || $k === 'ontime'): ?><td class="aud-left"><?= $e(exam_clock($r['exam']['report'])) ?></td><td class="aud-left"><?= $e(exam_arrived($r['duty'], $r['exam']) ?: '-') ?></td><?php endif; ?>
          <td class="aud-left"><?= $r['duty']['remark'] !== '' ? $e($r['duty']['remark']) : '-' ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>
  <?php endif; ?>

<?php elseif ($view === 'chart' || $view === 'letter'):
  // ---------------------------------------------------------------- the documents
  // The duty chart (the exam cell's own layout) and one person's duty letter,
  // drawn as they print. Export in the header sends them on.
  $signFor = $school;
  $signers = exam_signatories($data, $signFor);
?>
  <?php if ($view === 'letter'): ?><p class="evr-back no-print"><a href="exams.php?<?= $e($keep(['view' => 'faculty'])) ?>"><svg aria-hidden="true"><use href="#icon-back"/></svg>Faculty duties</a></p><?php endif; ?>
  <div class="aud-tools no-print">
    <?php $filterForm($view, $view === 'letter' ? ['p' => $letterKey] : ['when', 'alloc']); ?>
  </div>
  <?= exam_doc_html($doc) ?>
  <?php if ($view === 'chart' && $canEdit): ?>
  <details class="card exm-admin no-print">
    <summary><strong>Signatures on printed documents</strong> <span class="field-help">for <?= $e($signFor !== '' ? $schoolName($signFor) : 'every school') ?></span></summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="sign"><input type="hidden" name="sign_school" value="<?= $e($signFor) ?>">
      <p class="field-help">Each one gets a line to sign at the foot of the chart, roster, report and duty sheet. <?= $signFor !== '' ? 'Leave every box empty to use the list for every school.' : 'Pick a school above to give it its own list.' ?></p>
      <div class="exm-sign-grid">
        <?php for ($i = 0; $i < 4; $i++): ?>
        <label>Role<input type="text" name="sign_role[]" maxlength="60" value="<?= $e($signers[$i][0] ?? '') ?>" placeholder="<?= $i === 0 ? 'ECR In-charge' : '' ?>"></label>
        <label>Name <span class="label-hint">(optional)</span><input type="text" name="sign_name[]" maxlength="60" value="<?= $e($signers[$i][1] ?? '') ?>"></label>
        <?php endfor; ?>
      </div>
      <button class="btn-quiet" type="submit">Save signatures</button>
    </form>
  </details>
  <?php endif; ?>

<?php else:
  // ---------------------------------------------------------------- by exam
  $byDate = [];
  foreach ($list as $id => $x) $byDate[$x['date']][$id] = $x;
?>
  <div class="aud-tools no-print">
    <?php $filterForm('exams', ['when', 'alloc']); ?>
  </div>

  <?php if ($canEdit): ?>
  <details class="card exm-admin no-print">
    <summary><strong>Add an exam</strong></summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add">
      <div class="exm-grid">
        <label>Date<input type="date" name="date" required></label>
        <label>Start<input type="time" name="start" required></label>
        <label>End<input type="time" name="end" required></label>
        <label>Reporting <span class="label-hint">(optional, 30 min before)</span><input type="time" name="report"></label>
        <label>School<select name="school" required><option value="">Pick a school</option>
          <?php foreach (SCHOOLS as $id => $sc): ?><option value="<?= $e($id) ?>"<?= $id === $school ? ' selected' : '' ?>><?= $e($sc['name']) ?></option><?php endforeach; ?></select></label>
        <label>Class<input type="text" name="class" maxlength="80" required placeholder="B.Tech CSE Sem III"></label>
        <label>Subject<input type="text" name="subject" maxlength="120" required></label>
        <label>Room<input type="text" name="room" maxlength="40"></label>
        <label>Invigilators needed<input type="number" name="need" min="1" max="40" value="<?= EXAM_DEFAULT_NEED ?>"></label>
      </div>
      <button class="btn-quiet" type="submit">Add exam</button>
    </form>
  </details>
  <details class="card exm-admin no-print">
    <summary><strong>Upload schedule</strong></summary>
    <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="import">
      <p class="field-help">Two layouts are read. <strong>A schedule</strong>: a .csv or .xlsx with a header row of <?= $e(implode(', ', EXAM_COLUMNS)) ?> (only Date and Subject are needed, the rest are read by name, in any order). <strong>A duty chart</strong>, as the exam cell sends it: S. No, Name of Faculty, a date over each session and its time under it, and a tick for each duty; the subject and class come from its title. A PDF cannot be read reliably, so save the chart as .xlsx or .csv first. Anything already on the schedule is updated and keeps its duties; past exams are left as they were.</p>
      <p class="field-help"><a href="exams.php?<?= $e($keep(['export' => 'template'])) ?>">Download template</a>: the schedule below in this format, to fill in or edit and upload again.</p>
      <div class="exm-upload-row">
        <input type="file" name="file" accept=".csv,.xlsx" required>
        <label>School <span class="label-hint">(for a duty chart)</span><select name="school">
          <option value="">From the file</option>
          <?php foreach (SCHOOLS as $id => $sc): ?><option value="<?= $e($id) ?>"<?= $id === $school ? ' selected' : '' ?>><?= $e($sc['name']) ?></option><?php endforeach; ?></select></label>
      </div>
      <label class="aud-tick exm-sample-tick"><input type="checkbox" name="sample" value="1"> Test data: never sends a late email, and Remove sample data clears it</label>
      <button class="btn-quiet" type="submit">Upload</button>
    </form>
  </details>
  <?php if ($isAdmin): $staff = exam_staff(); ?>
  <details class="card exm-admin no-print">
    <summary><strong>Exam cell access</strong> <span class="field-help"><?= count($staff) ?> account<?= count($staff) === 1 ? '' : 's' ?></span></summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="staff">
      <p class="field-help">These people can do everything on the Exams tab (upload, allocate, mark attendance) and nothing else an admin can. One email per line. They sign in with their own account; an email with no account yet works as soon as they make one.</p>
      <textarea name="staff" rows="4" class="exm-staff" placeholder="name@adypu.edu.in"><?= $e(implode("\n", $staff)) ?></textarea>
      <button class="btn-quiet" type="submit">Save access</button>
    </form>
  </details>
  <?php endif; ?>
  <div class="exm-bar no-print">
    <form method="post"><?= csrf_field() ?><button class="btn-quiet" name="action" value="auto" type="submit" title="Fill every short exam in the list below from free faculty">Auto-allocate all short exams</button></form>
    <?php if (!$data['exams']): ?><form method="post"><?= csrf_field() ?><button class="btn-quiet" name="action" value="sample" type="submit">Load sample week</button></form><?php endif; ?>
    <?php if ($hasSample): ?><form method="post" onsubmit="return confirm('Remove every sample exam and its duties?')"><?= csrf_field() ?><button class="btn-quiet aud-remove" name="action" value="clear_sample" type="submit">Remove sample data</button></form><?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if (!$list): ?>
    <p class="card"><?= $data['exams'] ? ($when === '' ? 'No upcoming exams match these filters. Pick Past exams to see the ones already held.' : 'No exams match these filters.') : 'No exams are on the schedule yet.' . ($canEdit ? ' Add one, upload a schedule, or load the sample week.' : '') ?></p>
  <?php endif; ?>
  <?php
  // One exam row of the list. $mark labels the paper attendance is marked on.
  $row = function (string $id, array $x, bool $mark) use ($e, $data, $st, $span, $short, $canMark): void {
      $c = exam_counts(array_map(fn($did) => ['duty' => $data['duties'][$did], 'exam' => $x], array_keys(exam_duties_of($data, $id))));
      $gap = exam_short($data, $id); $have = $c['duties']; ?>
      <li class="<?= $c['absent'] ? 'exm-row-absent' : ($c['late'] ? 'exm-row-late' : '') ?><?= $mark ? ' exm-row-duty' : '' ?>"><a href="exams.php?<?= $e(http_build_query(array_filter(['e' => $id, 'st' => $st]))) ?>">
        <span><strong><?= $e($x['subject']) ?></strong><small><?= $e($span($x)) ?> (report <?= $e(exam_clock($x['report'])) ?>) &middot; <?= $e($x['class']) ?> &middot; <?= $e($short($x['school'])) ?><?= $x['room'] !== '' ? ' &middot; Room ' . $e($x['room']) : '' ?></small></span>
        <span class="aud-list-end">
          <?php foreach (['ontime' => 'on time', 'late' => 'late', 'absent' => 'absent'] as $k => $l) if ($c[$k]): ?><span class="status exm-st-<?= $k ?>"><?= $c[$k] ?> <?= $l ?></span><?php endif; ?>
          <?php if (!(int) $x['need'] && !$have): ?><span class="status exm-st-allocated">No invigilators set</span><?php else: ?><span class="status <?= $gap ? 'exm-short' : 'exm-st-ontime' ?>"><?= $have ?>/<?= (int) $x['need'] ?> invigilators</span><?php endif; ?>
          <?php if ($mark && $have): ?><span class="exm-mark-go"><?= $canMark ? 'Mark attendance' : 'Attendance' ?></span><?php endif; ?>
        </span>
      </a></li>
  <?php };
  foreach ($byDate as $date => $items):
    // A day in sittings (same start and end), so an afternoon is never buried
    // under the morning's papers. Within one, the papers carrying duties come
    // first, and the rest fold away once a sitting holds many.
    $sittings = [];
    foreach ($items as $id => $x) $sittings[$x['start'] . '-' . $x['end']][$id] = $x;
  ?>
  <section class="card exm-day">
    <h2 class="exm-date-head"><?= $e($day($date)) ?> <span class="count-pill"><?= count($items) ?></span></h2>
    <?php if (count($sittings) > 1): ?><p class="exm-sitting-jump no-print"><?php foreach ($sittings as $k => $xs): $x0 = reset($xs); ?><a href="#sit-<?= $e($date . '-' . str_replace(':', '', $k)) ?>"><?= $e($span($x0)) ?></a><?php endforeach; ?></p><?php endif; ?>
    <?php foreach ($sittings as $k => $xs):
      $x0 = reset($xs);
      $with = array_filter($xs, fn($x) => exam_duties_of($data, $x['id']) || (int) $x['need']);
      $without = array_diff_key($xs, $with);
      $fold = count($sittings) > 1 || count($xs) > 6; ?>
    <?php if (count($sittings) > 1): ?><h3 class="exm-sitting-head" id="sit-<?= $e($date . '-' . str_replace(':', '', $k)) ?>"><?= $e($span($x0)) ?> <span class="count-pill"><?= count($xs) ?> paper<?= count($xs) === 1 ? '' : 's' ?></span></h3><?php endif; ?>
    <ul class="aud-list">
      <?php foreach ($with as $id => $x) $row($id, $x, true); ?>
      <?php if (!$fold || !$with) foreach ($without as $id => $x) $row($id, $x, false); ?>
    </ul>
    <?php if ($fold && $with && $without): ?>
    <details class="exm-papers"><summary><?= count($without) ?> more paper<?= count($without) === 1 ? '' : 's' ?> in this sitting with no invigilators of their own</summary>
      <ul class="aud-list"><?php foreach ($without as $id => $x) $row($id, $x, false); ?></ul>
    </details>
    <?php endif; ?>
    <?php endforeach; ?>
  </section>
  <?php endforeach; ?>
<?php endif; ?>

<script src="js/exams.js?v=<?= filemtime(__DIR__ . '/js/exams.js') ?>"></script>
<?php page_foot(); ?>
