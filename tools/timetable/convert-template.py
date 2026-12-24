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

A class the sheet gives no room at all (Sunstone's BCA, Emversity) goes to
workload-extra.json instead: its teachers' hours count, no room shows it.
Law's own template and Sunstone's two-sections-a-row sheet have their own
readers at the bottom (read_law, read_sections).

Faculty names stay in the output, which lives under the gitignored data folder.
"""
import datetime, difflib, json, os, re, sys

import openpyxl

ROMAN = {1: 'I', 2: 'II', 3: 'III', 4: 'IV', 5: 'V', 6: 'VI', 7: 'VII', 8: 'VIII'}
DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday']
# Cells that are not a class: breaks, clubs, placement, self-study.
SKIP = re.compile(r'lunch|break|placement|library|mini project|activity|club|track|contest|'
                  r'masterclass|doubt|events|project ii and internship|^sports?$', re.I)
# Rooms that are not a room.
NO_ROOM = re.compile(r'^(online.*|tb[ad]|field|activity hour|studio session|respective classes|lab|\(?ulc-?\s*\d\)?|ulc\s*\d)$', re.I)
NOT_A_TEACHER = re.compile(r'^(visiting|new faculty|nf|tba|)$', re.I)
NOBODY = re.compile(r'^((new )?visi(ti)?ng( faculty)?|spcr( team)?|mr\. ip|new faculty\s*\d*|nf\s*\d*|tba|tbh.*|to be allotted|l&t.*|na|)$', re.I)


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


def initials(s, people):
    """'UM/TK' -> ['UM', 'TK'], or None when the brackets hold something else."""
    ids = [x.strip() for x in s.split('/')]
    ok = all(x.upper() in people or NOBODY.match(x) or re.fullmatch(r'[A-Z]{1,4}', x) for x in ids)
    return [x for x in ids if x.upper() in people or not NOBODY.match(x)] if ok else None


def one(text, people):
    """'CAN Lab (SJ) BE Lab' -> ('CAN Lab', ['SJ'], 'BE Lab', '')."""
    m = re.match(r'^(.*?)\s*\(([^()]*)\)\s*(.*)$', tidy(text))
    ids = initials(m[2], people) if m else None
    return (m[1], ids, m[3], '') if ids is not None else (tidy(text), [], '', '')


# Each reads one cell, line breaks kept: [(subject, initials, room, note)].
def cell_plain(raw, people, courses):
    return [one(p, people) for p in re.split(r'(?<=\))\s*/\s*', tidy(raw))]


def cell_two_lines(raw, people, courses):
    # "HRM" over "SK".
    subj, _, who = raw.partition('\n')
    return [(tidy(subj), [tidy(who)] if tidy(who) else [], '', '')]


def cell_biotech(raw, people, courses):
    text = tidy(raw)
    b = re.search(r'\s*Batch\s*(\d)', text)
    if b: text = text.replace(b[0], '')
    subj, ids, room, _ = one(text, people)
    if not ids and not room:
        m = re.match(r'^(.*?)\s+((?:BE|DST|Mac|Food) lab|\d{3})$', text, re.I)
        if m: subj, room = m[1], m[2]
    subj = {'CAD': 'CADD', 'MDl': 'MDI'}.get(subj, re.sub(r'\s+Minor$', '', subj))
    return [(subj, ids, room, f'Batch {b[1]}' if b else '')]


def cell_seamedu(raw, people, courses):
    # "DBMS Lab (NL)", "Batch 1 - DL2", "DSA Lab (SB)", "Batch 2 - DL3", a line each.
    out = []
    for line in filter(None, map(tidy, raw.split('\n'))):
        if out and '(' not in line:
            m = re.match(r'^(?:(Batch \d)\s*-\s*)?(.+)$', line)
            out[-1] = (*out[-1][:2], m[2], m[1] or '')
        else:
            out.append(one(line, people))
    return out


def cell_sola(raw, people, courses):
    """Option groups that run side by side stay one booking in the class's own
    room, since the other options' rooms are not named."""
    lines = [tidy(re.sub(r'\[(Hons|Res)\]|\(Elective\)', '', x)) for x in raw.split('\n')]
    lines = [x for x in lines if x and x != 'Combined class']
    if lines[0].startswith('Minor (MDMC)'):
        opts = re.findall(r'(\w+)\s*\((\w+)\)', ' '.join(lines[1:]))
        return [('Minor: ' + ' / '.join(courses.get(key(a), (a,))[0] for a, _ in opts), [i for _, i in opts if i.upper() in people], '', '')]
    parts = [one(re.sub(r'\s+Practical\b', '', x), people) for x in lines]
    if len(parts) == 1: return parts
    return [(' / '.join(courses.get(key(p[0]), (p[0],))[0] for p in parts), [i for p in parts for i in p[1]], '', '')]


def room_biotech(r):
    r = re.sub(r'^Online\s+', '', r)
    return {'be lab': 'BE Lab', 'dst lab': 'DST Lab', 'mac lab': 'Mac Lab', 'food lab': 'Food Lab'}.get(r.lower(), r)


def room_sola(r):
    return re.sub(r'\s*(\+ option.*|\(combined\))$', '', r)


def room_seamedu(r):
    # "ULC-705" is ULC 1's; D1 to D3 and DL1 to DL4 are Seamedu's own.
    r = {'ULC-LAB6': 'ULC-Lab 6', 'ULC-ITLAB': 'ULC-IT Lab'}.get(r, r)
    return re.sub(r'^ULC-', 'ULC 1 ', r)


def room_sunstone(r):
    # SOH is the School of Hospitality, in ULC 3.
    m = re.match(r'^Room (\d+) SOH$', r)
    return f'ULC 3 {m[1]}' if m else re.sub(r'\s+SOE$', ' (SOE)', r)


BIOTECH = {'SY': 'B.Tech BT Sem IV', 'BI_3rdYr': 'B.Tech BT-BI Sem VI', 'MBT_3rdYr': 'B.Tech BT-MBT Sem VI',
           'FT_3rdYr': 'B.Tech BT-FT Sem VI', 'MBT_4thYr': 'B.Tech BT-MBT Sem VIII', 'BI_4thYr': 'B.Tech BT-BI Sem VIII',
           'FT_4thYr': 'B.Tech BT-FT Sem VIII', 'Mtech1Yr': 'M.Tech BT Sem II', 'Mtech2ndYr': 'M.Tech BT Sem IV'}
SOLA = {'PSY': 'Psychology', 'ECO': 'Economics', 'ENG': 'English', 'PIR': 'Politics & IR'}


def label_sola(tab, meta):
    prog, sub, _, sem = tab.split()
    return f'{prog} {SOLA[sub]} Sem {sem}'


def label_seamedu(tab, meta):
    m = re.match(r'^(.*?)(?: First Year(?:-(\w))?)? Sem (\d)$', tab)
    return f'Seamedu {m[1]} Sem {roman(m[3])}' + (f' Div {m[2]}' if m[2] else '')


def label_csit(tab, meta):
    return f'Sunstone B.Tech CS-IT Sem {roman(tab[3])} Div {tab[-1]}'


def label_bca(tab, meta):
    return 'Sunstone ' + tab.replace('-SEM-', ' Sem ')


def label_sunstone_mba(tab, meta):
    prog, sem = re.match(r'^(MBA|BBA)(?: SEM)? (\w+)', tab).groups()
    spec = re.search(r'\((.*)\)', meta['program'])
    return f'Sunstone {prog} Sem {sem}' + (f' {spec[1]}' if prog == 'BBA' else '')


def cell_cse(raw, people, courses):
    # "DBMS Lab(MA)"; "PR(SPCR)" is on half the course lists only.
    m = re.match(r'^(.*?)\s*\(([^()]*)\)$', tidy(raw))
    if not m: return [(tidy(raw), [], '', '')] if 'MDMC' in raw else []
    return [('Placement Readiness & Career Skills' if m[1] == 'PR' else m[1], [m[2]], '', '')]


def cell_mech(raw, people, courses):
    """Subject and room on their own lines ("FM(SAS)", "ULC1 503"); a lab hour is
    a line per batch ("FM LAB B1", "TOMLAB B2") and names no room."""
    lines = [tidy(x) for x in raw.split('\n') if tidy(x)]
    room = lines.pop() if re.match(r'^ULC', lines[-1]) else ''
    room = 'Computer Lab' if 'COMP LAB' in room else re.sub(r'^ULC\s*(\d)', r'ULC \1', room)
    out = []
    for x in lines:
        if x in ('PROJECT', 'INTERNSHIP'): continue
        batch = re.findall(r'\bB(\d)', x)
        who = re.findall(r'\((\w+)\)', x)
        lab = re.search(r'LAB\b|\bPR\b', x)
        subj = tidy(re.sub(r'\([^)]*\)|&|\bB\d|LAB\b|\bPR\b|\bMDMC\b|-\s*OP\b|-\s*(?=MDMC)', ' ', x)).strip(' -')
        out.append((subj + (' Lab' if lab else ''), who, room, 'Batch ' + ' and '.join(batch) if batch else ''))
    return out


def cell_aero(raw, people, courses):
    # Options side by side, "SS (PB)/IDA (AP) / EMUAV (KV)", some with no one named yet: "EHAT ()".
    full = {'LIC': 'Linear Integrated Circuits', 'BCPS': 'Basic Combat Platform Structure',
            'EMUAV': 'Engineering Materials for Unmanned Aerial Vehicles'}
    parts = [one(p, people) for p in tidy(raw).split('/')]
    return [(full.get(p[0], p[0]), *p[1:]) for p in parts if not re.match(r'^(PS - II|Assignment)', p[0])]


def cell_emversity(raw, people, courses):
    # A course code after the name: "Clinical Pathology (S0110A)".
    text = tidy(re.sub(r'\([A-Z]\d{4}[A-Z]\)|//', ' ', raw))
    return [] if re.match(r'^(VR\b|class ?test|mentor|discussion|assesment)', text, re.I) else [(text, [], '', '')]


def cell_civil(raw, people, courses):
    """"S1-CT (AV) S2-FM (KK) S3-GT (RS)": three batches at once in one lab, by
    the lecture's abbreviation. L&T's sessions are online, by nobody of ours."""
    text = tidy(raw)
    if 'L&T' in text: return []
    out = []
    for batch, subj, who in re.findall(r'(?:\b([ST]\d)\s*-\s*)?([A-Z][\w -]*?)\s*\((\w+)\)', text):
        if batch.startswith('S') and key(subj + ' LAB') in courses: subj += ' LAB'
        out.append((subj, [] if who == 'VF' else [who], '', f'Batch {batch}' if batch else ''))
    return [(*x[:3], '') for x in out] if len(out) > 1 else out


def room_civil(r):
    # "ULC6, Wing C- 14": C wing is ULC 7, whose rooms have three digits.
    m = re.match(r'^ULC6, Wing C-\s*(\d+)$', r)
    return f'ULC 7 {int(m[1]):03d}' if m else re.sub(r'^ULC\s*(\d)-', r'ULC \1 ', r)


def label_cse(tab, meta):
    year, prog, div = tab.split()
    return f"B.Tech {prog} Sem {'IV' if year == 'SY' else 'VI'} Div {div}"


def label_mech(tab, meta):
    if tab == 'MEVIII': return 'B.Tech ME-AE Sem VIII; B.Tech Robotics Sem VIII'
    return f"B.Tech {'ME-AE' if tab[0] == 'M' else 'Robotics'} Sem {tab[2:]}"


AERO = {'AN-II & AV-II': 'B.Tech Aeronautical & Avionics Sem II', 'AS II & IPAS II': 'B.Tech & IP Aerospace Sem II',
        'DT II & IPDT II': 'B.Tech & IP Defence Technology Sem II', 'AE 4th': 'B.Tech Aeronautical Sem IV',
        'AS & IPAS -4th': 'B.Tech & IP Aerospace Sem IV', 'IPDT -4th': 'IP Defence Technology Sem IV',
        'AV-4th': 'B.Tech Avionics Sem IV', 'AE 6th': 'B.Tech Aeronautical Sem VI', 'AS 6th': 'B.Tech Aerospace Sem VI',
        'DT 6th': 'B.Tech Defence Technology Sem VI', 'AV 6th': 'B.Tech Avionics Sem VI',
        'AS-8th': 'B.Tech Aerospace Sem VIII', 'AE-8th': 'B.Tech Aeronautical Sem VIII'}
# Its other rooms are the department's own; the building is not named.
AERO_CONF = ('Aerospace', False, room_plain, lambda t, m: 'Aero ' + AERO[t],
             {'tabs': '|'.join(map(re.escape, AERO)), 'cell': cell_aero, 'by': 'line', 'trust': ('DS Lab',), 'split': True, 'hours': True,
              'also': {'PP Lab': 'PPL', 'SS -I': 'SS', 'CCA II': 'CCA', 'SS Lab': 'SM Lab', 'AD Lab': 'AP Lab', 'AD': 'AS', 'FEM': 'FME'}})
# Emversity sends each class twice: a full day, and a half-day shift ("revised")
# that puts Sem II before noon and Sem IV after it. The shifts are the later
# ones, and the only ones that name a room. CVT Sem IV has a full day only.
EMVERSITY = {'RT 1ST HALF TT': 'RT Sem II', 'MLS 2nd sem 1st half': 'MLS Sem II', 'CVT REVISED 1ST HALF SEM II': 'CVT Sem II',
             'AOTT 1st half 2nd sem revised': 'AOTT Sem II', 'MLS 4th sem 2nd half': 'MLS Sem IV',
             'CVT SEM IV TT': 'CVT Sem IV', 'AOTT 2 ND HALF 4TH SEM REVISED': 'AOTT Sem IV'}


FLYGLAM = {'tabs': 'Timetable', 'cell': cell_plain, 'hours': True}
# key: (file name pattern, building, room in cell?, room fix, label[, options])
# Options, for the sheets since 22 Dec 2026: 'tabs' the class tabs by name,
# 'cell' how one cell reads, 'also' abbreviations the course list spells
# another way. With them the room is the cell's own, else the room row's.
# Since 23 Dec: 'by' who teaches when the initials and the course list disagree
# ('course' the list, 'line' the list if it has that very line, bar 'trust'),
# 'split' a room per option ("402/403/405"), 'hours' count periods with no room
# as workload, 'shared' one class label for a minor every division takes,
# 'wrapped' tabs whose subject runs on into the room row.
FILES = {
    'firstyear': (r'^FY_Timetable_Even', 'ULC 6', True, room_plain, label_fy),
    'biomedical': (r'^updated-TT_BME_Even', 'ULC 1', True, room_plain, label_bme),
    'management': (r'^SOM_Timetables_Even.*\(1\) \(1\)\.xlsx$', 'ULC 1', False, room_som, label_som),
    'hospitality-bsc2': (r'^Time Table SemBSC-II', 'ULC 3', False, room_hosp, label_hosp),
    'hospitality-bsc6': (r'^Time Table Sem-VI', 'ULC 3', False, room_hosp, label_hosp),
    'hospitality-msc2': (r'^Time Table Sem-MSC-II', 'ULC 3', False, room_hosp, label_hosp),
    'film': (r'^School of Film and Media', 'School of Film & Media', False, room_film, label_film),
    'pixelpop': (r'^Pixel Pop', 'ULC 1', True, room_plain, label_pixel),
    'upgrad': (r'^timetable-SEM II-upGrad SOT-grid\.xlsx$', 'upGrad', False, room_plain, label_upgrad),
    # BBA Sem IV's rooms are still "TBD"; MBA Sem IV and BBA Sem VI are on internship until 3.30.
    'flyglam-bba4': (r'^Flyglam BBA_Aviation_Sem4', 'ULC 1', False, room_plain, lambda t, m: 'Flyglam BBA Aviation Sem IV', FLYGLAM),
    'flyglam-mba4': (r'^Flyglam Sem4_MBA', 'ULC 1', False, room_plain, lambda t, m: 'Flyglam MBA Aviation Sem IV', FLYGLAM),
    'flyglam-bba6': (r'^Flyglam Sem6_BBA', 'ULC 1', False, room_plain, lambda t, m: 'Flyglam BBA Aviation Sem VI', FLYGLAM),
    'biotech': (r'Biotechnology_Timetable_2027', 'ULC 1', True, room_biotech, lambda t, m: BIOTECH[t],
                {'tabs': '|'.join(BIOTECH), 'cell': cell_biotech}),
    'sola': (r'^SOLA_Even', 'ULC 1', False, room_sola, label_sola, {'tabs': r'(BA|MA) \w+ Sem \w+', 'cell': cell_sola}),
    'seamedu': (r'^SOT_Even', 'Seamedu', False, room_seamedu, label_seamedu,
                {'tabs': r'(B\.Tech|BCA|MCA) .* Sem \d', 'cell': cell_seamedu}),
    'emversity': (r'^Combined TT of 2nd SEM', 'Emversity', False, room_plain, lambda t, m: 'Emversity ' + EMVERSITY[t],
                  {'tabs': '|'.join(map(re.escape, EMVERSITY)), 'cell': cell_emversity, 'wrapped': r'CVT REVISED.*', 'also': {'Disaster Management & EVS': 'Disaster Management and Environmental Studies', 
                      'Advanced ECHO Practical': 'AECHO-P', 'Applied Anatomy and Physiology': 'AAPPCC',
                      'Applied Anatomy and Physiology pharmacology': 'AAPPCC', 'Basics Electrocardiography': 'BECG',
                      'Basics (LAB) Electrocardiography': 'BECGP', 'Biochemistry and Haematology Lab': 'B&HP',
                      'Medical Law and Ethics': 'MLEV', 'Biochemistry and Haematology': 'B&H',
                      'Biochemistry and Hematology': 'BH'}}),
    'cse': (r'^CSE_AIDS_Even', 'ULC 1', False, lambda r: re.sub(r'^ULC (\d)-\s*', r'ULC \1 ', r), label_cse,
            {'tabs': r'(SY|TY) (CSE|AIDS|CS) [A-E]', 'cell': cell_cse, 'by': 'course', 'hours': True,
             'shared': lambda name, cls: re.sub(r'B\.Tech \w+ Sem (\w+) Div \w', lambda m: f"B.Tech {'CSE / AIDS' if m[1] == 'IV' else 'CSE / AIDS / CS'} Sem {m[1]} (MDMC)", cls)
             if name.startswith('MDMC') else cls}),
    'mechanical': (r'^Mechanical Robitics', 'ULC 1', True, room_plain, label_mech,
                   {'tabs': r'(ME|RA)[IV]+', 'cell': cell_mech, 'by': 'course', 'hours': True,
                    'also': {'FAS': 'FAM', 'EEEM': 'EDEM', 'DM': 'DMI', 'QE': 'QE-OP'}}),
    'civil': (r'^Civil Department Time Table', 'ULC 1', False, room_civil,
              lambda t, m: f"B.Tech Civil Sem {'IV' if t == 'SE' else 'VI'} ({t}-A)",
              {'tabs': 'SE|TE', 'cell': cell_civil, 'split': True, 'hours': True}),
    **{f'aero-{n}': (rf'^Timetable-{n}\w+ Year EVEN', *AERO_CONF) for n in range(1, 5)},
    # The per-semester copies beside this one hold the same grids.
    'sunstone-csit': (r'^Timetable_Even_Sem_2026-27\.xlsx$', 'Sunstone', False, room_plain, label_csit,
                      {'tabs': r'Sem\d-\w', 'cell': cell_plain}),
    'sunstone-bca': (r'^ADYPU-BCA-MCA', 'Sunstone', False, room_plain, label_bca, {'tabs': r'(BCA|MCA)-SEM-\w+', 'cell': cell_plain}),
    'sunstone-mba': (r'^ADYPU BBA MBA', 'Sunstone', False, room_sunstone, label_sunstone_mba,
                     {'tabs': r'(MBA|BBA) .*', 'cell': cell_plain}),
    # Named "SEM 1", but its courses are Sem II's (Business Communication-II, and Management's own Sem II list).
    'sunstone-bba2': (r'^BBA SEM 1 Time Table', 'Sunstone', False, room_plain, lambda t, m: 'Sunstone BBA Sem II Div F',
                      {'tabs': 'Timetable', 'cell': cell_two_lines, 'also': {'BC-II': 'BM-II'}}),
}


# --- Reading one tab -------------------------------------------------------------

TIME = re.compile(r'^(\d{1,2})[.:-](\d{2})\s*(?:to|-)\s*(\d{1,2})[.:](\d{2})', re.I)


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
        # "A B, C D" or "A B / C D" with "AB/CD": each their own initials.
        several = [w.strip() for w in re.split(r',|/', who)]
        if len(several) > 1 and len(several) == len(i.split('/')):
            people.update({x.strip().upper(): w for x, w in zip(i.split('/'), several)})
    return courses, people


def plain_name(name):
    """A course list's name without its asides: "(with MA PIR Sem II)", "[Hons]"."""
    name = re.sub(r'^Minor \(MDMC\) option:\s*|\s*\[[^\]]*\]|\s*\((with |sheet says|faculty not)[^)]*\)', '', name)
    name = re.sub(r'\(Elective:.*\)', '(Elective)', name)
    name = re.sub(r'\s*-\s*\d credit$', '', name)
    return re.sub(r'\bLaboratory$', 'Lab', name)


def one_spelling(books):
    """Two spellings behind one email address are one person: the one whose
    surname the address agrees with, else the most used."""
    seen = {}
    for rows in books:
        head = next((i for i, r in enumerate(rows) if r and r[0] == 'Course Code'), None)
        if head is None: continue
        f = next((i for i, v in enumerate(rows[head]) if v.lower() == 'faculty name'), None)
        e = next((i for i, v in enumerate(rows[head]) if 'email' in v.lower()), None)
        if f is None or e is None: continue
        for r in rows[head + 1:]:
            if '@' in r[e] and not NOBODY.match(r[f]): seen.setdefault(r[e].lower(), []).append(r[f])
    out = {}
    for mail, names in seen.items():
        last = re.split(r'[._]', mail.split('@')[0])[-1]
        best = max(names, key=lambda n: (n.lower().endswith(last), names.count(n)))
        out.update({n: best for n in names})
    return out


def lists_for(rows, spell, also):
    """course_list() for the newer sheets: also "UM/TK" for "First / Second",
    "Name (Visiting Faculty)", and a lab with no line of its own."""
    head = next((i for i, r in enumerate(rows) if r and r[0] == 'Course Code'), None)
    courses, people = {}, {}
    if head is None: return courses, people
    at = lambda *n: next((i for i, v in enumerate(rows[head]) if v.lower().startswith(n)), None)
    ab, nm, fac, ini = at('abb', 'abr'), at('course name'), at('faculty name'), at('initials')
    for r in rows[head + 1:]:
        if r[0].startswith('Prepared'): break
        name = plain_name(r[nm])
        if not name: continue
        who = [tidy(re.sub(r'\(.*?\)', '', w)) for w in spell.get(r[fac], r[fac]).split('/')]
        ids = [x.strip() for x in r[ini].split('/')] if ini is not None else []
        if len(ids) == len(who):
            for i, w in zip(ids, who):
                if i and not NOBODY.match(w): people[i.upper()] = w
        got = (name, ' / '.join(w for w in who if not NOBODY.match(w)))
        for k in (r[ab], r[nm], name, re.sub(r'\s*\([^)]*\)$', '', name)):
            if key(k): courses.setdefault(key(k), got)
    for typed, listed in also.items():
        if key(listed) in courses: courses[key(typed)] = courses[key(listed)]
    return courses, people


def key(s):
    s = s.lower().replace('&', 'and')
    # "Mathematics 2 Lab" is "Mathematics II Lab", "Algorithms Lab" "Algorithms I Lab".
    s = re.sub(r'\s+(i|1)(?=\s+lab$|$)', '', re.sub(r'\b2(?=\s+lab$)', 'ii', s.strip()))
    return re.sub(r'[^a-z0-9]+', '', s)


def read_tab(ws, conf, notes, tag, spell={}, everyone={}):
    building, in_cell, fix_room, label = conf[1:5]
    opts = conf[5] if len(conf) > 5 else None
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
    courses, people = lists_for(rows, spell, opts.get('also', {})) if opts else course_list(rows)
    if opts: people = everyone | people
    cls = label(tidy(ws.title), meta)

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
            under = room_row.get(covered[-1], 0)
            if under > last:
                rr = under
                room = rows[rr][j] if j < len(rows[rr]) else ''
            prev = periods[-1] if periods else None
            if prev and prev[0] == day and prev[3] == text and prev[4] == room and prev[2] == start:
                prev[2] = end
                continue
            periods.append([day, start, end, text, room])

    entries, loose = [], []
    if opts:
        raw = {tidy(c.value): str(c.value) for r in ws.iter_rows() for c in r if c.value is not None}
        # "Room no. 311" in the label column: the tab's one room.
        named = next((m[1] for i in room_row.values() if (m := re.match(r'^room no\.?\s*(\d+)$', rows[i][tcol], re.I))), '')
        wrapped = re.fullmatch(opts.get('wrapped', '$^'), tidy(ws.title))
        for day, start, end, text, room in periods:
            if wrapped: text, room = f'{text} {room}'.strip(), ''
            parts = opts['cell'](raw.get(text, text), people, courses)
            each = [x.strip() for x in room.split('/')] if opts.get('split') else [room]
            # Three options and one room: one booking, or the room would clash with itself.
            together = len(parts) > 1 and opts.get('split') and len(each) == 1
            built = []
            for n, (subj, who, cell_room, note) in enumerate(parts):
                here = (each[n] if n < len(each) else '') if len(parts) > 1 and len(each) > 1 else room
                r = fix_room(tidy(cell_room or here or named))
                base = re.sub(r'\s*-?\s*\blab\b', '', subj, flags=re.I)
                name, fac = courses.get(key(subj)) or courses.get(key(base)) or (subj, '')
                name = name[:1].upper() + name[1:]
                known = [people[w.upper()] for w in who if w.upper() in people]
                by = opts.get('by')
                if by == 'course' or by == 'line' and (key(subj) in courses and subj not in opts['trust'] or not known):
                    # "Dr. A. B. Cee / Ms. Dee E" and "(DE)": the one whose initials these are.
                    mine = [f for f in fac.split(' / ') if who and
                            ''.join(re.findall(r'\b[A-Z]', re.sub(r'^\w+\.\s*', '', f))).startswith(who[0].upper())]
                    fac = ' / '.join(mine) or fac
                elif known: fac = ' / '.join(dict.fromkeys(known))
                # No Initials column (Biotech): the course's own teacher, if the initials are theirs.
                elif who and ''.join(re.findall(r'[A-Z]', re.sub(r'^\w+\.\s*', '', fac.title() if fac.islower() else fac)))[:1] != who[0][:1]:
                    notes.append(f'{tag} {cls} {day} {clock(start)}: "{text}" initials are not {fac or "anyone"} in the course list')
                hours = (end - start) / 60
                lab = bool(re.search(r'\b(lab|practical)\b', name + ' ' + subj, re.I))
                e = [day, clock(start), int(hours) if hours == int(hours) else round(hours, 2), name, r, fac, lab, note]
                built.append((e, r, subj))
            if together and built:
                e = built[0][0]
                e[3], e[5] = ' / '.join(x[0][3] for x in built), ' / '.join(x[0][5] for x in built if x[0][5])
                built = built[:1]
            for e, r, subj in built:
                if r and not NO_ROOM.match(r): entries.append(e)
                else: loose.append((e, f'{tag} {cls} {day} {clock(start)}: "{subj}" has no room ({r or "none"}), left out'))
        # Not one room on the whole tab: the teachers' hours still count.
        if entries: notes.extend(n for _, n in loose)
        return {'class': cls, 'page': ws.title, 'entries': entries, 'loose': [] if entries and not opts.get('hours') else [e for e, _ in loose if e[5]]}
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


def law_minors(wb):
    """A class tab says only "Minor", with no teacher; each teacher's own tab
    names the minor. (day, start, room) -> [(minor, teacher)], side by side."""
    out = {}
    for ws in wb:
        rows = [[tidy(c.value) for c in r] for r in ws.iter_rows()]
        hdr = next((i for i, r in enumerate(rows) if r[0] == 'Time / Day'), None)
        if hdr is None or rows[hdr + 2][0] != 'Class': continue
        for i in range(hdr + 1, len(rows) - 2):
            m = re.match(r'^(\d+)\.(\d\d) [ap]m to', rows[i][0])
            for j in range(1, 6) if m else ():
                g = re.match(r'^\(Minor\) (.*?) [A-Z]+\d+[A-Z]$', rows[i][j])
                if g: out.setdefault((rows[hdr][j], clock(minutes(m[1], m[2])), rows[i + 2][j]), []).append((g[1], ws.title.strip()))
    return out


def read_law(ws, notes, minors):
    """Law's Master Time Table: a time row, then "Faculty Name", then "Room no."."""
    rows = [[tidy(c.value) for c in r] for r in ws.iter_rows()]
    raw = [[str(c.value or '') for c in r] for r in ws.iter_rows()]
    hdr = next(i for i, r in enumerate(rows) if r[0] == 'Time / Day')
    prog, sem = ws.title.rsplit(' ', 1)
    if prog == 'LLM': cls = f'LLM {sem.capitalize()} Sem II'
    else: cls = f"{ {'BALLB': 'BA LLB', 'BBALLB': 'BBA LLB', 'LLB': 'LLB'}[prog]} Sem {ROMAN.get(int(sem), 'X')}"
    entries = []
    for i in range(hdr + 1, len(rows) - 2):
        m = re.match(r'^(\d+)\.(\d\d) [ap]m to (\d+)\.(\d\d)', rows[i][0])
        if not m or not rows[i + 1][0].startswith('Faculty'): continue
        a, b = minutes(m[1], m[2]), minutes(m[3], m[4])
        for j in range(1, 6):
            subj = tidy(re.sub(r'\(Joint:[^\n]*', '', raw[i][j]))
            if not subj: continue
            who, room = re.sub(r'^(Dr\. )+', 'Dr. ', rows[i + 1][j]), rows[i + 2][j]
            if not room: notes.append(f'law {cls} {rows[hdr][j]} {clock(a)}: "{subj}" has no room, left out'); continue
            if subj == 'Minor' and (opts := minors.get((rows[hdr][j], clock(a), room))):
                subj, who = 'Minor: ' + ' / '.join(o for o, _ in opts), ' / '.join(w for _, w in opts)
            hours = (b - a) / 60
            entries.append([rows[hdr][j], clock(a), int(hours) if hours == int(hours) else hours, subj, room,
                            '' if NOBODY.match(who) else who, False, ''])
    return [{'class': cls, 'page': ws.title, 'entries': entries, 'loose': []}]


def read_sections(ws, label, rooms, also={}):
    """Sunstone's CSE (AI) sheets: no room rows, the class's room in the header
    ("Class : 502 / 503", one per section, in order), and with two sections a
    row for each inside every hour."""
    rows = [[tidy(c.value) for c in r] for r in ws.iter_rows()]
    hdr = next(i for i, r in enumerate(rows) if r[0] == 'Time / Day')
    days = {j: d for j, d in enumerate(rows[hdr]) if d in DAYS}
    top = next(i for i, r in enumerate(rows) if 'Course Name' in r)
    nm, fc = rows[top].index('Course Name'), rows[top].index('Faculty Name')
    who = {key(r[nm]): '' if NOBODY.match(r[fc]) else r[fc] for r in rows[top + 1:] if r[nm]}
    who.update({key(a): who[key(b)] for a, b in also.items()})
    out, at = {s: {} for s in rooms}, None
    for r in rows[hdr + 1:top]:
        m = TIME.match(r[0])
        if m: at = (minutes(m[1], m[2]), minutes(m[3], m[4]))
        sec = next((s for s in rooms if s and f'Section {s}' in r), '' if '' in rooms and m else None)
        if sec is None: continue
        for j, day in days.items():
            text = r[j]
            if not text or SKIP.search(text) or 'CURRICULUM' in text.upper(): continue
            run = out[sec].setdefault(day, [])
            if run and run[-1][2] == text and run[-1][1] == at[0]: run[-1][1] = at[1]
            else: run.append([at[0], at[1], text])
    classes = []
    for s, week in out.items():
        entries = []
        for day, runs in week.items():
            for a, b, text in runs:
                name = tidy(re.sub(r'\s*-?\s*LAB$', ' Lab', re.sub(r'(?<=\w)- ', ' - ', text), flags=re.I))
                entries.append([day, clock(a), (b - a) // 60, name, rooms[s], who.get(key(text), ''), name.endswith(' Lab'), ''])
        classes.append({'class': label + (f' Section {s}' if s else ''), 'page': ws.title, 'entries': entries, 'loose': []})
    return classes


# Workbooks that are not the template: key: (file name pattern, building, reader).
# CSE (AI)'s sheets say Semester I and III in an even term, so they are named by
# year. Which building its 501 to 503 are in is not said either.
OTHERS = {
    'law': (r'^SOL_NewEven', 'ULC 1', lambda wb, notes: [c for ms in [law_minors(wb)] for ws in wb
                                                         if re.match(r'^(BALLB|BBALLB|LLB) \d+$|^LLM ', ws.title)
                                                         for c in read_law(ws, notes, ms)]),
    'sunstone-cseai': (r'^Time table Btech CSEAI', 'Sunstone', lambda wb, notes:
                       read_sections(wb['Sheet1'], 'Sunstone B.Tech CSE (AI) 1st Year', {'A': '502', 'B': '503'})
                       + read_sections(wb['SEM III'], 'Sunstone B.Tech CSE (AI) 2nd Year', {'': '501'},
                                       {'Web Development - III': 'Web Development - IIII', 'Web Development - III - LAB': 'Web Development - IIIILAB'})),
}


def read_weeks(ws, label, notes):
    """NxtWave's sheet: the template's grid once per week of the term, each day
    headed by its date, no two weeks alike. That is a calendar (see build.php),
    not a weekly grid. It names no room and only posts ("LECTURER-DSA-1") for
    teachers, so each section is drawn under its own name and nobody is credited."""
    rows = [[tidy(c.value) for c in r] for r in ws.iter_rows()]
    names = course_list(rows)[0]
    sessions, subjects, dates, cells, on = [], [], {}, {}, {}
    for i, r in enumerate(rows):
        if r[0] == 'Course Code': break
        if r[0] == 'Time / Day':
            on = {j: datetime.datetime.strptime(m[1], '%d/%m/%Y').date() for j, v in enumerate(r) if (m := re.search(r'(\d\d/\d\d/\d{4})$', v))}
            on = {j: d.isoformat() for j, d in on.items() if d.weekday() < 5}
        m = TIME.match(r[0])
        if not m: continue
        a, b = minutes(m[1], m[2]), minutes(m[3], m[4])
        for j, date in on.items():
            g = re.match(r'^(\w+)( Practice| Test)? \([\w-]+\)$', r[j])
            if not g:
                if r[j] and not SKIP.search(r[j]): notes.append(f'nxtwave {label} {date}: "{r[j]}" not read')
                continue
            what = [names[key(g[1])][0] + (f' ({g[2].strip()})' if g[2] else ''), '']
            at = [clock(a), 1, b - a]
            if at not in sessions: sessions.append(at)
            if what not in subjects: subjects.append(what)
            dates.setdefault(date, {})[sessions.index(at)] = subjects.index(what)
    div = ws.title.split()[-1]
    return {'class': f'NxtWave B.Tech CSE (DS) {label} {div}', 'page': ws.title, 'rooms': [f'{label} {div} (no room given)'],
            'sessions': sessions, 'subjects': subjects, 'cells': cells,
            'dates': {d: [k.get(n, -1) for n in range(len(sessions))] for d, k in sorted(dates.items())}}


OTHERS.update({f'nxtwave-{n}': (rf'^BTech_Sem{n}_Timetable', 'NxtWave', lambda wb, notes, n=n:
                                [read_weeks(ws, f'Sem {roman(n)}', notes) for ws in wb if ws.title.startswith('BTech ')]) for n in (2, 4)})


def join(runs):
    """[start, end, *what] in time order, the same thing hour after hour made one."""
    out = []
    for r in sorted(runs, key=lambda r: r[0]):
        last = next((o for o in reversed(out) if o[2:] == r[2:] and o[1] == r[0]), None)
        if last: last[1] = r[1]
        else: out.append(list(r))
    return out


def entry(day, a, b, name, room, who, note=''):
    hours = round((b - a) / 60, 2)
    return [day, clock(a), int(hours) if hours == int(hours) else hours, name, room, who, name.endswith(' Lab'), note]


def grid(ws):
    """A template tab read plainly: day columns, and each time row with its room row."""
    rows = [[re.sub(r'^(\d+)\.0$', r'\1', tidy(c.value)) for c in r] for r in ws.iter_rows()]
    hdr = next(i for i, r in enumerate(rows) if r[0] == 'Time / Day')
    days = {j: d for j, d in enumerate(rows[hdr]) if d in DAYS}
    times = [(minutes(m[1], m[2].zfill(2)), minutes(m[3], m[4]), i) for i in range(hdr + 1, len(rows))
             if (m := re.match(r'^(\d+)[.:](\d\d)\s*to\s*(\d+)[.:](\d\d)$', rows[i][0]))]
    return rows, days, times


def read_newton(ws, notes):
    """Newton: batches side by side in a cell, each with its initials, its batch and
    sometimes its clock ("DSA Lab (AS, AY) [Infinity] 11:00-13:00"), over a room each
    ("303 / 304"). Repeated in every hour it covers. "[All divisions]" is one class
    written on every division's tab; the build joins those."""
    rows, days, times = grid(ws)
    head = next(i for i, r in enumerate(rows) if r[0] == 'Course Code')
    courses, people = {}, {}
    for r in rows[head + 1:]:
        if r[0].startswith('Prepared'): break
        if not r[1]: continue
        who = [x.strip() for x in r[4].split(',')]
        courses[r[1]] = (r[2] + (' Lab' if r[1].endswith('Lab') else ''), ' / '.join(who))
        people.update(zip([x.strip() for x in r[6].split(',')], who))
    part = re.compile(r'((?:[A-Z][\w/]*[ /]?)+?\d?(?: ?\(Quant\))? (?:Lec|Lab)|TE)\b\s*(?:\(([^)]*)\))?\s*(?:\[([^\]]*)\])?\s*(?:(\d\d):(\d\d)-(\d\d):(\d\d))?')
    entries = []
    for j, day in days.items():
        runs, before = [], {}
        for a, b, i in times:
            text = rows[i][j]
            if not text or SKIP.search(text): continue
            got = [m for m in part.finditer(text)]
            if tidy(part.sub('', text)) or not got: notes.append(f'newton {ws.title} {day} {clock(a)}: "{text}" not read'); continue
            rooms = [x.strip() for x in rows[i + 1][j].split('/') if x.strip()]
            for n, m in enumerate(got):
                name, who = courses.get(m[1].strip()) or next((v for k, v in courses.items() if key(k) == key(m[1])), (m[1], ''))
                who = ' / '.join(people[x.strip()] for x in m[2].split(',') if x.strip() in people) if m[2] else who
                room = rooms[n] if len(rooms) == len(got) else before.get((m[1], m[3]), rooms[0] if len(rooms) == 1 else '')
                before[(m[1], m[3])] = room
                said = tuple(int(x) for x in m.groups()[3:]) if m[4] else None
                runs.append([a, b, name, room, who, '' if (m[3] or '') == 'All divisions' else m[3] or '',
                             (said[0] * 60 + said[1], said[2] * 60 + said[3]) if said else None])
        runs = join(runs)
        for r in runs:
            a, b, name, room, who, batch, said = r
            if said and said != (a, b):
                # The clock in the cell only trims the hours it is drawn in: where it
                # runs past them, another class is in that room then.
                inside = a <= said[0] and said[1] <= b
                notes.append(f'newton {ws.title} {day} {clock(a)} to {clock(b)}: {name} says {clock(said[0])} to {clock(said[1])}, ' + ('used' if inside else 'grid kept'))
                if inside: a, b = said
            if not room: notes.append(f'newton {ws.title} {day} {clock(a)}: {name} has no room, left out'); continue
            entries.append(entry(day, a, b, name, room, who, batch))
    sem, div = re.match(r'^Sem (\d)-(\w)$', ws.title).groups()
    return {'class': f'Newton B.Tech CSE (AI&ML) Sem {roman(sem)} Div {div}', 'page': ws.title, 'entries': entries, 'loose': []}


VELOCES = {'SEM_II': 'Sem II', 'SEM_4_CFI': 'CFIS Sem IV', 'SEM_4_VAR': 'VAR Sem IV', 'SEM_6_CFI': 'CFIS Sem VI', 'SEM_6_VAR': 'VAR Sem VI'}


def read_veloces(wb, notes):
    """Veloces: 50 minute periods, the room at the end of the cell ("[C.R-1]",
    "Computer Lab"), and a course list with no initials that spells its own
    courses another way. Saturday is not drawn, like everyone's."""
    out = []
    for ws in wb:
        if tidy(ws.title) not in VELOCES: continue
        rows, days, times = grid(ws)
        top = next(i for i, r in enumerate(rows) if 'Course Name' in r)
        spell = lambda s: tidy(re.sub(r'(?<=[a-z])Lab$', ' Lab', s).replace('Developmemnt', 'Development').replace('Interatcion', 'Interaction')
                               .replace('Introdcution', 'Introduction').replace('Enterprice', 'Enterprise').replace('Technonogy', 'Technology').replace('AR app development', 'AR App Development'))
        who = {spell(r[1]): '' if NOBODY.match(re.sub(r'\s*-\s*', ' ', r[3])) else r[3] for r in rows[top + 1:] if r[1] and r[3] and not r[3].startswith('Name')}
        def teacher(subj):
            same = {key(k): v for k, v in who.items() if k.endswith('Lab') == subj.endswith('Lab')}
            hit = difflib.get_close_matches(key(subj), same, 1, .6) or difflib.get_close_matches(key(subj), other := {key(k): v for k, v in who.items()}, 1, .6)
            if not hit: notes.append(f'veloces {ws.title}: "{subj}" is not in the course list')
            return (same | {k: v for k, v in ((key(k), v) for k, v in who.items()) if k not in same}).get(hit[0], '') if hit else ''
        entries, loose = [], []
        for j, day in days.items():
            runs = []
            for a, b, i in times:
                text = rows[i][j]
                if not text or SKIP.search(text) or 'Activities' in text: continue
                m = re.match(r'^(.*?)\s*\[?(C\.R-\d|Comp(?:uter)? Lab|AR/VR Lab)\]?$', text)
                subj = spell(m[1] if m else text)
                runs.append([a, b, subj, (m[2].replace('Comp Lab', 'Computer Lab') if m else '')])
            for a, b, subj, room in join(runs):
                e = entry(day, a, b, subj, room, teacher(subj))
                if room: entries.append(e)
                elif e[5]: loose.append(e)
        out.append({'class': 'Veloces B.Tech CSE ' + VELOCES[tidy(ws.title)], 'page': ws.title, 'entries': entries, 'loose': loose})
    # VAR and CFIS sit some classes together, and one tab may not have the teacher yet.
    named = {(e[0], e[1], e[3], e[4]): e[5] for c in out for e in c['entries'] if e[5]}
    for c in out:
        for e in c['entries']: e[5] = e[5] or named.get((e[0], e[1], e[3], e[4]), '')
    return out


# The School of Design's sheets: a semester calendar per class, one subject a day.
DESIGN = [(r'^2026-2027_Even Sem Timetable_UX', 'UI/UX Design'), (r'^[BM]\.Des Transportation Design_Even', 'Transportation Design'),
          (r'^FD Even Sem', 'Fashion Design'), (r'^PD Timetable Even', 'Product Design'), (r'^VCD_ALL', 'Visual Communication Design'),
          (r'^PGDM_Even', 'PGDM'), (r'^ID 2nd Sem', 'Interior Design 2'), (r'^ID 4th S', 'Interior Design 4')]
# Interior Design keeps one sheet a semester. Its Sem IV names no room, so its own
# classes go to its studio; Sem II writes rooms 002 and 003 as "2" and "3".
OWN_STUDIO = {'Interior Design': 'Interior Design Studio'}
# Days the class is not in a room: holidays, events, exams, visits, internships.
AWAY = re.compile(r'commencement|convocation|covocation|republic|jayanti|fitr|^holi$|gudi padwa|end term|summer|sumbit|intern|'
                  r'^iv$|review|fashion week|^lfw$|showcase|nocc', re.I)
# Taught to every course at once, in a room the class's own week may not mean.
TOGETHER = re.compile(r'IDS|Minor|Modern Art|Circular|Open elective|Future Tech', re.I)
NO_LEAD = re.compile(r'faculty|faculties|coordinators|^tbd$|^sol$|^vf$', re.I)


def design_rooms(text):
    """"108203" is 108 and 203; "OO5" is 005; VCD's own classroom is 301."""
    text = re.sub(r'\.0$', '', text).replace('O', '0').replace('o', '0') if re.match(r'^[Oo]{2}\d$', text) else re.sub(r'\.0$', '', text)
    text = {'VC Classroom': '301', '107': '107 (Cintiq Lab)'}.get(text, text)
    if re.fullmatch(r'\d(, ?\d+)*', text): return tuple(n.zfill(3) for n in re.findall(r'\d+', text))
    if re.fullmatch(r'[\d, ]+', text): return tuple(re.findall(r'\d{3}', text))
    return (text,) if text else ()


def read_design(ws, prog, names, notes):
    """The sheet gives a teacher and a room per week, and a week can change
    subject on any day: the week's own are taken when it has one subject, else
    each subject's from the course list and its other weeks. A calendar keeps one
    set of rooms, so a class that moves comes out as one calendar per room."""
    prog = re.sub(r' \d$', '', prog)
    G = lambda r, c: tidy(ws.cell(r, c).value)
    under = {}
    for m in ws.merged_cells.ranges:
        for r in range(m.min_row + 1, m.max_row + 1): under[(r, m.min_col)] = m.min_row
    top = next(r for r in range(1, ws.max_row + 1) if G(r, 2) == 'Course' or G(r, 1) == 'Course')
    cc = 2 if G(top, 2) == 'Course' else 1
    lead_c = next(c for c in range(1, ws.max_column + 1) if G(top, c) == 'Course Lead')
    team_c = next(c for c in range(1, ws.max_column + 1) if G(top, c) == 'Course Team')

    def people(text):
        out = []
        for w in re.split(r'\s*[/,]\s*', re.sub(r'\([^)]*\)', '', text)):
            w = tidy(w)
            if w and not NO_LEAD.search(w): out.append(names.get(w, w))
        return ' / '.join(dict.fromkeys(out))

    courses = []   # (name, short form, lead)
    for r in range(top + 1, ws.max_row + 1):
        name = re.sub(r'^[A-Z]{1,3}\d{3,4}[A-Z]?\s*-\s*', '', G(r, cc))
        if name.startswith('Prepared'): break
        if not name: continue
        short = re.search(r'\(([A-Z0-9][A-Z0-9-]*I*)\)$|\s(PDP)$', name)
        courses.append((tidy(re.sub(r'\s*\([A-Z0-9][A-Z0-9-]*I*\)$|\s*PDP$|\(common for all\)', '', name, flags=re.I)),
                        (short[1] or short[2]) if short else '', people(G(r, lead_c)) or people(G(r, team_c))))
    norm = lambda s: re.sub(r'[^a-z0-9]', '', s.lower().replace('&', 'and').replace('colour', 'color').replace('emerging tech', 'emerging technology')
                            .replace('emerging technologynology', 'emerging technology').replace('intro to', 'introduction to').replace('technologies', 'technology').replace('rights', 'right'))

    def course(text):
        text = re.sub(r'^[A-Z]{1,2}\d{3,4}[A-Z]?\s+|\s*\(common for all\)|,\s*\([A-Z]{2}\)$', '', text)
        hit = next((c for c in courses if c[1] and c[1] == text), None)
        if not hit and re.match(r'^(IDS-\d|Minor Subject)', text): hit = next((c for c in courses if re.match(r'^(IDS|Minor Subject)', c[0])), None)
        if not hit:
            n = norm(text)
            hit = next((c for c in courses if n in norm(c[0]) or norm(c[0]) in n), None) \
                or next((c for k in difflib.get_close_matches(n, [norm(c[0]) for c in courses], 1, .7) for c in courses if norm(c[0]) == k), None)
        if text in ('Portfolio', 'Minor Subject', 'Open elective') or not hit: name = text
        elif re.match(r'^(IDS|CMF)', hit[0]): name = 'IDS / CMF' + (' / EBD' if 'EBD' in hit[0] else '') + ' (Minor)'
        else: name = hit[0]
        if name.startswith('Intellectual Property Right'): return 'Intellectual Property Rights', names.get('IPR', '')
        return name[:1].upper() + name[1:], hit[2] if hit else ''

    weeks = []     # (the Monday, {(day, session): subject}, teacher, [morning room, afternoon room if another])
    for r in range(8, top):
        if G(r, 4) != 'Mor.' or not re.match(r'^\d+(\.0)?$', G(r, 2)): continue
        monday = datetime.date(2027, 1, 4) + datetime.timedelta(7 * (int(float(G(r, 2))) - 1))
        if monday > datetime.date(2027, 5, 3): break
        if G(r, 5) and int(float(G(r, 5))) != monday.day: notes.append(f'design {ws.title}: week {G(r, 2)} says the {G(r, 5)}, not the {monday.day}')
        cells = {}
        for d in range(5):
            m = G(r, 6 + 2 * d)
            a = m if under.get((r + 1, 6 + 2 * d)) == r else G(r + 1, 6 + 2 * d)
            for n, text in enumerate((m, a)):
                if AWAY.search(text) and 'exam' in text.lower(): d = 9
                if text and not AWAY.search(text) and monday + datetime.timedelta(d) < datetime.date(2027, 5, 4): cells[(d, n)] = text
        rooms = [G(r, 18), '' if (r + 1, 18) in under else G(r + 1, 18)]
        weeks.append((monday, cells, people(G(r, 17)), rooms))
    # Where a subject usually is: from the weeks with nothing else in them.
    usual, by = {}, {}
    for _, cells, who, rooms in weeks:
        for n in (0, 1):
            seen = {course(t)[0] for (d, m), t in cells.items() if m == n and not t.startswith('Intellectual')}
            if len(seen) != 1: continue
            if design_rooms(rooms[n]): usual.setdefault(*seen, []).append(design_rooms(rooms[n]))
            if who and not n and seen == {course(t)[0] for t in cells.values()}: by.setdefault(*seen, []).append(who)
    usual = {k: max(v, key=v.count) for k, v in usual.items()}
    by = {k: max(v, key=v.count) for k, v in by.items()}

    level = 'M.Des' if re.match(r'^M', ws.title) else 'B.Des'
    sem = re.search(r'(\d)', ws.title)[1]
    label = 'PGDM (Design) Sem II' if prog == 'PGDM' else f'{level} {prog} Sem {roman(sem)}'
    cals, lost = {}, {}
    for monday, cells, who, rooms in weeks:
        mor = {course(t)[0] for (d, n), t in cells.items() if n == 0 and not t.startswith('Intellectual')}
        for (d, n), text in cells.items():
            name, lead = course(text)
            alone = mor == {name}
            only = {course(t)[0] for t in cells.values() if not t.startswith('Intellectual')} == {name}
            # Shared week, nothing else to go by: whoever is not there for its other subjects.
            others = ' / '.join(by.get(m, '') for m in mor - {name}).split(' / ')
            left = ' / '.join(w for w in who.split(' / ') if w not in others) or who
            fac = who if only and who else by.get(name) or lead or (left if name in mor else '')
            here = design_rooms(rooms[n]) if rooms[n] and n else design_rooms(rooms[0])
            if prog in OWN_STUDIO:
                # Its room column follows the class, week by week: two rooms are the week's two subjects in order.
                order = list(dict.fromkeys(course(cells[k])[0] for k in sorted(cells)))
                two = design_rooms(rooms[0])
                if len(two) > 1 and len(two) == len(order): here = (two[order.index(name)],)
                here = here or (() if TOGETHER.match(name) else (OWN_STUDIO[prog],))
            elif name != 'Intellectual Property Rights' and (not alone or not here): here = usual.get(name) or (() if TOGETHER.match(name) else here)
            if not here: lost[name] = lost.get(name, 0) + 1; continue
            c = cals.setdefault(here, {'class': label, 'page': ws.title, 'rooms': list(here), 'sessions': [['9.30', 3], ['1.00', 3]],
                                       'subjects': [], 'dates': {}, 'cells': {}})
            if [name, fac] not in c['subjects']: c['subjects'].append([name, fac])
            c['dates'].setdefault((monday + datetime.timedelta(d)).isoformat(), [-1, -1])[n] = c['subjects'].index([name, fac])
    for name, n in lost.items(): notes.append(f'design {label}: {name} has no room on this sheet ({n} half days), left out')
    return list(cals.values())


def design_names(wb):
    path = os.path.join(sys.argv[2], '..', 'design-names.json')
    return json.load(open(path, encoding='utf-8')) if os.path.exists(path) else {}


OTHERS.update({
    'newton': (r'^Time Table Even Term .*\(NST\)', 'Newton', lambda wb, notes: [read_newton(ws, notes) for ws in wb]),
    'veloces': (r'^Time table format_SEM_II', 'Veloces', read_veloces),
    **{'design-' + re.sub(r'\W+', '-', prog.lower() + ('-mdes' if level == 'M' else '')): (
        pat.replace('[BM]', level), 'School of Design',
        lambda wb, notes, prog=prog: [c for ws in wb if re.search(r'sem', ws.title, re.I) and G4(ws) for c in read_design(ws, prog, design_names(wb), notes)])
       for pat, prog in DESIGN for level in ('BM' if '[BM]' in pat else 'B')},
})


def G4(ws):
    return any(tidy(ws.cell(r, 4).value) == 'Mor.' for r in range(8, 13))


def main(src, out):
    os.makedirs(out, exist_ok=True)
    notes, extra = [], {}
    # Full names for the ones the sheets shorten or misspell, {"typed": "kept"}.
    # Faculty names, so kept with the data.
    fixes = os.path.join(out, '..', 'name-fixes.json')
    fixes = json.load(open(fixes, encoding='utf-8')) if os.path.exists(fixes) else {}
    fix = lambda fac: ' / '.join(fixes.get(f, f) for f in fac.split(' / '))
    for root, _, files in os.walk(src):
        for f in sorted(files):
            conf = next(((k, *v[1:]) for k, v in FILES.items() if re.search(v[0], f)), None)
            other = next(((k, *v[1:]) for k, v in OTHERS.items() if re.search(v[0], f)), None)
            if not conf and not other: continue
            wb = openpyxl.load_workbook(os.path.join(root, f), data_only=True)
            if other:
                classes, conf = other[2](wb, notes), other
            elif len(conf) > 5:
                tabs = [ws for ws in wb.worksheets if re.fullmatch(conf[5]['tabs'], tidy(ws.title))]
                books = [[[tidy(c.value) for c in r] for r in ws.iter_rows()] for ws in tabs]
                spell = {} if 'by' in conf[5] else one_spelling(books)  # those sheets reuse one address for several people
                # Initials a tab uses but does not list, if the other tabs agree on them.
                ways = {}
                for rows in books:
                    for i, w in lists_for(rows, spell, {})[1].items(): ways.setdefault(i, set()).add(w)
                everyone = {i: next(iter(w)) for i, w in ways.items() if len(w) == 1}
                classes = [read_tab(ws, conf, notes, conf[0], spell, everyone) for ws in tabs]
            else:
                classes = [c for ws in wb.worksheets if ws.title not in ('Example', 'How to fill')
                           for c in [read_tab(ws, conf, notes, conf[0])] if c and c['entries']]
            if conf[0] == 'sola': once_only(classes, notes)
            calendars = [c for c in classes if 'dates' in c]
            classes = [c for c in classes if 'dates' not in c]
            opts = conf[5] if len(conf) > 5 else {}
            for c in classes:
                for e in c['entries'] + c.get('loose', []): e[5] = fix(e[5])
            # A tab two classes share.
            classes = [{**c, 'class': one_of, 'loose': c.get('loose', []) if n == 0 else []}
                       for c in classes for n, one_of in enumerate(c['class'].split('; '))]
            for c in classes:
                for day, start, hours, name, _, fac, lab, _ in c.pop('loose', []):
                    a = minutes(*start.split('.'))
                    slot = f"{start} to {clock(a + (60 if hours == int(hours) else round(hours * 60)))}"
                    slots = extra.setdefault((fac, name, opts['shared'](name, c['class']) if 'shared' in opts else c['class']), [])
                    s = [day, slot, max(1, int(hours)) if hours == int(hours) else 1, lab]
                    if s not in slots: slots.append(s)
            roomless = [c['class'] for c in classes if not c['entries']]
            classes = [c for c in classes if c['entries']]
            if roomless: print(f'{conf[0]}: no room for any period, workload only: {", ".join(roomless)}')
            if not classes and not calendars: continue
            doc = {'source': f, 'building': conf[1],
                   'note': 'Read by script (tools/timetable/convert-template.py) from the school\'s F-017 workbook. '
                           'Each entry: [day, start, hours, subject, room, faculty, lab, note].',
                   'faculty': {}, 'subjects': {}, 'classes': classes} | ({'calendars': calendars} if calendars else {})
            with open(os.path.join(out, conf[0] + '.json'), 'w', encoding='utf-8') as fh:
                json.dump(doc, fh, ensure_ascii=False, indent=1)
            if calendars: print(f'{conf[0]}: {len(calendars)} calendars, {sum(len(c["dates"]) for c in calendars)} class days  <- {f}')
            else: print(f'{conf[0]}: {len(classes)} classes, {sum(len(c["entries"]) for c in classes)} periods  <- {f}')
    with open(os.path.join(out, 'workload-extra.json'), 'w', encoding='utf-8') as fh:
        json.dump({'note': 'Classes whose sheet names no room for any period, by convert-template.py: teachers\' hours only.',
                   'extra': [{'names': f.split(' / '), 'what': n, 'class': c, 'slots': s} for (f, n, c), s in extra.items()]},
                  fh, ensure_ascii=False, indent=1)
    print(f'workload only: {sum(map(len, extra.values()))} periods')
    print(f'\nLeft out ({len(notes)}):')
    for n in notes: print('  ' + n)


def once_only(classes, notes):
    """Liberal Arts' minors and internships are one block shared by several
    classes, written on each class's tab with that class's own room. The
    teacher is in one place: the first tab's room keeps the name."""
    at = {}
    for c in classes:
        for e in c['entries']:
            stay = []
            for f in filter(None, e[5].split(' / ')):
                if at.setdefault((e[0], e[1], f), e[4]) == e[4]: stay.append(f)
                else: notes.append(f'sola {c["class"]} {e[0]} {e[1]}: {e[3]} shares its teacher with room {at[(e[0], e[1], f)]}, named there only')
            e[5] = ' / '.join(stay)


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
