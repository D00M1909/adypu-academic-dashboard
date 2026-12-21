# ADYPU Academic Dashboard — Project Spec

How the project works as built. First written 26 Aug 2026 as a plan; rewritten
23 Oct 2026 to match what ships. Read this first.

---

## 1. What this is

Daily attendance, room timetables and teaching workload for Ajeenkya D Y Patil
University, live at <https://adypu-daybook.fast-page.org/>.

It is a separate project from `adypuacademicreport` (the monthly chairman's
report site). The two share branding and should feel like one product, but they
are separate repos with separate data.

## 2. Pages

| Page | Who | What |
|---|---|---|
| `index.php` | everyone | Attendance dashboard. `?view=partners` is the Knowledge Partner tab |
| `report.php` | everyone | Attendance report: schools and years ticked, filled / not filled, year by year, filled first, timetable faculty beside each class not filled; who filed, ranked by lectures; insights; Export PDF |
| `rooms.php` | everyone | Room timetable: Rooms, Free slots, All rooms, Overlapping slots, Dean and Faculty workload |
| `events.php` | everyone, admin edits | Holidays and events as a month, by school and year (`data/calendar.php`). A holiday reads Holiday, not Not filled, in the report; an event is a note on a normal day. `?view=report` counts holidays, days off and events in any dates for the schools, years and types ticked, and prints as a PDF |
| `audit.php` | everyone (changes signed in) | Academic audit: each faculty member's course file per subject (from the timetable), the 17 items of the Course File Index to upload and submit once; program leads approve and remark, everyone else reads; one deadline; opens on the summary table, insights below it, CSV export and a printable report |
| `audit-file.php` | everyone | One uploaded audit file |
| `exams.php` | everyone (changes admin only) | Exam duties: the exam schedule by date, invigilators allocated per exam, attendance against the reporting time, faculty duty counts, a duty chart, a printable report and exports; see section 8b |
| `login.php` | faculty | Sign in, sign up with a school join code |
| `mark.php` | faculty | Mark attendance from a phone: tick absentees, or type a count |
| `account.php` | faculty | Name and password |
| `admin.php` | admin | Faculty accounts, the signup queue, join codes, temporary passwords |
| `stats.php` | admin | Usage: visitors, page views, pushes received, classes reported |
| `activity.php` | admin | Per-account log, a leaderboard of who files, the accounts list |
| `source.php` | local only | A timetable cell in its source document (off on the live site) |

Header: Attendance, Timetable and Events, Audit and Exams tabs, Mark attendance (signed in), a theme
switch, the account menu. No emoji anywhere: icons are the inline SVG sprite.

## 3. Brand

| Token | Value |
|---|---|
| Primary red | `#C21B27` |
| Secondary red | `#99151F` |
| Tint / active background | `#fef2f2` |
| Total-row background / text | `#fde3e6` / `#7a1017` |
| Fonts | IBM Plex Sans (text), IBM Plex Mono (numbers), Playfair Display (titles) |

Light and dark themes; the choice is remembered. Tab bars are grey pills with
red text on the selected tab. Every page fits a phone; wide grids scroll
inside themselves.

## 4. Schools and partners

Nine schools, ids shared with the sibling project:
`eng` `mgmt` `law` `design` `science` `arch` `hosp` `lib` `film`.

**Knowledge partners are their own tree** (partner → year → program →
division), ids `kp-<name>`. They never count toward a school tile, the
university percentage or the classes-reported pill, and show only on the
Partners tab with their own totals.

## 5. Data model

**`includes/structure.php` is canonical**: every School → Year → Branch →
Division that exists, and its strength. Faculty submit only a present count;
the denominator never comes from a submission. A school with no branches uses
an empty branch and the UI skips that step. Years vary per school, never
hardcoded. Schools whose headcounts have not arrived stay in
`placeholder_schools()` rather than show a percentage over invented numbers.
Management, Law and Liberal Arts list their programmes there as branches (Law:
BA LLB, BBA LLB, LLB and three LLMs; Liberal Arts: BA and three first-year
MAs); their labels from before that count under BBA, BA LLB and BA
(`LEGACY_BRANCH`).

**A reading is one present count per class per lecture**:
`days[date][classKey][HH:MM] = present`, with a parallel `faculty` map for who
filed it. A whole-day answer files under the slot `day`. A class longer than an
hour gives its end (the Form's Till question, the app's Till field) and files
as `09:30-11:30`, counting for every lecture it covers. A second person filing
the same class and slot is kept as `HH:MM~2`; the same person filing again
replaces their own reading.

- A day's number for a class is its **latest** reading; earlier ones are kept
  and listed under the class.
- A date range **averages** each class's days, never sums, so a week reads like
  a day; a class that reported once says so.
- Percentages divide by the **classes that reported**, and are always shown
  beside the `R/N classes reported` pill.
- **Students enrolled** (the summary card's third line) is the sum of the
  structure's strengths in scope, so a class counts once however often it
  reported. Invented strengths stay out (`class_estimated()`: the placeholder
  schools, plus `ESTIMATED_STRENGTHS` inside real ones), and `E of N classes`
  follows whenever that leaves any out. Partners count on their own tab only.
- **Semesters** (`includes/semester.php`): odd is 1 Jul to 31 Dec, even 1 Jan to
  30 Jun, both of the year that began in July (`Odd Sem 2026-27`). With no
  dates in the URL the page opens on a whole semester, first to last day with
  data: `?sem=` picks one, otherwise the semester of the newest day with data
  (so the gap between terms keeps the one just finished). The switcher is in
  the header of every tab (`semester_switcher()`, `includes/page.php`) and
  lists every semester with data plus the current and next ones. The choice
  rides in `?sem=` and a browser-session cookie, so it follows you between
  tabs. Report follows it like the dashboard; Events opens on a month in it;
  Exams is bounded by its dates (a past semester shows all its exams);
  Timetable draws the picked semester's own timetable when one was built
  (`timetable/rooms-<semester>.php`, `build.php --term`, schools' F-017
  workbooks read by `convert-template.py`), else this term's under a banner;
  Audit is this term's only and says so on any other semester. The dashboard's holiday strip shows only
  entries not yet over. Latest day / 7 / 30 days
  anchor on the semester on screen; a range from the chips or the date inputs
  belongs to the semester its last day falls in.

**Rosters** (`data/roster/<school>.php`) are per school, keyed by class. A class
with a roster gets a tick list in `mark.php` and `present` is computed on the
server; one without gets a number box, clamped to its strength.

## 6. Data pipeline

```
Google Form -> response Sheet -> Apps Script (tools/apps-script.gs)
                                    | POSTs the whole sheet as CSV,
                                    | secret in X-Ingest-Secret
                                    v
                               api/ingest.php -> cache/attendance.json (replaced every push)

Faculty phone -> mark.php -> data/submissions.php

cache/attendance.json + data/submissions.php -> merge_readings() -> index.php, api/division.php
```

- **Push, not pull.** The host blocks outbound HTTP from PHP, so Google sends
  the sheet to us. The cache file is the database; losing it costs nothing,
  since the next push rebuilds it in full.
- **Two writers, two files.** Ingest replaces its file on every push, so the app
  writes its own; the two are merged on read, the app winning on the same class,
  day and lecture.
- **The Form** asks School (which jumps to that school's section), Class (one
  dropdown per section, options from `php tools/form-options.php`), Present,
  Date of class, Faculty name and Time slot. Question titles are not
  load-bearing: a cell that parses as a real class label is the class.
- **Rows naming no known class are dropped** and named in the Apps Script log
  and the cache's `push` block.
- **MySQL (`db/schema.sql`) is not read from.** `get_db()` is lazy and the app
  runs without a database.
- A fresh checkout with nothing pushed shows bundled sample rows.

## 7. Accounts

The dashboard and timetable are open to everyone; only writing attendance needs
a login. There is no email on the host, so:

- Signup takes a per-school **join code** (instant); a wrong code queues the
  request for an admin instead of refusing it.
- Recovery is an admin generating a temporary password, shown once.
- The first admin is set in `includes/config.local.php` (server only).
- Sessions carry only the email and re-read the account each request, so
  disabling an account takes effect on its next click. A 30-day remember token
  sits beside the session.

Everything the live site writes for itself lives in `data/`: JSON behind a
`<?php exit; ?>` first line, so requesting one over the web returns a blank page.
It is gitignored and never uploaded.

### Audit levels

Everyone sees every school's audit, with or without an account. The level
only decides what an account can change. Set per account on `admin.php`, with
the account's timetable name (matched by name when not set):

| Level | Starts on | Does |
|---|---|---|
| Faculty | the summary; My subjects for their own files | upload, then submit once (a confirm pop-up); locked after |
| Program lead | their school | approve each upload, remark, hand a file back for editing |
| School dean | their school | read only |
| Main dean | every school | read only, sets the one audit deadline |
| Admin | everything | everything |

A file is on time when its first submission is on or before the deadline;
later ones still count and read late. Uploads (PDF, Office, images, 10 MB
each) sit in `data/audit-files/` behind the same guard line, so the only way
to one is `audit-file.php`.

## 8. Room timetable

Built offline from each school's timetable workbooks and PDFs by
`tools/timetable/build.php` into `timetable/rooms.php`. The source documents and
transcriptions carry faculty names, so they stay out of the repo
(`tools/timetable/data/`, gitignored) and so does the built file.

- **Rooms**: one room's week, picked by school, building and room. Opens on the
  whole week.
- **Free slots**: the same grid with free time in green, worked out by the clock
  across the schools' different period times, 8.00 to 5.45.
- **All rooms**: every room in a building as rows, one day at a time.
- **Overlapping slots**: a room booked twice at once, or a teacher down for two
  rooms at once.
- **Dean / Faculty workload**: one person's week across every room and their
  weekly hours, plus a per-school list of every teacher's hours.
- **Classes with no room** (minors, sheets that name no room) count toward a
  teacher's week and hours but never appear on a room grid.
- Tapping a class shows its attendance for that lecture.

Design's timetables are dated calendars rather than weekly grids, so the week
shown follows the date.

## 8b. Exams

`exams.php` over `includes/exams.php`, stored in one guarded file, `data/exams.php`:
`exams` (school, class, subject, date, start, end, reporting time, room, invigilators
needed), `duties` (exam, faculty member from the timetable, role, status, arrival time,
remark) and `mail` (late notices).

- Anyone reads; an admin changes (`exam_can_edit()`). `exam_can_mark()` is the hook for a
  future exam cell coordinator who marks attendance without editing the schedule.
- The schedule is added by hand, uploaded as .csv or .xlsx, or downloaded in that same format
  (Date, Start, End, Reporting, School, Class, Subject, Room, Invigilators needed,
  Invigilators). Reporting defaults to 30 minutes before the start.
- The upload also reads the exam cell's own duty chart (.xlsx or .csv, not PDF): a title
  naming the subject and, in brackets, the class; S. No, Name of Faculty and one date per
  session, its time on the row under it, a tick per duty. The school is picked on the form.
  A session already on the schedule at that day and time gets the names; a new one asks for
  as many invigilators as it has ticks.
- Views: By exam, Duty chart (faculty down the side, one column per session, the same layout
  as the exam cell's chart; its Excel uploads back in), Faculty duties, Report. Printed
  documents end with a line to sign per signatory, set per school with a shared fallback.
- Past exams (dated before today) are read only: no edit, duty or attendance change, and an
  upload skips them. By exam and Duty chart show upcoming exams unless Past or All is picked.
- Allocation is manual or automatic: the exam's own school first, only faculty not teaching
  or on another duty at that time, fewest duties first.
- Attendance: three buttons per duty, Present, Absent and Not applicable (a reserve invigilator
  who was not called on, left out of the percentages). On time and Late are never chosen and
  no time is typed: Present stamps the server's clock at the click, and a click after the
  reporting time is Late. Present again keeps the first stamp. A duty that becomes Late and
  has an email on file (the duty's, else the faculty member's account) queues one late
  notice. Remarks are saved on their own.
- Mail: this host cannot send mail. The notice rides in the reply to the Apps Script's next
  push (`mail` in `api/ingest.php`'s response); the script sends it with MailApp from the
  production target only and reports the ids back in the `X-Mail-Sent` header of the push
  after, which marks them sent.
- A sample week (next week) built from the timetable can be loaded onto an empty schedule and removed
  again.

## 9. Tech and deploy

- PHP 8, no framework, no Composer. Plain `<script src>` JavaScript, no build
  step. Charts are hand-drawn SVG (`js/charts.js`).
- Hosted on InfinityFree: FTP only. `tools/stage-upload.sh [ref|--all]` copies
  exactly the files to upload into `upload/`, paths intact. Never uploaded:
  `tools/`, `tests/`, `data/`, `includes/config.local.php`.
- Server-only config (`includes/config.local.php`): `INGEST_SECRET`, which must
  match the Apps Script, and the first admin.
- Pages send `Cache-Control: no-store`, because the host's edge caches pages.
- The PDF is `report.php` printed: the browser's print dialog over a print
  stylesheet. The page draws every class once and `js/report.js` filters it
  in place, so the PDF is always what is on screen. The partners tab still
  prints the dashboard itself.
- Tests are assert scripts in `tests/`, no framework. Run PHP ones with
  `php -d zend.assertions=1 -d assert.exception=1 tests/<file>.php`.

## 10. Open items

1. Real headcounts for Engineering 1st Year and the placeholder schools: the
   one thing left that makes every percentage true.
2. Student lists for the schools that have not sent one; each class moves from
   the number box to a tick list as its list lands.
3. Timetables for the schools not yet transcribed, and the abbreviations no
   sheet explains.
