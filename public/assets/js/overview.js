(function () {
  'use strict';

  var POLL_INTERVAL_MS = 45000;
  var heroRemainingSec = 0;
  var heroAnchorPerf   = 0;
  var heroTimerInterval = null;
  var prevHeroKey      = null;
  var prevHeroCells    = null;

  var rootEl     = document.getElementById('overview-root');
  var subtitleEl = document.querySelector('.page-head__sub');
  var heroMount  = document.getElementById('today-hero-mount');
  var listMount  = document.getElementById('today-list-mount');
  var summaryEl  = document.getElementById('overview-summary-line');
  var weekMount  = document.getElementById('this-week-mount');

  function formatMMSS(totalSeconds) {
    var sec = Math.max(0, Math.floor(totalSeconds));
    var m = Math.floor(sec / 60);
    var s = sec % 60;
    return (m < 10 ? '0' + m : String(m)) + ':' + (s < 10 ? '0' + s : String(s));
  }

  function setNumericReadout(el, text) {
    if (!el) return;
    if (window.QuiverMotion && typeof window.QuiverMotion.setOdometer === 'function') {
      window.QuiverMotion.setOdometer(el, text);
    } else {
      el.textContent = text;
    }
  }

  function numberWord(n, capitalize) {
    var words = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'];
    var w = n >= 0 && n <= 10 ? words[n] : String(n);
    return capitalize ? w.charAt(0).toUpperCase() + w.slice(1) : w;
  }

  function subtitleForCount(count, classesCount) {
    if (classesCount === 0) {
      return 'Set up your first class to begin building question banks and scheduling quizzes.';
    }
    if (count === 0) {
      return 'Nothing needs you today. Everything else is on track.';
    }
    if (count === 1) {
      return 'One thing needs you today. Everything else is on track.';
    }
    return numberWord(count, true) + ' things need you today. Everything else is on track.';
  }

  function captureInitialHeroState() {
    if (!heroMount || heroMount.hidden) return;
    var cta = heroMount.querySelector('.today-hero__cta');
    if (cta) {
      prevHeroKey = cta.getAttribute('href') || '';
    }
    var timerEl = document.getElementById('today-hero-timer');
    if (timerEl) {
      timerEl.setAttribute('data-odom-val', (timerEl.textContent || '').trim());
    }
    var domCells = heroMount.querySelectorAll('.hero-matrix .hero-cell');
    if (domCells.length > 0) {
      prevHeroCells = [];
      for (var i = 0; i < domCells.length; i++) {
        if (domCells[i].classList.contains('hero-cell--submitted')) {
          prevHeroCells.push('submitted');
        } else if (domCells[i].classList.contains('hero-cell--disconnected')) {
          prevHeroCells.push('disconnected');
        } else {
          prevHeroCells.push('working');
        }
      }
    }
  }

  function syncHeroCountdown(seconds) {
    heroRemainingSec = Math.max(0, Number(seconds) || 0);
    heroAnchorPerf = performance.now();
    renderHeroTick();
    if (!heroTimerInterval) {
      heroTimerInterval = window.setInterval(renderHeroTick, 500);
    }
  }

  function renderHeroTick() {
    var timerEl = document.getElementById('today-hero-timer');
    if (!timerEl) {
      return;
    }
    var elapsed = (performance.now() - heroAnchorPerf) / 1000;
    var left = Math.max(0, Math.round(heroRemainingSec - elapsed));
    setNumericReadout(timerEl, formatMMSS(left));
  }

  function buildStatusMark(state, label) {
    var span = document.createElement('span');
    span.className = 'mark';
    span.setAttribute('data-state', state || 'neutral');

    var ring = document.createElement('span');
    ring.className = 'mark__ring';
    ring.setAttribute('aria-hidden', 'true');

    var lbl = document.createElement('span');
    lbl.className = 'mark__label';
    lbl.textContent = label || '';

    span.appendChild(ring);
    span.appendChild(lbl);
    return span;
  }

  function renderHero(heroItem) {
    if (!heroMount) {
      return;
    }
    if (!heroItem) {
      heroMount.textContent = '';
      heroMount.hidden = true;
      prevHeroKey = null;
      prevHeroCells = null;
      return;
    }

    var nextKey = heroItem.action_href || '';
    var sameQuiz = (prevHeroKey !== null && prevHeroKey === nextKey);
    var oldTimerVal = '';
    var existingTimer = document.getElementById('today-hero-timer');
    if (sameQuiz && existingTimer) {
      oldTimerVal = existingTimer.getAttribute('data-odom-val') || (existingTimer.textContent || '').trim();
    }

    heroMount.textContent = '';
    heroMount.hidden = false;

    var sec = document.createElement('section');
    sec.className = 'today-hero';
    sec.setAttribute('aria-label', 'Quiz closing soon');

    var left = document.createElement('div');
    left.className = 'today-hero__left';

    var eyebrow = document.createElement('div');
    eyebrow.className = 'today-hero__eyebrow';
    var pulse = document.createElement('span');
    pulse.className = 'today-hero__pulse';
    pulse.setAttribute('aria-hidden', 'true');
    var ebTxt = document.createElement('span');
    ebTxt.textContent = 'Closing soon';
    eyebrow.appendChild(pulse);
    eyebrow.appendChild(ebTxt);

    var h2 = document.createElement('h2');
    h2.className = 'today-hero__headline';
    h2.textContent = heroItem.headline || heroItem.detail || '';

    var meta = document.createElement('p');
    meta.className = 'today-hero__meta';
    meta.textContent = heroItem.submeta || '';

    var cta = document.createElement('a');
    cta.className = 'today-hero__cta';
    cta.href = heroItem.action_href || '#';
    cta.textContent = heroItem.action_label || 'Open live view';

    left.appendChild(eyebrow);
    left.appendChild(h2);
    left.appendChild(meta);
    left.appendChild(cta);

    var right = document.createElement('div');
    right.className = 'today-hero__right';

    var tLabel = document.createElement('div');
    tLabel.className = 'today-hero__timer-label';
    tLabel.textContent = 'Time remaining';

    var tVal = document.createElement('div');
    tVal.className = 'today-hero__timer';
    tVal.id = 'today-hero-timer';
    var initFormatted = formatMMSS(heroItem.remaining_seconds || 0);
    if (oldTimerVal) {
      tVal.setAttribute('data-odom-val', oldTimerVal);
      tVal.textContent = oldTimerVal;
    } else {
      tVal.setAttribute('data-odom-val', initFormatted);
      tVal.textContent = initFormatted;
    }

    right.appendChild(tLabel);
    right.appendChild(tVal);

    var cells = Array.isArray(heroItem.cells) ? heroItem.cells : [];
    var shown = cells.slice(0, 54);
    if (shown.length > 0) {
      var extra = Math.max(0, cells.length - 54);
      var canSnap = sameQuiz && Array.isArray(prevHeroCells)
        && (!window.QuiverMotion || window.QuiverMotion.motionAllowed());

      var matrix = document.createElement('div');
      matrix.className = 'hero-matrix';
      matrix.setAttribute('aria-label', 'Student submission status');

      for (var c = 0; c < shown.length; c++) {
        var tile = document.createElement('span');
        var st = shown[c];
        var cls = st === 'submitted'
          ? 'hero-cell--submitted'
          : (st === 'disconnected' ? 'hero-cell--disconnected' : 'hero-cell--working');
        var didChange = canSnap && prevHeroCells[c] && prevHeroCells[c] !== st;
        tile.className = 'hero-cell ' + cls + (didChange ? ' hero-cell--snap' : '');
        tile.setAttribute('aria-hidden', 'true');
        matrix.appendChild(tile);
      }

      if (extra > 0) {
        var more = document.createElement('span');
        more.className = 'hero-cell-more';
        more.textContent = '+' + extra;
        matrix.appendChild(more);
      }

      var legend = document.createElement('p');
      legend.className = 'today-hero__legend';
      legend.textContent = 'Solid: submitted \u00B7 Outlined: working \u00B7 Dashed: disconnected';

      right.appendChild(matrix);
      right.appendChild(legend);
    }

    prevHeroKey = nextKey;
    prevHeroCells = shown.slice();

    sec.appendChild(left);
    sec.appendChild(right);
    heroMount.appendChild(sec);

    syncHeroCountdown(heroItem.remaining_seconds || 0);
  }

  function renderAlsoToday(alsoToday, hasHero, summary) {
    if (!listMount) {
      return;
    }
    listMount.textContent = '';

    if ((!Array.isArray(alsoToday) || alsoToday.length === 0) && !hasHero) {
      if (!summary || Number(summary.classes_count) === 0) {
        return;
      }

      var calm = document.createElement('section');
      calm.className = 'today-calm-card';
      calm.setAttribute('aria-label', 'Today status');

      var cLeft = document.createElement('div');
      cLeft.className = 'today-calm-card__left';
      cLeft.appendChild(buildStatusMark('complete', 'All clear'));

      var sep = document.createElement('span');
      sep.className = 'today-calm-card__sep';
      sep.setAttribute('aria-hidden', 'true');
      sep.textContent = '\u00B7';

      var cSub = document.createElement('p');
      cSub.className = 'today-calm-card__sub';
      cSub.textContent = 'All open quizzes, written grading, and score releases are up to date.';

      cLeft.appendChild(sep);
      cLeft.appendChild(cSub);

      var cBtn = document.createElement('a');
      cBtn.className = 'btn btn--sm';
      cBtn.href = '/teacher/quizzes.php';
      cBtn.textContent = 'View quizzes';

      calm.appendChild(cLeft);
      calm.appendChild(cBtn);
      listMount.appendChild(calm);
      return;
    }

    if (!Array.isArray(alsoToday) || alsoToday.length === 0) {
      return;
    }

    var card = document.createElement('section');
    card.className = 'today-card';
    card.setAttribute('aria-label', hasHero ? 'Also today' : 'Needs attention today');

    var head = document.createElement('div');
    head.className = 'today-card__head';
    head.textContent = hasHero ? 'Also today' : 'Needs attention today';

    var ul = document.createElement('ul');
    ul.className = 'today-list';

    for (var i = 0; i < alsoToday.length; i++) {
      var item = alsoToday[i];
      var li = document.createElement('li');
      li.className = 'today-row';
      li.setAttribute('data-today-type', item.type || '');

      var markCell = document.createElement('div');
      markCell.className = 'today-row__mark';
      markCell.appendChild(buildStatusMark(item.state || 'neutral', item.badge_label || ''));

      var detailCell = document.createElement('div');
      detailCell.className = 'today-row__detail';
      detailCell.textContent = item.detail || '';

      var actCell = document.createElement('div');
      actCell.className = 'today-row__action';
      var actBtn = document.createElement('a');
      actBtn.className = 'btn btn--sm';
      actBtn.href = item.action_href || '#';
      actBtn.textContent = item.action_label || 'Open';
      actCell.appendChild(actBtn);

      li.appendChild(markCell);
      li.appendChild(detailCell);
      li.appendChild(actCell);
      ul.appendChild(li);
    }

    card.appendChild(head);
    card.appendChild(ul);
    listMount.appendChild(card);

    if (window.QuiverMotion && typeof window.QuiverMotion.initReticles === 'function') {
      window.QuiverMotion.initReticles(listMount);
    }
  }

  function renderSummary(summary) {
    if (!summaryEl || !summary) {
      return;
    }
    var c = Number(summary.classes_count) || 0;
    var s = Number(summary.students_count) || 0;
    var q = Number(summary.active_quizzes_count) || 0;
    summaryEl.textContent =
      c + ' ' + (c === 1 ? 'class' : 'classes') + ' \u00B7 ' +
      s + ' ' + (s === 1 ? 'student' : 'students') + ' \u00B7 ' +
      q + ' active ' + (q === 1 ? 'quiz' : 'quizzes');
  }

  function renderThisWeek(thisWeek) {
    if (!weekMount) {
      return;
    }
    var tbody = weekMount.querySelector('tbody');
    if (!tbody || !Array.isArray(thisWeek) || thisWeek.length === 0) {
      return;
    }

    var prevSubMap = {};
    var oldCounts = tbody.querySelectorAll('[data-quiz-sub-id]');
    for (var k = 0; k < oldCounts.length; k++) {
      prevSubMap[oldCounts[k].getAttribute('data-quiz-sub-id')] = (oldCounts[k].getAttribute('data-odom-val') || oldCounts[k].textContent || '').trim();
    }

    tbody.textContent = '';
    for (var i = 0; i < thisWeek.length; i++) {
      var r = thisWeek[i];
      var tr = document.createElement('tr');
      var quizHref = r.href || ('/teacher/quiz.php?id=' + r.id);

      var tdQuiz = document.createElement('td');
      var a = document.createElement('a');
      a.className = 'cell-primary';
      a.href = quizHref;
      a.textContent = r.title || '';
      var meta = document.createElement('span');
      meta.className = 'table__sub';
      meta.textContent = r.class_meta || '';
      tdQuiz.appendChild(a);
      tdQuiz.appendChild(meta);

      var rawLbl = r.status_label || '';
      var tdStatus = document.createElement('td');
      tdStatus.appendChild(buildStatusMark(r.status_state || 'neutral', rawLbl));

      var tdWin = document.createElement('td');
      var winSpan = document.createElement('span');
      winSpan.className = 'muted-sm';
      winSpan.textContent = r.window_label || '';
      tdWin.appendChild(winSpan);

      var tdSub = document.createElement('td');
      var wrap = document.createElement('div');
      wrap.className = 'week-sub-wrap';
      var countSpan = document.createElement('span');
      countSpan.className = 'week-sub-count';
      var subKey = String(r.id || i);
      var nextCountText = (r.submitted_count || 0) + ' / ' + (r.roster_count || 0);
      countSpan.setAttribute('data-quiz-sub-id', subKey);
      if (prevSubMap[subKey]) {
        countSpan.setAttribute('data-odom-val', prevSubMap[subKey]);
        countSpan.textContent = prevSubMap[subKey];
      }
      setNumericReadout(countSpan, nextCountText);

      var bar = document.createElement('span');
      bar.className = 'week-bar';
      bar.setAttribute('aria-hidden', 'true');
      var fill = document.createElement('span');
      fill.className = 'week-bar__fill progress-fill';
      fill.style.width = Math.max(0, Math.min(100, Number(r.progress_pct) || 0)) + '%';
      bar.appendChild(fill);
      wrap.appendChild(countSpan);
      wrap.appendChild(bar);
      tdSub.appendChild(wrap);

      var actTxt = rawLbl === 'Open' ? 'Live view'
        : (rawLbl === 'Needs grading' ? 'Grade'
        : (rawLbl === 'Graded' ? 'Release' : 'View'));
      var tdAct = document.createElement('td');
      tdAct.className = 'col-right';
      var actLink = document.createElement('a');
      actLink.className = 'row-action-link';
      actLink.href = quizHref;
      actLink.textContent = actTxt + ' \u2192';
      tdAct.appendChild(actLink);

      tr.appendChild(tdQuiz);
      tr.appendChild(tdStatus);
      tr.appendChild(tdWin);
      tr.appendChild(tdSub);
      tr.appendChild(tdAct);
      tbody.appendChild(tr);
    }
  }

  function updateGradingBadge(count) {
    var badge = document.getElementById('nav-grading-badge');
    var n = Number(count) || 0;
    if (badge) {
      if (n > 0) {
        badge.textContent = String(n);
        badge.hidden = false;
      } else {
        badge.hidden = true;
      }
    }
  }

  function pollToday() {
    fetch('/api/today.php', {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    })
      .then(function (res) {
        if (res.status === 401) {
          window.location.href = '/login.php';
          return null;
        }
        if (!res.ok) {
          return null;
        }
        return res.json();
      })
      .then(function (data) {
        if (!data || !data.ok) {
          return;
        }
        var totalItems = Array.isArray(data.today_items) ? data.today_items.length : 0;
        var classesCnt = data.summary ? Number(data.summary.classes_count) || 0 : 0;
        if (subtitleEl) {
          subtitleEl.textContent = subtitleForCount(totalItems, classesCnt);
        }
        renderHero(data.hero_item || null);
        renderAlsoToday(data.also_today || [], Boolean(data.hero_item), data.summary || null);
        renderSummary(data.summary || null);
        renderThisWeek(data.this_week || []);
        if (typeof data.grading_badge_count !== 'undefined') {
          updateGradingBadge(data.grading_badge_count);
        }
      })
      .catch(function () {
        // Silent background poll failure; next 45s cycle will retry
      });
  }

  if (rootEl) {
    captureInitialHeroState();
    var initSec = Number(rootEl.getAttribute('data-hero-remaining') || '0');
    if (initSec > 0) {
      syncHeroCountdown(initSec);
    }
    window.setInterval(pollToday, POLL_INTERVAL_MS);
  }
})();
