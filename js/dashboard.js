(function () {
  var state = { school: null, year: null, branch: null, division: null };
  var modal = document.getElementById('division-modal');
  var breadcrumb = document.getElementById('breadcrumb');

  // Every other string built into innerHTML here comes from structure.php and
  // is ours. Faculty names are typed by a human into a public Google Form, so
  // they are the one untrusted value on the page and get escaped on the way in.
  function esc(s) {
    return String(s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  // 'school', or 'partner' on the Knowledge Partner view, which is this same
  // page drawn over the partner tree (see index.php).
  var noun = (window.DASHBOARD_VIEW || {}).noun || 'school';

  // The theme toggle lives in js/theme.js, shared with the faculty pages.

  // On a phone the range dock pinned a quarter of the viewport. The date inputs
  // are the part nobody reaches for there, so they fold away behind this and
  // the preset chips — which are what a phone actually uses — stay put.
  var rangeMore = document.getElementById('range-more');
  if (rangeMore) {
    rangeMore.addEventListener('click', function () {
      var bar = document.getElementById('range-form');
      var open = bar.classList.toggle('is-open');
      rangeMore.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) document.getElementById('range-from').focus();
      else rangeMore.focus();
    });
  }

  // The range dock pins just below the sticky header, whose height depends on
  // whether its controls wrap to a second row. Measured, not assumed.
  var header = document.querySelector('.app-header');
  if (header && window.ResizeObserver) {
    new ResizeObserver(function () {
      document.documentElement.style.setProperty('--header-h', header.offsetHeight + 'px');
    }).observe(header);
  }

  // Mirrors att_class() in index.php and --att-* in dashboard.css.
  function attClass(pct) {
    if (pct >= 75) return 'att-good';
    if (pct >= 70) return 'att-warn';
    return 'att-low';
  }

  function pct(present, strength) {
    return strength ? Math.round((present / strength) * 100) : 0;
  }

  // Whether any class under a node of the tree (a year's branch map, or a
  // branch's division list) reported in the range.
  function hasReport(node) {
    if (Array.isArray(node)) return node.some(function (d) { return d.reported; });
    return Object.keys(node || {}).some(function (k) { return hasReport(node[k]); });
  }

  // Totals for whatever the user currently has selected. state.branch is '' for
  // a branchless school (a real key in the tree) and null when no branch is
  // selected — the two must not be conflated or a branchless school would sum
  // to nothing.
  function scopeTotals() {
    var data = window.ATTENDANCE_DATA;
    var present = 0, classes = 0, reported = 0, strengthReported = 0;
    var enrolled = 0, enrolledClasses = 0;

    var schools = state.school ? [state.school] : Object.keys(data);

    schools.forEach(function (s) {
      var yearMap = data[s] || {};
      var years = state.year ? [state.year] : Object.keys(yearMap);

      years.forEach(function (y) {
        var branchMap = yearMap[y] || {};
        var branches = state.branch !== null ? [state.branch] : Object.keys(branchMap);

        branches.forEach(function (b) {
          var divisions = branchMap[b] || [];
          divisions.forEach(function (d) {
            if (state.division !== null && d.division !== state.division) return;
            present += d.present;
            classes++;
            // Mirrors attendance_totals() in includes/attendance.php: the
            // percentage divides by the classes that actually reported, or a
            // morning with six forms in reads as an empty university.
            if (d.reported) { reported++; strengthReported += d.strength; }
            // Mirrors the enrolled total in attendance_totals(): invented
            // strengths never count as students.
            if (!d.estimated) { enrolled += d.strength; enrolledClasses++; }
          });
        });
      });
    });

    return {
      present: present, strengthReported: strengthReported,
      classes: classes, reported: reported,
      enrolled: enrolled, enrolledClasses: enrolledClasses
    };
  }

  // The stat row is server-rendered for the whole university, then rescoped
  // here on every selection change — otherwise drilling into one branch still
  // reads as 5190 students, which is the wrong number for what's on screen.
  function updateStats() {
    var t = scopeTotals();
    var p = pct(t.present, t.strengthReported);

    document.getElementById('stat-present').textContent = t.present;
    document.getElementById('stat-strength').textContent = t.strengthReported;
    document.getElementById('stat-reported').textContent = t.reported;
    document.getElementById('stat-classes').textContent = t.classes;

    // "0/0 --" read as a broken counter; with nothing in, say so in words.
    document.getElementById('stat-count').hidden = !t.reported;
    var pctEl = document.getElementById('stat-pct');
    pctEl.textContent = t.reported ? p + '%' : 'No reports yet';
    pctEl.className = t.reported ? 'att-pct ' + attClass(p) : 'range-summary-empty';

    document.getElementById('stat-enrolled-count').textContent = t.enrolled;
    document.getElementById('stat-enrolled-classes').textContent = t.enrolledClasses;
    document.getElementById('stat-enrolled-of').textContent = t.classes;
    document.getElementById('stat-enrolled-figure').hidden = !t.enrolledClasses;
    document.getElementById('stat-enrolled-cover').hidden = !t.enrolledClasses || t.enrolledClasses === t.classes;
    document.getElementById('stat-enrolled-none').hidden = !!t.enrolledClasses;

    var parts = [];
    // "School of " on the front of a four-part path is what pushed the
    // division off the end of the card; the crumb trail spells it out anyway.
    if (state.school) parts.push(window.SCHOOLS[state.school].name.replace(/^School of /, ''));
    // In the order the drill-down walks it: "Management · BBA · 2nd Year".
    (programFirstSchool(state.school) ? [state.branch, state.year] : [state.year, state.branch])
      .forEach(function (p) { if (p) parts.push(p); });
    if (state.division) parts.push(divisionLabel(state.division));
    // Drilled in, the path is the useful label; the range stays visible in the
    // date bar. At root there is no path, so the range takes its place.
    document.getElementById('stat-scope').textContent = parts.length
      ? parts.join(' \u00b7 ')
      : 'Present \u00b7 ' + window.ATTENDANCE_RANGE.label;

    // Both Chrome's "Save as PDF" and the Windows print driver take the
    // suggested filename from the document title, so the export names itself
    // after the breadcrumb and the range instead of "index".
    document.title = 'ADYPU Attendance - ' +
      (parts.length ? parts.join(' ') : 'All ' + noun + 's') +
      ' - ' + window.ATTENDANCE_RANGE.label;

    window.Charts.render(state, t);
  }

  function crumbSep() {
    return '<svg class="crumb-sep"><use href="#icon-chevron"/></svg>';
  }

  function renderBreadcrumb() {
    var crumbs = [{ key: 'schools', label: noun === 'partner' ? 'Knowledge Partners' : 'Schools' }];
    if (state.school) {
      crumbs.push({ key: 'school', label: window.SCHOOLS[state.school].name });
    }
    var yearCrumb = state.year ? { key: 'year', label: state.year } : null;
    // A flat year has no branch step to go back to, so its branch rides on the
    // division's crumb instead ("Core · Division B").
    var flat = state.year && flatYear(state.school, state.year);
    var branchCrumb = state.branch && !flat ? { key: 'branch', label: state.branch } : null;
    (programFirstSchool(state.school) ? [branchCrumb, yearCrumb] : [yearCrumb, branchCrumb])
      .forEach(function (c) { if (c) crumbs.push(c); });
    if (state.division) {
      crumbs.push({ key: 'division', label: (flat && state.branch ? esc(state.branch) + ' · ' : '') + divisionLabel(state.division) });
    }
    breadcrumb.innerHTML = crumbs.map(function (crumb, index) {
      var current = index === crumbs.length - 1;
      var item = current
        ? '<span class="crumb crumb-current" aria-current="page">' + crumb.label + '</span>'
        : '<button class="crumb crumb-button" type="button" data-crumb="' + crumb.key + '">' + crumb.label + '</button>';
      return (index ? crumbSep() : '') + item;
    }).join('');
    // Only earns its place once you've drilled past the school grid.
    breadcrumb.hidden = !state.school;
    updateStats();
  }

  // Populates the Branches section for a chosen school+year. Schools with no
  // confirmed branch data use the single branch key '' — for those, skip the
  // branch step entirely and go straight to that key's divisions, same as
  // before branches existed.
  function updateBranches(schoolId, year, selectedBranch, selectedDivision) {
    var branches = Object.keys(window.ATTENDANCE_DATA[schoolId][year] || {});
    var section = document.getElementById('branches-section');
    var grid = document.getElementById('branches-grid');
    var hasRealBranches = !(branches.length === 1 && branches[0] === '');

    // A flat year (Engineering 1st Year) skips its branch step too, but keeps
    // every branch: all its divisions at once, each tagged with its group.
    if (flatYear(schoolId, year)) {
      section.hidden = true;
      grid.innerHTML = '';
      state.branch = null;
      renderDivisions(schoolId, year, null, selectedDivision, selectedBranch);
      return;
    }

    if (!hasRealBranches) {
      section.hidden = true;
      grid.innerHTML = '';
      state.branch = '';
      renderDivisions(schoolId, year, '', selectedDivision);
      return;
    }

    state.branch = branches.indexOf(selectedBranch) !== -1 ? selectedBranch : null;
    grid.innerHTML = '';
    branches.forEach(function (branch) {
      var tile = document.createElement('button');
      tile.type = 'button';
      tile.className = 'tile branch-tile';
      tile.textContent = branch;
      tile.addEventListener('click', function () {
        state.branch = branch;
        grid.querySelectorAll('.branch-tile').forEach(function (t) { t.classList.remove('active'); });
        tile.classList.add('active');
        renderDivisions(schoolId, year, branch, null);
      });
      if (branch === state.branch) tile.classList.add('active');
      grid.appendChild(tile);
    });

    document.getElementById('branches-meta').textContent = branches.length + ' ' + (noun === 'partner' ? 'program' : 'branch') + (branches.length === 1 ? '' : noun === 'partner' ? 's' : 'es');
    section.hidden = false;
    if (state.branch !== null) {
      renderDivisions(schoolId, year, state.branch, selectedDivision);
    } else {
      hideDivisions();
      renderBreadcrumb();
    }
  }

  function hideDivisions() {
    state.division = null;
    document.getElementById('divisions-section').hidden = true;
    document.getElementById('divisions-grid').innerHTML = '';
  }

  // The leaf of the drill-down. Selecting one narrows the summary card, the
  // breadcrumb and every chart to that single class, which is what the date
  // range makes worth doing: one division's week, on its own.
  //
  // branch null is a flat year: every branch's divisions in one grid, each
  // tile carrying its branch, since Core B and Biomedical B are both "B".
  // Picking one fixes state.branch to its own; unpicking frees it again.
  function renderDivisions(schoolId, year, branch, selectedDivision, selectedBranch) {
    var yearNode = window.ATTENDANCE_DATA[schoolId][year] || {};
    var flat = branch === null;
    var divisions = [];
    (flat ? Object.keys(yearNode) : [branch]).forEach(function (b) {
      (yearNode[b] || []).forEach(function (d) { divisions.push({ branch: b, d: d }); });
    });
    var section = document.getElementById('divisions-section');
    var grid = document.getElementById('divisions-grid');

    state.division = null;
    grid.innerHTML = '';
    divisions.forEach(function (item) {
      var d = item.d;
      var divPct = pct(d.present, d.strength);
      var tile = document.createElement('button');
      tile.type = 'button';
      tile.className = 'tile division-tile';
      tile.dataset.division = d.division;
      tile.dataset.branch = item.branch;
      tile.innerHTML =
        '<span class="tile-label">' + divisionLabel(d.division) + '</span>' +
        (flat ? '<span class="tile-tag">' + esc(item.branch) + '</span>' : '') +
        (d.reported
          ? '<span class="tile-stat">' + d.present + '<span class="tile-stat-sep">/</span>' +
            d.strength + ' \u00b7 <span class="att-pct ' + attClass(divPct) + '">' + divPct + '%</span></span>' +
            '<span class="division-bar"><span class="division-bar-fill ' + attClass(divPct) +
              '" style="width:' + divPct + '%"></span></span>'
          : d.estimated
            ? '<span class="tile-stat tile-unreported">Not reported</span>' +
              '<span class="division-bar"><span class="division-bar-fill" style="width:0"></span></span>'
            : '<span class="tile-stat tile-unreported">' + d.strength + ' students</span>' +
              '<span class="division-bar"><span class="division-bar-fill" style="width:0"></span></span>' +
              '<span class="tile-meta">Not reported</span>');
      tile.addEventListener('click', function () {
        // By the tile, not by the division name: in a flat year two tiles can
        // share a letter.
        var selecting = !tile.classList.contains('active');
        state.division = selecting ? d.division : null;
        if (flat) state.branch = selecting ? item.branch : null;
        grid.querySelectorAll('.division-tile').forEach(function (t) { t.classList.remove('active'); });
        if (selecting) tile.classList.add('active');
        renderBreadcrumb();
        // The same breakdown the summary card opens: picking a division is
        // exactly when you want its branch's numbers side by side.
        if (selecting) openDivisionModal();
      });
      grid.appendChild(tile);
    });

    if (divisions.length && selectedDivision) {
      var match = Array.prototype.filter.call(grid.children, function (t) {
        return t.dataset.division === selectedDivision &&
          (!flat || selectedBranch === undefined || selectedBranch === null || t.dataset.branch === selectedBranch);
      })[0];
      if (match) {
        state.division = selectedDivision;
        if (flat) state.branch = match.dataset.branch;
        match.classList.add('active');
      }
    }

    document.getElementById('divisions-meta').textContent =
      divisions.length + (divisions.length === 1 ? ' division' : ' divisions');
    section.hidden = divisions.length === 0;
    renderBreadcrumb();
  }

  function renderYears(schoolId, selectedYear, selectedBranch, selectedDivision) {
    var years = Object.keys(window.ATTENDANCE_DATA[schoolId] || {});
    var grid = document.getElementById('years-grid');
    grid.innerHTML = '';
    years.forEach(function (year) {
      var tile = document.createElement('button');
      tile.type = 'button';
      tile.className = 'tile year-tile';
      tile.dataset.year = year;
      tile.textContent = year;
      tile.addEventListener('click', function () {
        state.year = year;
        grid.querySelectorAll('.year-tile').forEach(function (t) { t.classList.remove('active'); });
        tile.classList.add('active');
        state.branch = null;
        hideDivisions();
        updateBranches(schoolId, year, null, null);
      });
      grid.appendChild(tile);
    });

    document.getElementById('years-section').hidden = years.length === 0;
    document.getElementById('years-meta').textContent = years.length + (years.length === 1 ? ' year' : ' years');

    if (years.length) {
      // The first year that reported, not simply the first year: clicking a
      // school with one 2nd Year class in used to open on an empty 1st Year.
      var firstReported = years.filter(function (y) {
        return hasReport(window.ATTENDANCE_DATA[schoolId][y]);
      })[0];
      state.year = years.indexOf(selectedYear) !== -1 ? selectedYear : firstReported || years[0];
      Array.prototype.forEach.call(grid.children, function (tile) {
        if (tile.dataset.year === state.year) tile.classList.add('active');
      });
      updateBranches(schoolId, state.year, selectedBranch, selectedDivision);
    }
    renderBreadcrumb();
  }

  // --- Program first (Management: MBA / BBA, then years) ------------------
  //
  // The same tree, walked in a different order: the program is the branch, so
  // picking one fixes state.branch with no year yet, and its years are only
  // those the program runs (MBA two, BBA three). The Programs section moves
  // above Years for these schools and back for every other.
  var branchesHeading = document.querySelector('#branches-section h2').textContent;
  function orderSections(schoolId) {
    var years = document.getElementById('years-section');
    var branches = document.getElementById('branches-section');
    var first = programFirstSchool(schoolId);
    if (first) years.parentNode.insertBefore(branches, years);
    else years.parentNode.insertBefore(years, branches);
    // An MBA is a program, not a branch; index.php's own heading otherwise.
    branches.querySelector('h2').textContent = first ? 'Programs' : branchesHeading;
  }

  function programsOf(schoolId) {
    var data = window.ATTENDANCE_DATA[schoolId] || {};
    var out = [];
    Object.keys(data).forEach(function (y) {
      Object.keys(data[y]).forEach(function (p) { if (out.indexOf(p) === -1) out.push(p); });
    });
    return out;
  }

  function programYears(schoolId, program) {
    var data = window.ATTENDANCE_DATA[schoolId] || {};
    return Object.keys(data).filter(function (y) { return data[y][program] !== undefined; });
  }

  // `pick` walks on down to a year and its divisions, as picking a school
  // does; without it (the school's crumb) the programs wait to be chosen.
  function renderPrograms(schoolId, selectedProgram, selectedYear, selectedDivision, pick) {
    var programs = programsOf(schoolId);
    var grid = document.getElementById('branches-grid');
    grid.innerHTML = '';
    programs.forEach(function (program) {
      var tile = document.createElement('button');
      tile.type = 'button';
      tile.className = 'tile branch-tile';
      tile.dataset.branch = program;
      tile.textContent = program;
      tile.addEventListener('click', function () {
        grid.querySelectorAll('.branch-tile').forEach(function (t) { t.classList.remove('active'); });
        tile.classList.add('active');
        renderProgramYears(schoolId, program, null, null, true);
      });
      grid.appendChild(tile);
    });
    document.getElementById('branches-meta').textContent =
      programs.length + (programs.length === 1 ? ' program' : ' programs');
    document.getElementById('branches-section').hidden = programs.length === 0;

    if (!pick || !programs.length) {
      state.branch = null;
      state.year = null;
      hideDivisions();
      document.getElementById('years-section').hidden = true;
      renderBreadcrumb();
      return;
    }
    // The first program that reported, for the same reason renderYears opens
    // on the first year that did.
    var program = programs.indexOf(selectedProgram) !== -1 ? selectedProgram
      : programs.filter(function (p) {
          return programYears(schoolId, p).some(function (y) {
            return hasReport(window.ATTENDANCE_DATA[schoolId][y][p]);
          });
        })[0] || programs[0];
    Array.prototype.forEach.call(grid.children, function (t) {
      t.classList.toggle('active', t.dataset.branch === program);
    });
    renderProgramYears(schoolId, program, selectedYear, selectedDivision, true);
  }

  function renderProgramYears(schoolId, program, selectedYear, selectedDivision, pick) {
    var years = programYears(schoolId, program);
    var grid = document.getElementById('years-grid');
    state.branch = program;
    state.year = null;
    grid.innerHTML = '';
    years.forEach(function (year) {
      var tile = document.createElement('button');
      tile.type = 'button';
      tile.className = 'tile year-tile';
      tile.dataset.year = year;
      tile.textContent = year;
      tile.addEventListener('click', function () {
        state.year = year;
        grid.querySelectorAll('.year-tile').forEach(function (t) { t.classList.remove('active'); });
        tile.classList.add('active');
        renderDivisions(schoolId, year, program, null);
      });
      grid.appendChild(tile);
    });
    document.getElementById('years-section').hidden = years.length === 0;
    document.getElementById('years-meta').textContent = years.length + (years.length === 1 ? ' year' : ' years');

    if (!pick || !years.length) {
      hideDivisions();
      renderBreadcrumb();
      return;
    }
    state.year = years.indexOf(selectedYear) !== -1 ? selectedYear
      : years.filter(function (y) { return hasReport(window.ATTENDANCE_DATA[schoolId][y][program]); })[0] || years[0];
    Array.prototype.forEach.call(grid.children, function (t) {
      t.classList.toggle('active', t.dataset.year === state.year);
    });
    renderDivisions(schoolId, state.year, program, selectedDivision);
  }

  function selectSchool(schoolId, selectedYear, selectedBranch, selectedDivision) {
    // Picking a school shows the whole school, every year in the summary card
    // and the charts, with its years waiting to be picked. It used to open on
    // the first year that reported, so the card read "Engineering · 1st Year"
    // when the school's own number was asked for. A drill-down saved across a
    // range change still walks back down to where it was.
    if (!selectedYear && !selectedBranch) {
      orderSections(schoolId);
      showSchoolLevel(schoolId);
      return;
    }
    markSchool(schoolId);
    orderSections(schoolId);
    state.school = schoolId;
    state.year = null;
    state.branch = null;
    state.division = null;
    if (programFirstSchool(schoolId)) {
      renderPrograms(schoolId, selectedBranch, selectedYear, selectedDivision, true);
      return;
    }
    renderYears(schoolId, selectedYear, selectedBranch, selectedDivision);
  }

  // Which school tile is lit, and whether the grid is in drill-down mode. The
  // print stylesheet hides the tiles that are not lit: on paper the eight
  // schools you did not pick are noise, however useful they are as navigation.
  function markSchool(schoolId) {
    document.querySelectorAll('.school-tile').forEach(function (t) {
      t.classList.toggle('active', t.dataset.school === schoolId);
    });
    // Drives the print rules: once you have drilled in, the navigation grids
    // are just a picture of the breadcrumb and waste a page.
    document.body.classList.toggle('is-drilled', !!schoolId);
    var grid = document.getElementById('schools-grid');
    grid.classList.toggle('is-drilled', !!schoolId);
    var total = document.querySelectorAll('.school-tile').length;
    // Undrilled, the useful number is how many schools reported, not how many
    // exist: index.php counts them and parks it on the grid.
    document.getElementById('schools-meta').textContent = schoolId
      ? '1 of ' + total + ' ' + noun + 's'
      : (grid.dataset.reporting || '0') + ' of ' + total + ' reporting';
  }

  function showSchoolLevel(schoolId) {
    markSchool(schoolId);
    state.school = schoolId;
    state.year = null;
    state.branch = null;
    hideDivisions();
    if (programFirstSchool(schoolId)) {
      renderPrograms(schoolId, null, null, null, false);
      return;
    }
    document.getElementById('branches-section').hidden = true;
    document.getElementById('branches-grid').innerHTML = '';

    var years = Object.keys(window.ATTENDANCE_DATA[schoolId] || {});
    var grid = document.getElementById('years-grid');
    grid.innerHTML = '';
    years.forEach(function (year) {
      var tile = document.createElement('button');
      tile.type = 'button';
      tile.className = 'tile year-tile';
      tile.dataset.year = year;
      tile.textContent = year;
      tile.addEventListener('click', function () {
        state.year = year;
        grid.querySelectorAll('.year-tile').forEach(function (t) { t.classList.remove('active'); });
        tile.classList.add('active');
        state.branch = null;
        hideDivisions();
        updateBranches(schoolId, year, null, null);
      });
      grid.appendChild(tile);
    });
    document.getElementById('years-section').hidden = years.length === 0;
    document.getElementById('years-meta').textContent = years.length + (years.length === 1 ? ' year' : ' years');
    renderBreadcrumb();
  }

  document.querySelectorAll('.school-tile').forEach(function (tile) {
    tile.addEventListener('click', function () {
      selectSchool(tile.dataset.school);
    });
  });

  breadcrumb.addEventListener('click', function (e) {
    var crumb = e.target.closest('[data-crumb]');
    if (!crumb) return;

    if (crumb.dataset.crumb === 'schools') {
      state.school = null;
      state.year = null;
      state.branch = null;
      markSchool(null);
      hideDivisions();
      document.getElementById('years-section').hidden = true;
      document.getElementById('branches-section').hidden = true;
      renderBreadcrumb();
    } else if (crumb.dataset.crumb === 'school' && state.school) {
      showSchoolLevel(state.school);
    } else if (programFirstSchool(state.school)) {
      // Program, then year: the program's crumb lists its years again, the
      // year's crumb its divisions.
      if (crumb.dataset.crumb === 'branch' && state.branch !== null) {
        document.getElementById('years-grid').querySelectorAll('.year-tile').forEach(function (t) { t.classList.remove('active'); });
        renderProgramYears(state.school, state.branch, null, null, false);
      } else if (crumb.dataset.crumb === 'year' && state.year) {
        renderDivisions(state.school, state.year, state.branch, null);
      }
    } else if (crumb.dataset.crumb === 'year' && state.school && state.year) {
      state.branch = null;
      updateBranches(state.school, state.year, null, null);
    } else if (crumb.dataset.crumb === 'branch' && state.school && state.year) {
      renderDivisions(state.school, state.year, state.branch, null);
    }
  });

  function showModal() {
    modal.hidden = false;
    requestAnimationFrame(function () { modal.classList.add('is-open'); });
    document.addEventListener('keydown', onKeydown);
  }

  function hideModal() {
    modal.classList.remove('is-open');
    document.removeEventListener('keydown', onKeydown);
    setTimeout(function () { modal.hidden = true; }, 180);
  }

  function onKeydown(e) {
    if (e.key === 'Escape') hideModal();
  }

  // The breakdown behind the headline number, for exactly what is selected.
  // It used to fill in the levels you had not picked with the first school,
  // year and branch, so the all-schools number opened on Engineering 1st Year
  // Core, which had nothing in it.
  function openDivisionModal() {
    var params = { from: window.ATTENDANCE_RANGE.from, to: window.ATTENDANCE_RANGE.to };
    if (window.DASHBOARD_VIEW && window.DASHBOARD_VIEW.partners) params.view = 'partners';
    if (state.school) params.school = state.school;
    if (state.school && state.year) params.year = state.year;
    // '' is a real branch (a branchless school); null is "none picked". A
    // program-first school picks its branch before any year.
    if (state.school && state.branch !== null) params.branch = state.branch;
    var url = 'api/division.php?' + Object.keys(params).map(function (k) {
      return k + '=' + encodeURIComponent(params[k]);
    }).join('&');

    fetch(url).then(function (r) { return r.json(); }).then(function (data) {
      document.getElementById('modal-title').textContent = data.single ? 'Division-wise Attendance' : 'Classes reported';
      document.getElementById('modal-subtitle').textContent =
        data.schoolName + (data.year ? ' · ' + data.year : '') + (data.branch ? ' · ' + data.branch : '') +
        ' · ' + data.rangeLabel;

      var grid = document.getElementById('division-grid');
      grid.innerHTML = '';
      if (!data.divisions.length) {
        grid.innerHTML = '<p class="division-empty">No class in this selection has reported yet.</p>';
      }
      // Two columns leaves a row about 215px, which a lecture list does not fit
      // in: the slot wraps over two lines and the faculty name is cut to
      // "Advait Bhat...". One column whenever any division carries such a list.
      // A wider scope names each class by its whole path, which needs the
      // width for the same reason.
      grid.classList.toggle('has-readings', !data.single || data.divisions.some(function (d) {
        return (d.readings || []).length > 1;
      }));
      data.divisions.forEach(function (d) {
        var divPct = pct(d.present, d.strength);
        var row = document.createElement('div');
        row.className = 'division-row';
        // An unreported class has present = 0, which would otherwise render as
        // a full-red 0% bar — indistinguishable from a class where nobody came.
        var readout = d.reported
          ? d.present + '<span class="division-count-sep">/</span>' + d.strength +
            ' <span class="att-pct ' + attClass(divPct) + '">' + divPct + '%</span>'
          : '<span class="tile-unreported">' + (d.estimated
              ? 'Not reported' : d.strength + ' students, not reported') + '</span>';
        // Every chip below is derived from the one readings list, so nothing on
        // the row can disagree with the entries listed under it.
        var readings = d.readings || [];
        var dates = [], times = [], names = [];
        readings.forEach(function (r) {
          if (dates.indexOf(r.date) === -1) dates.push(r.date);
          if (r.time && times.indexOf(r.time) === -1) times.push(r.time);
          if (r.faculty && names.indexOf(r.faculty) === -1) names.push(r.faculty);
        });
        times.sort();

        // Over a range the count is an average of the days, so the days behind
        // it have to be on screen: two days out of seven must not read as the
        // week. Within one day the count is the latest lecture rather than an
        // average, which is why a single-day range says nothing here.
        var days = dates.length > 1
          ? '<span class="division-days" title="Reported on ' + dates.join(', ') + '">avg of ' +
              dates.length + ' days</span>'
          : '';
        // The lecture and the name only earn a chip when there is no list under
        // the row to carry them. With one, they said the same thing twice and
        // pushed the count onto a second line.
        var lone = readings.length < 2;
        // Machine-generated HH:MM like the dates above, so it needs no
        // escaping; rows filed before the sheet carried a clock have none.
        var at = lone && times.length
          ? '<span class="division-times">at ' + window.Charts.slotLabel(times[0]) + '</span>'
          : '';
        // Names only exist from the day the Form started asking, so an older
        // range shows the count with no name rather than an "unknown" that
        // would read as a fault.
        var by = lone && names.length
          ? '<span class="division-by" title="' + esc(names[0]) + '">by ' + esc(names[0]) + '</span>'
          : '';
        // The entries behind the number: one line per lecture, so a class its
        // faculty reported three times shows all three. Only worth listing when
        // there are several — a single entry is the readout above, restated.
        var multiDay = window.ATTENDANCE_RANGE.from !== window.ATTENDANCE_RANGE.to;
        var entries = readings.length < 2 ? '' :
          '<ul class="division-readings">' + readings.map(function (r) {
            var rp = pct(r.present, d.strength);
            return '<li>' +
              '<span class="reading-when">' +
                (multiDay ? window.Charts.shortDate(r.date) + ' · ' : '') +
                (r.time ? window.Charts.slotLabel(r.time) : 'no time') +
              '</span>' +
              '<span class="reading-count">' + r.present +
                '<span class="division-count-sep">/</span>' + d.strength +
                ' <span class="att-pct ' + attClass(rp) + '">' + rp + '%</span></span>' +
              (r.faculty ? '<span class="reading-by">' + esc(r.faculty) + '</span>' : '') +
            '</li>';
          }).join('') + '</ul>';
        row.innerHTML =
          '<div class="division-row-top">' +
            '<span class="division-name">' + (d.path || []).concat(divisionLabel(d.division)).join(' · ') +
              days + at + by + '</span>' +
            '<span class="division-count">' + readout + '</span>' +
          '</div>' +
          '<div class="division-bar"><div class="division-bar-fill ' +
            (d.reported ? attClass(divPct) : '') + '" style="width:' +
            (d.reported ? divPct : 0) + '%"></div></div>' +
          entries;
        grid.appendChild(row);
      });

      var totalPct = data.pct;
      document.getElementById('division-total').innerHTML =
        '<span>Total present <small>(' + data.total.reported + ' of ' + data.total.classes +
        ' reported)</small></span>' + (data.total.reported
          ? '<span class="division-count">' + data.total.present + '<span class="division-count-sep">/</span>' +
            data.total.strength_reported + ' · ' + totalPct + '%</span>'
          : '<span>No reports yet</span>');

      showModal();
    });
  }

  // Presets fill the two native date inputs and submit the form: the page
  // re-renders server-side for the new range, which keeps one set of range
  // maths in PHP instead of a second copy here. They anchor on the newest day
  // that has data, not on today, so "7 days" is never a week of empty ones.
  function isoDaysBefore(iso, n) {
    var bits = iso.split('-').map(Number);
    // A YYYY-MM-DD is a calendar day, not a moment in the visitor's timezone.
    // UTC arithmetic keeps an inclusive 7-day range six days wide everywhere.
    var d = new Date(Date.UTC(bits[0], bits[1] - 1, bits[2]));
    d.setUTCDate(d.getUTCDate() - n);
    return d.toISOString().slice(0, 10);
  }

  function dashboardToday() {
    var parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit'
    }).formatToParts(new Date());
    var fields = {};
    parts.forEach(function (part) { fields[part.type] = part.value; });
    return fields.year + '-' + fields.month + '-' + fields.day;
  }

  // Changing the range is a real navigation, so the browser drops you back at
  // the top of the page. Remember where you were and return there once the
  // charts have laid out.
  function rememberScroll() {
    try {
      sessionStorage.setItem('adypu-scroll', String(window.scrollY));
      if (state.school) {
        sessionStorage.setItem('adypu-drilldown', JSON.stringify(state));
      } else {
        sessionStorage.removeItem('adypu-drilldown');
      }
    } catch (e) {}
  }

  document.getElementById('range-form').addEventListener('submit', rememberScroll);

  document.querySelectorAll('.range-preset').forEach(function (button) {
    button.addEventListener('click', function () {
      var preset = button.dataset.preset;
      var form = document.getElementById('range-form');
      var presetInput = document.getElementById('range-preset');
      var today = dashboardToday();
      // form.submit() does not fire the submit event, so this cannot ride on
      // the listener above.
      rememberScroll();

      // Anchored on the semester on screen: its newest day with data, so
      // Latest day on last semester is that semester's last day.
      var latest = window.ATTENDANCE_RANGE.latest;
      var to = preset === 'today' ? today : latest;
      var from = preset === 'today' || preset === 'latest' ? to : isoDaysBefore(latest, Number(preset) - 1);
      // When today's data is also the newest data, the dates alone cannot say
      // whether the user chose Today or Latest day. Carry the selected intent.
      presetInput.value = preset;
      form.querySelector('#range-from').value = from;
      form.querySelector('#range-to').value = to;
      form.submit();
    });
  });

  // A semester is a navigation of its own: no dates, so the server shows the
  // whole of it (resolve_semester_range in includes/semester.php).
  var semPicker = document.getElementById('range-sem');
  if (semPicker) {
    semPicker.addEventListener('change', function () {
      rememberScroll();
      var q = new URLSearchParams();
      if (window.DASHBOARD_VIEW && window.DASHBOARD_VIEW.partners) q.set('view', 'partners');
      q.set('sem', semPicker.value);
      window.location.search = '?' + q.toString();
    });
  }

  // Editing either native date input turns the selection into a custom range.
  // The server can still light a matching preset as a fallback, but a stale
  // intent from an earlier click must never force the wrong chip active.
  //
  // There is no Apply button: a complete, ordered pair of dates applies itself.
  // The short wait lets someone typing a date finish the year before the page
  // reloads under them; picking from the calendar lands well inside it.
  var applyTimer = null;
  document.querySelectorAll('#range-from, #range-to').forEach(function (input) {
    function clearPresetIntent() {
      document.getElementById('range-preset').value = '';
    }
    input.addEventListener('input', clearPresetIntent);
    input.addEventListener('change', function () {
      clearPresetIntent();
      clearTimeout(applyTimer);
      var from = document.getElementById('range-from').value;
      var to = document.getElementById('range-to').value;
      if (!from || !to || from > to) return;
      if (from === window.ATTENDANCE_RANGE.from && to === window.ATTENDANCE_RANGE.to) return;
      applyTimer = setTimeout(function () {
        rememberScroll();
        document.getElementById('range-form').submit();
      }, 700);
    });
  });

  document.getElementById('stat-summary').addEventListener('click', function () { openDivisionModal(); });
  // Ctrl+P bypasses the button, and some print paths read the title later than
  // the click, so the name is set again on the way into the dialog. It is
  // deliberately not restored afterwards: the file is saved after afterprint
  // fires, and putting the old title back first is what leaves a PDF called
  // "ADYPU Academic Dashboard".
  window.addEventListener('beforeprint', updateStats);
  var exportButton = document.getElementById('range-export');
  if (exportButton) exportButton.addEventListener('click', function () {
    updateStats();
    window.print();
  });
  // What a click on a chart does: a day opens that day, keeping the
  // drill-down; a bar or a class opens it here; the donut lists every class.
  window.Charts.bind({
    day: function (date) {
      rememberScroll();
      var q = new URLSearchParams({ from: date, to: date });
      if (window.DASHBOARD_VIEW && window.DASHBOARD_VIEW.partners) q.set('view', 'partners');
      location.href = '?' + q.toString();
    },
    drill: function (to) {
      selectSchool(to.school, to.year || null, to.branch === undefined ? null : to.branch, to.division || null);
      breadcrumb.scrollIntoView({ behavior: 'smooth', block: 'center' });
    },
    details: function () { openDivisionModal(); },
  });
  // The report opens on the school drilled into, or the whole university.
  var reportLink = document.getElementById('range-report');
  if (reportLink) reportLink.addEventListener('click', function () {
    if (!state.school) return;
    reportLink.href += '&scope=schools&school%5B%5D=' + encodeURIComponent(state.school) +
      (state.year ? '&year%5B%5D=' + encodeURIComponent(state.year) : '');
  });
  document.getElementById('modal-refresh').addEventListener('click', function () { openDivisionModal(); });
  document.getElementById('modal-close').addEventListener('click', hideModal);
  modal.addEventListener('click', function (e) {
    if (e.target === modal) hideModal();
  });

  // First paint: Insights would sit empty until the first drill-down without
  // this, since updateStats() is otherwise only reached from a click.
  try {
    var savedDrilldown = JSON.parse(sessionStorage.getItem('adypu-drilldown'));
    sessionStorage.removeItem('adypu-drilldown');
    if (savedDrilldown && window.ATTENDANCE_DATA[savedDrilldown.school]) {
      selectSchool(savedDrilldown.school, savedDrilldown.year, savedDrilldown.branch, savedDrilldown.division);
    } else {
      updateStats();
    }
  } catch (e) {
    updateStats();
  }

  // After the charts, so the page is its full height and the scroll lands.
  try {
    var y = sessionStorage.getItem('adypu-scroll');
    if (y !== null) {
      sessionStorage.removeItem('adypu-scroll');
      window.scrollTo(0, Number(y));
    }
  } catch (e) {}
})();
