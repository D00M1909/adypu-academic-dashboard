<?php
// Semesters, worked out from the date alone. The academic year runs July to
// June: the odd semester is 1 Jul to 31 Dec, the even one 1 Jan to 30 Jun, and
// both belong to the year that started in July ("2026-27"). The dates are the
// whole half-year rather than the teaching weeks, because a day nobody filed
// simply has no data and costs nothing, while a term that starts a week early
// one year must never fall outside its own semester.
//
// An id is "2026-27-odd" / "2026-27-even": it reads, and it goes in
// the URL as ?sem=.

function semester_of(string $date): array {
    $y = (int) substr($date, 0, 4);
    $m = (int) substr($date, 5, 2);
    $odd = $m >= 7;
    $start = $odd ? $y : $y - 1;
    return semester_make($start, $odd);
}

function semester_make(int $startYear, bool $odd): array {
    $year = $startYear . '-' . substr((string) ($startYear + 1), -2);
    return [
        'id' => $year . '-' . ($odd ? 'odd' : 'even'),
        'label' => ($odd ? 'Odd' : 'Even') . ' Sem ' . $year,
        'year' => $year,
        'from' => $odd ? "$startYear-07-01" : ($startYear + 1) . '-01-01',
        'to' => $odd ? "$startYear-12-31" : ($startYear + 1) . '-06-30',
    ];
}

function semester_by_id(string $id): ?array {
    if (!preg_match('/^(\d{4})-(\d{2})-(odd|even)$/', $id, $m)) return null;
    $sem = semester_make((int) $m[1], $m[3] === 'odd');
    return $sem['id'] === $id ? $sem : null;
}

// Every semester that has data, plus the current one, newest first, for the
// picker. Only those with data, not every one in between, and nothing over
// five years old: a Form date typed as 1926 is in the cache, and would
// otherwise list a semester nobody taught. The current one is listed even
// before anything is filed in it, so it can be picked on its first morning.
function semester_list(array $days, ?string $today = null): array {
    $today ??= date('Y-m-d');
    $floor = ((int) substr($today, 0, 4) - 5) . substr($today, 4);
    $list = [semester_of($today)];
    foreach (array_keys($days) as $d) if ($d >= $floor) $list[] = semester_of($d);
    $list = array_values(array_column($list, null, 'id'));
    usort($list, fn($a, $b) => strcmp($b['from'], $a['from']));
    return $list;
}

// The days of a semester that have data: [first, last], or null when it has
// none. Picking a semester shows exactly this span, so the label names real
// days rather than 1 Jul, months before the first lecture.
function semester_data_span(array $days, array $sem): ?array {
    $in = array_filter(array_keys($days), fn($d) => $d >= $sem['from'] && $d <= $sem['to']);
    return $in ? [min($in), max($in)] : null;
}

// Which semester and range a dashboard request shows.
//
// - from/to given (a preset chip or the date inputs): that range, inside the
//   semester its last day falls in.
// - only ?sem=: that whole semester, first to last day with data.
// - nothing: the semester of the newest day with data, whole. That is the
//   current semester as soon as anything is filed in it, and the gap between
//   two terms keeps showing the one just finished rather than an empty page.
//
// Returns [semester, from, to, [first, last] days with data in it].
function resolve_semester_range(array $days, ?string $semId, ?string $from, ?string $to, ?string $today = null): array {
    $today ??= date('Y-m-d');
    if ($from || $to) {
        [$from, $to] = resolve_range($days, $from, $to);
        $sem = semester_of($to);
    } else {
        $sem = ($semId ? semester_by_id($semId) : null)
            ?? semester_of($days ? max(array_keys($days)) : $today);
    }
    $span = semester_data_span($days, $sem)
        ?? [$sem['from'], min($sem['to'], max($sem['from'], $today))];
    if (!$from) [$from, $to] = $span;
    return [$sem, $from, $to, $span];
}

// The switcher's entries: each semester with its months ("Jul to Dec 2026"),
// how many days have data, and whether it is the one running today.
function semester_menu(array $days, array $list, ?string $today = null): array {
    $now = semester_of($today ?? date('Y-m-d'))['id'];
    $out = [];
    foreach ($list as $s) {
        $n = count(array_filter(array_keys($days), fn($d) => $d >= $s['from'] && $d <= $s['to']));
        $odd = substr($s['id'], -3) === 'odd';
        $out[] = $s + [
            'days' => $n,
            'current' => $s['id'] === $now,
            'span' => ($odd ? 'Jul to Dec ' : 'Jan to Jun ') . substr($s['to'], 0, 4),
        ];
    }
    return $out;
}

// --- The semester the whole site is on ----------------------------------------
// One choice for every tab: ?sem= picks it and a cookie carries it to the next
// page. A browser-session cookie, not a lasting one: someone who looked at last
// semester once must not find every tab still on it next week. With no choice,
// each page shows the current semester (index.php and report.php fall back to
// the semester with the newest attendance, see resolve_semester_range()).
const SEMESTER_COOKIE = 'adypu_sem';

function semester_chosen(): ?array {
    static $chosen = false;
    if ($chosen !== false) return $chosen;
    $id = $_GET['sem'] ?? null;
    if (is_string($id) && ($sem = semester_by_id($id))) {
        if (!headers_sent()) setcookie(SEMESTER_COOKIE, $id, ['path' => '/', 'samesite' => 'Lax']);
        $_COOKIE[SEMESTER_COOKIE] = $id;
        return $chosen = $sem;
    }
    $id = $_COOKIE[SEMESTER_COOKIE] ?? null;
    return $chosen = is_string($id) ? semester_by_id($id) : null;
}

// The semester this page is showing, for the header to name. A page that
// works it out itself (the dashboard) says so by passing it in first.
function semester_shown(?array $set = null): array {
    static $shown = null;
    if ($set !== null) $shown = $set;
    return $shown ?? semester_chosen() ?? semester_of(date('Y-m-d'));
}

function semester_is_current(array $sem, ?string $today = null): bool {
    return $sem['id'] === semester_of($today ?? date('Y-m-d'))['id'];
}

function semester_next(array $sem): array {
    return semester_of(date('Y-m-d', strtotime($sem['to'] . ' +1 day')));
}

// The banner a page built from this term's timetable shows when another
// semester is picked: the page has nothing for it, and must not pass off the
// current term's data as that semester's.
function semester_term_only_note(string $what): string {
    $shown = semester_shown();
    $now = semester_of(date('Y-m-d'));
    if ($shown['id'] === $now['id']) return '';
    return '<p class="cal-strip sem-note"><svg aria-hidden="true"><use href="#icon-term"/></svg>'
         . '<strong>' . htmlspecialchars($what) . ' is for ' . htmlspecialchars($now['label']) . '</strong>'
         . '<small>Nothing is stored for ' . htmlspecialchars($shown['label']) . ', so this is the current term.</small></p>';
}
