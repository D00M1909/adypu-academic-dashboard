<?php
// Run: php -d zend.assertions=1 -d assert.exception=1 tests/test_semester.php
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/../includes/semester.php';

// --- Which semester a date is in --------------------------------------------
assert(semester_of('2026-12-15')['id'] === '2026-27-odd', 'December is the odd semester');
assert(semester_of('2026-07-01')['id'] === '2026-27-odd', '1 July starts the odd semester');
assert(semester_of('2026-06-30')['id'] === '2025-26-even', '30 June ends the even semester');
assert(semester_of('2027-01-04')['id'] === '2026-27-even', 'January is the same year\'s even semester');
assert(semester_of('2026-12-15')['label'] === 'Odd Sem 2026-27', 'label wrong');
assert(semester_of('2099-03-01')['id'] === '2098-99-even', 'two-digit end year wrong');

assert(semester_by_id('2026-27-even')['from'] === '2027-01-01', 'even semester start wrong');
assert(semester_by_id('2026-27-even')['to'] === '2027-06-30', 'even semester end wrong');
assert(semester_by_id('2026-28-odd') === null, 'a year that does not follow must be refused');
assert(semester_by_id('junk') === null, 'junk must be refused');

// --- The picker: oldest data to now, newest first ----------------------------
$days = ['2026-03-10' => ['x' => ['09:00' => 1]], '2026-08-03' => ['x' => ['09:00' => 1]],
         '2026-12-10' => ['x' => ['09:00' => 1]]];
assert(array_column(semester_list($days, '2026-12-15'), 'id') === ['2026-27-odd', '2025-26-even'], 'list wrong');
assert(array_column(semester_list($days, '2027-01-02'), 'id') === ['2026-27-even', '2026-27-odd', '2025-26-even'],
    'the current semester is listed before anything is filed in it');
assert(array_column(semester_list([], '2026-12-15'), 'id') === ['2026-27-odd'], 'no data: only the current one');
// A mistyped year (1926 is in the real cache) lists nothing at all.
$typo = $days + ['1926-10-22' => ['x' => ['09:00' => 1]]];
assert(array_column(semester_list($typo, '2026-12-15'), 'id') === ['2026-27-odd', '2025-26-even'],
    'a typo\'d year must not reach the picker');

// --- What a request shows ----------------------------------------------------
// Nothing asked: the semester of the newest data, whole.
[$sem, $from, $to] = resolve_semester_range($days, null, null, null, '2026-12-15');
assert($sem['id'] === '2026-27-odd' && [$from, $to] === ['2026-08-03', '2026-12-10'], 'default view wrong');
// Between terms, the one just finished rather than an empty page.
[$sem] = resolve_semester_range($days, null, null, null, '2027-01-02');
assert($sem['id'] === '2026-27-odd', 'a new semester with no data must not take over the landing view');
// Last semester picked.
[$sem, $from, $to, $span] = resolve_semester_range($days, '2025-26-even', null, null, '2026-12-15');
assert([$from, $to] === ['2026-03-10', '2026-03-10'] && $span === ['2026-03-10', '2026-03-10'], 'picked semester wrong');
// A semester with no data reads as its own dates, not someone else's.
[$sem, $from, $to] = resolve_semester_range($days, '2026-27-even', null, null, '2027-01-05');
assert([$from, $to] === ['2027-01-01', '2027-01-05'], 'empty semester range wrong');
// A real range wins, and the semester follows its last day.
[$sem, $from, $to, $span] = resolve_semester_range($days, '2025-26-even', '2026-12-01', '2026-12-10', '2026-12-15');
assert($sem['id'] === '2026-27-odd' && [$from, $to] === ['2026-12-01', '2026-12-10'], 'explicit range lost');
assert($span === ['2026-08-03', '2026-12-10'], 'span is the semester\'s data, not the range');
// A bad id falls back to the default.
[$sem] = resolve_semester_range($days, 'nonsense', null, null, '2026-12-15');
assert($sem['id'] === '2026-27-odd', 'a bad id should fall back');

// --- The header switcher's entries ------------------------------------------
$menu = semester_menu($days, semester_list($days, '2026-12-15'), '2026-12-15');
assert($menu[0]['span'] === 'Jul to Dec 2026' && $menu[0]['days'] === 2 && $menu[0]['current'], 'current entry wrong');
assert($menu[1]['span'] === 'Jan to Jun 2026' && $menu[1]['days'] === 1 && !$menu[1]['current'], 'past entry wrong');

echo "OK\n";
