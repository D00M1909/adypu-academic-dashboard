"""Turns the schools' F-017 timetable workbooks (the "Time Table and Class
Allotment" template with its "How to fill" tab) into the build's .json
transcriptions, one per workbook.

    python -I tools/timetable/convert-template.py <term folder> <out folder>

e.g. tools/timetable/data/sources/even-2026-27 -> tools/timetable/data/even-2026-27.

Every tab with a "Time / Day" header is one class. A period is a time row
("9.30 to 10.30"), usually followed by a "Room no." row. A lecture longer than
one row is a merged cell, so the merges are read (openpyxl), not guessed; a
school that typed the same lecture into each row instead (Hospitality) gets
consecutive identical cells joined. The course list under the grid turns
abbreviations into course names and initials into faculty, per tab, since
two tabs can give the same initials to different people.

The schools fill the template differently, and FILES below says how each one
does: where the room is (its own row, or inside the cell: "Room 001",
"- ULC 1 809", "Class room 205, ULC 1"), which building it is in, and how its
tabs become class labels. Periods with no room (Online, TBA, Field, ULC-1 with
no number) are left out, as the odd term's were, and printed.

Faculty names stay in the output, which lives under the gitignored data folder.
"""
import datetime, json, os, re, sys

import openpyxl

ROMAN = {1: 'I', 2: 'II', 3: 'III', 4: 'IV', 5: 'V', 6: 'VI', 7: 'VII', 8: 'VIII'}
DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday']
# Cells that are not a class: breaks, clubs, placement, self-study.
SKIP = re.compile(r'lunch|break|placement|library|mini project|activity|club|track|contest|'
                  r'masterclass|doubt|events|project ii and internship|^sports?$', re.I)
# Rooms that are not a room.
NO_ROOM = re.compile(r'^(online.*|tba|field|activity hour|studio session|respective classes|lab|\(?ulc-?\s*\d\)?|ulc\s*\d)$', re.I)
NOT_A_TEACHER = re.compile(r'^(visiting|new faculty|nf|tba|)$', re.I)


def tidy(v):
    return re.sub(r'\s+', ' ', str(v if v is not None else '')).strip()


def roman(n):
    return ROMAN.get(int(n), str(n))


def sem_of(text):
    """'Sem-IV', 'SEM 4', '2nd Year (IVth Sem)', 'Semester-II' -> 'IV'."""
    m = re.search(r'\((I{1,3}|IV|VI{0,3}|IX|V)(?:th|nd|rd|st)?\s*Sem\)', text, re.I) \
        or re.search(r'Sem(?:ester)?[\s\-]*(VIII|VII|VI|IV|V|I{1,3}|\d)\b', text, re.I)
    if not m: return ''
    s = m.group(1).upper()
    return roman(s) if s.isdigit() else s


# --- How each school filled it in ------------------------------------------------

def room_plain(r):
    return r


def room_hosp(r):
    # SHM-103, SHM-(103), (SHM)(101), SHM-(Bakery Lab): Hospitality's own block.
    r = re.sub(r'^\(?SHM\)?-?\s*', '', r).strip()
    r = re.sub(r'^\((.*)\)$', r'\1', r).strip()
    return re.sub(r'\blab\b', 'Lab', r[:1].upper() + r[1:]) if r else r


def room_film(r):
    r = {'3': '003', 'OO3': '003', '4': '004', 'Classroom_001': '001', 'HMCT LAB': 'HMCT Lab'}.get(r, r)
    return r.replace('Lab_', 'Lab ')


def room_som(r):
    return {'S2': 'IT Lab (S2)'}.get(r, r)


FILM = {'BBA MC': 'BBA Media & Communication', 'JMP': 'BA Journalism & Media Production',
        'FM': 'B.Sc Filmmaking', 'SE': 'B.Sc Sound Engineering', 'AVE': 'B.Sc Visual Effects & Animation',
        'GD': 'B.Sc Game Development', 'GAD': 'B.Sc Game Art & Design'}
SOM_SPEC = {'Mktg': 'Marketing', 'Fin': 'Finance', 'Fintech': 'FinTech', 'Ent': 'Entrepreneurship'}


def label_fy(tab, meta):
    return 'B.Tech First Year Div ' + tab.split('-', 1)[1]


def label_bme(tab, meta):
    prog = 'M.Tech' if meta['program'].startswith('M') else 'B.Tech'
    return f"{prog} Biomedical Sem {sem_of(meta['class'])}"


def label_som(tab, meta):
    parts = tab.split('-')
    sem = parts[1]
    if parts[0] == 'MBA': return f'MBA Sem {sem}'
    tail = parts[2] if len(parts) > 2 else ''
    return f'BBA Sem {sem} ' + (f'Div {tail}' if len(tail) == 1 else SOM_SPEC.get(tail, tail))


def label_hosp(tab, meta):
    prog = 'M.Sc HHA' if meta['program'].upper().startswith('MSC') else 'B.Sc HHA'
    return f"{prog} Sem {sem_of(meta['class'])}"


def label_film(tab, meta):
    m = re.match(r'^(.*?)\s+SEM\s+(\d)$', tab, re.I)
    return f'{FILM[m.group(1)]} Sem {roman(m.group(2))}'


def label_pixel(tab, meta):
    return 'PixelPop B.Tech CSE Cloud Computing & Gen AI Sem II'


def label_upgrad(tab, meta):
    return 'upGrad CSE (AI) Sem II Section ' + tab.split()[-1]


# key: (file name pattern, building, room in cell?, room fix, label)
FILES = {
    'firstyear': (r'^FY_Timetable_Even', 'ULC 6', True, room_plain, label_fy),
    'biomedical': (r'^Timetable_BME_Even', 'ULC 1', True, room_plain, label_bme),
    'management': (r'^SOM_Timetables_Even', 'ULC 1', False, room_som, label_som),
    'hospitality-bsc2': (r'^Time Table SemBSC-II', 'ULC 3', False, room_hosp, label_hosp),
    'hospitality-bsc6': (r'^Time Table Sem-VI', 'ULC 3', False, room_hosp, label_hosp),
    'hospitality-msc2': (r'^Time Table Sem-MSC-II', 'ULC 3', False, room_hosp, label_hosp),
    'film': (r'^School of Film and Media', 'School of Film & Media', False, room_film, label_film),
    'pixelpop': (r'^Pixel Pop', 'ULC 1', True, room_plain, label_pixel),
    'upgrad': (r'^timetable-SEM II-upGrad SOT-grid\.xlsx$', 'upGrad', False, room_plain, label_upgrad),
}


# --- Reading one tab -------------------------------------------------------------

TIME = re.compile(r'^(\d{1,2})[.:](\d{2})\s*(?:to|-)\s*(\d{1,2})[.:](\d{2})')


def minutes(h, m):
    h, m = int(h), int(m)
    return (h + 12 if h < 8 else h) * 60 + m


def clock(t):
    h, m = divmod(t, 60)
    return f'{h - 12 if h > 12 else h}.{m:02d}'


def course_list(rows):
    """Abbreviation/name/code -> (course name, faculty); initials -> faculty."""
    head = next((i for i, r in enumerate(rows) if r and r[0] == 'Course Code'), None)
    courses, people = {}, {}
    if head is None: return courses, people
    cols = rows[head]
    col = lambda name: next((i for i, v in enumerate(cols) if v.lower().startswith(name)), None)
    ab, nm, fac, ini = col('abbr') or col('abri'), col('course name'), col('faculty name'), col('initials')
    for r in rows[head + 1:]:
        if not r or r[0].startswith('Prepared'): break
        get = lambda i: r[i] if i is not None and i < len(r) else ''
        name, who = get(nm), re.sub(r'^Visiting\s*-\s*', '', get(fac))
        if NOT_A_TEACHER.match(who): who = ''
        if not name: continue
        for k in (get(ab), name, r[0]):
            if k: courses[key(k)] = (name, who)
        i = get(ini).strip('() ')
        if i and not i.isdigit() and who: people[i.upper()] = who
    return courses, people


def key(s):
    s = s.lower().replace('&', 'and')
    s = re.sub(r'\s+(i|1)$', '', s.strip())
    return re.sub(r'[^a-z0-9]+', '', s)


def read_tab(ws, conf, notes, tag):
    building, in_cell, fix_room, label = conf[1:]
    rows = [[tidy(c.value) for c in r] for r in ws.iter_rows()]
    hdr = next((i for i, r in enumerate(rows) if 'Time / Day' in r), None)
    if hdr is None: return None
    tcol = rows[hdr].index('Time / Day')
    # Pixel Pop wrote the first week's dates where the day names go.
    as_day = lambda d: DAYS[datetime.date.fromisoformat(d[:10]).weekday()] \
        if re.match(r'\d{4}-\d{2}-\d{2}', d) and datetime.date.fromisoformat(d[:10]).weekday() < 5 else d
    days = {j: as_day(d) for j, d in enumerate(rows[hdr]) if as_day(d) in DAYS}
    meta = {'program': '', 'class': ''}
    for r in rows[:hdr]:
        for j, v in enumerate(r):
            for k, f in (('Program Name:', 'program'), ('Class:', 'class')):
                if v.startswith(k): meta[f] = v[len(k):].strip() or next((x for x in r[j + 1:] if x), '')
    courses, people = course_list(rows)
    cls = label(ws.title, meta)

    # Time rows: row index -> (start, end), with the room row under it if any.
    times, room_row = {}, {}
    for i in range(hdr + 1, len(rows)):
        m = TIME.match(rows[i][tcol] if tcol < len(rows[i]) else '')
        if m:
            a, b = minutes(m[1], m[2]), minutes(m[3], m[4])
            times[i] = (a, b if b > a else b + 12 * 60)
            if i + 1 < len(rows) and rows[i + 1][tcol].lower().startswith('room'): room_row[i] = i + 1
        elif rows[i] and rows[i][tcol] == 'Course Code':
            break

    merged = {}   # (row, col) of a merge's top-left -> last row it covers; other cells -> None
    for rng in ws.merged_cells.ranges:
        for r in range(rng.min_row, rng.max_row + 1):
            for c in range(rng.min_col, rng.max_col + 1):
                merged[(r - 1, c - 1)] = None
        for c in range(rng.min_col, rng.max_col + 1):
            merged[(rng.min_row - 1, c - 1)] = rng.max_row - 1
        # A merge across days repeats the text in each day it covers.
        for c in range(rng.min_col + 1, rng.max_col + 1):
            if c - 1 < len(rows[rng.min_row - 1]): rows[rng.min_row - 1][c - 1] = rows[rng.min_row - 1][rng.min_col - 1]

    order = sorted(times)
    periods = []  # [day, start, end, text, room text]
    for j, day in days.items():
        for i in order:
            text = rows[i][j] if j < len(rows[i]) else ''
            if (i, j) in merged and merged[(i, j)] is None: continue
            if not text or SKIP.search(text): continue
            last = merged.get((i, j), i)
            covered = [t for t in order if i <= t <= last] or [i]
            start, end = times[i][0], times[covered[-1]][1]
            room = ''
            if i in room_row and room_row[i] > last:
                rr = room_row[i]
                room = rows[rr][j] if j < len(rows[rr]) else ''
            prev = periods[-1] if periods else None
            if prev and prev[0] == day and prev[3] == text and prev[4] == room and prev[2] == start:
                prev[2] = end
                continue
            periods.append([day, start, end, text, room])

    entries = []
    for day, start, end, text, room in periods:
        # Two rooms for two batches: "006 002", "Recording Studio 002" (a line break, flattened).
        rooms = [x.strip() for x in re.split(r'/|(?<!HMCT)\s+(?=\d{3}\b)', room) if x.strip()] if room else []
        for n, (subj, who, cell_room) in enumerate(split_cell(text, courses, people)):
            r = cell_room if in_cell else (rooms[min(n, len(rooms) - 1)] if rooms else '')
            r = fix_room(tidy(r))
            if not r or NO_ROOM.match(r):
                notes.append(f'{tag} {cls} {day} {clock(start)}: "{text}" has no room ({room or "none"}), left out')
                continue
            name, fac = courses.get(key(subj), (subj, ''))
            fac = ' / '.join(people.get(w.upper(), '') for w in who if people.get(w.upper())) if who else fac
            hours = (end - start) / 60
            lab = bool(re.search(r'\b(lab|laboratory|practical|pr)\b', name + ' ' + subj, re.I))
            entries.append([day, clock(start), int(hours) if hours == int(hours) else round(hours, 2),
                            name, r, fac, lab, ''])
    return {'class': cls, 'page': ws.title, 'entries': entries}


def split_cell(text, courses, people):
    """One cell -> [(subject, [initials], room in the cell)]. Handles
    "B1: FP-II Lab (AG) Room 004 B2: FOP Lab (DBR) Room 106", "IASE (MR) LS (JD)",
    "AOI [PK] - ULC 1 809", "Fundamentals of Bakery II Pr(NZ)" and
    "Database Management Systems , [E0516A] Class room 205, ULC 1"."""
    out = []
    for part in [p for p in re.split(r'\bB\d\s*:\s*', text) if p.strip()]:
        segs, last = [], 0
        for m in re.finditer(r'[\(\[]([^()\[\]]+)[\)\]]', part):
            inner = m.group(1).strip()
            ids = [x.strip() for x in inner.split('/')]
            if all(x.upper() in people or NOT_A_TEACHER.match(x) or re.fullmatch(r'[A-Z]{1,4}\d?', x) for x in ids) \
                    and not re.fullmatch(r'[A-Z]\d{4}[A-Z]', inner):
                segs.append([part[last:m.start()].strip(' ,-'), [x for x in ids if not NOT_A_TEACHER.match(x)], ''])
                last = m.end()
            elif re.fullmatch(r'[A-Z]\d{4}[A-Z]', inner):
                segs.append([inner, [], ''])
                last = m.end()
        tail = part[last:].strip(' ,')
        if not segs:
            segs = [[tail, [], '']]
            tail = ''
        room = room_in(tail)
        if room:
            segs[-1][2] = room
            tail = ''
        elif tail and len(segs) == 1 and not segs[0][1]:
            segs[0][0] = (segs[0][0] + ' ' + tail).strip()
        for s in segs:
            if not s[2]: s[2] = room_in(part)
            out.append(tuple(s))
    return out


def room_in(text):
    for pat in (r'Room\s+(\w+)', r'ULC\s*\d\s+(\d{3}[A-Z]?)', r'Class room\s+(\d+)'):
        m = re.search(pat, text, re.I)
        if m: return m.group(1)
    return ''


def main(src, out):
    os.makedirs(out, exist_ok=True)
    notes = []
    for root, _, files in os.walk(src):
        for f in sorted(files):
            conf = next(((k, *v[1:]) for k, v in FILES.items() if re.search(v[0], f)), None)
            if not conf: continue
            wb = openpyxl.load_workbook(os.path.join(root, f), data_only=True)
            classes = [c for ws in wb.worksheets if ws.title not in ('Example', 'How to fill')
                       for c in [read_tab(ws, conf, notes, conf[0])] if c and c['entries']]
            doc = {'source': f, 'building': conf[1],
                   'note': 'Read by script (tools/timetable/convert-template.py) from the school\'s F-017 workbook. '
                           'Each entry: [day, start, hours, subject, room, faculty, lab, note].',
                   'faculty': {}, 'subjects': {}, 'classes': classes}
            with open(os.path.join(out, conf[0] + '.json'), 'w', encoding='utf-8') as fh:
                json.dump(doc, fh, ensure_ascii=False, indent=1)
            print(f'{conf[0]}: {len(classes)} classes, {sum(len(c["entries"]) for c in classes)} periods  <- {f}')
    print(f'\nLeft out ({len(notes)}):')
    for n in notes: print('  ' + n)


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
