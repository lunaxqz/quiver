(function () {
  'use strict';

  var SVG_NS = 'http://www.w3.org/2000/svg';

  /* ==========================================================================
     0. Instrument Micro-Motion Engine (window.QuiverMotion)
        Zero page-load entrance animations; sub-180ms responses on input/deltas.
     ========================================================================== */
  function motionAllowed() {
    if (document.body && document.body.classList.contains('calm-focus')) {
      return false;
    }
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      return false;
    }
    return true;
  }

  function setOdometer(el, nextVal) {
    if (!el) return;
    var nextStr = String(nextVal === null || typeof nextVal === 'undefined' ? '' : nextVal);
    var prevStr = el.getAttribute('data-odom-val');
    if (prevStr === nextStr) {
      return;
    }

    el.setAttribute('data-odom-val', nextStr);
    el.setAttribute('aria-label', nextStr);

    if (el._odomTimer) {
      window.clearTimeout(el._odomTimer);
      el._odomTimer = null;
    }

    if (!prevStr || !motionAllowed() || prevStr.length !== nextStr.length) {
      el.textContent = nextStr;
      return;
    }

    var changed = false;
    for (var k = 0; k < nextStr.length; k++) {
      if (prevStr[k] !== nextStr[k]) {
        changed = true;
        break;
      }
    }
    if (!changed) {
      el.textContent = nextStr;
      return;
    }

    el.textContent = '';
    var tracks = [];
    for (var i = 0; i < nextStr.length; i++) {
      var slot = document.createElement('span');
      slot.className = 'digit-slot';
      slot.setAttribute('aria-hidden', 'true');

      if (prevStr[i] === nextStr[i]) {
        slot.textContent = nextStr[i];
      } else {
        var track = document.createElement('span');
        track.className = 'digit-track';
        var oldSpan = document.createElement('span');
        oldSpan.textContent = prevStr[i];
        var newSpan = document.createElement('span');
        newSpan.textContent = nextStr[i];
        track.appendChild(oldSpan);
        track.appendChild(newSpan);
        slot.appendChild(track);
        tracks.push(track);
      }
      el.appendChild(slot);
    }

    requestAnimationFrame(function () {
      requestAnimationFrame(function () {
        for (var t = 0; t < tracks.length; t++) {
          tracks[t].classList.add('is-rolling');
        }
      });
    });

    el._odomTimer = window.setTimeout(function () {
      el._odomTimer = null;
      if (el.getAttribute('data-odom-val') === nextStr) {
        el.textContent = nextStr;
      }
    }, 170);
  }

  function attachReticle(container, itemSelector) {
    if (!container || container.getAttribute('data-reticle-bound') === '1' || !motionAllowed()) {
      return;
    }
    container.setAttribute('data-reticle-bound', '1');
    container.classList.add('has-reticle');

    var reticle = document.createElement('div');
    reticle.className = 'ui-reticle';
    reticle.setAttribute('aria-hidden', 'true');
    container.insertBefore(reticle, container.firstChild);

    var inside = false;
    var activeItem = null;

    container.addEventListener('mouseover', function (e) {
      if (!motionAllowed()) return;
      var item = e.target.closest(itemSelector);
      if (!item || !container.contains(item)) return;
      if (item.querySelector && item.querySelector('td[colspan]')) return;
      if (item === activeItem && inside) return;
      activeItem = item;

      var cRect = container.getBoundingClientRect();
      var iRect = item.getBoundingClientRect();
      var top = Math.round(iRect.top - cRect.top + container.scrollTop);
      var h = Math.round(iRect.height);

      if (!inside) {
        reticle.classList.remove('can-glide');
        reticle.style.transform = 'translateY(' + top + 'px)';
        reticle.style.height = h + 'px';
        reticle.classList.add('is-visible');
        inside = true;
        requestAnimationFrame(function () {
          if (inside) reticle.classList.add('can-glide');
        });
      } else {
        reticle.style.transform = 'translateY(' + top + 'px)';
        reticle.style.height = h + 'px';
      }
    });

    container.addEventListener('mouseleave', function () {
      inside = false;
      activeItem = null;
      reticle.classList.remove('is-visible', 'can-glide');
    });
  }

  function initReticles(root) {
    var scope = root || document;
    var navs = scope.querySelectorAll('.t-nav');
    for (var n = 0; n < navs.length; n++) {
      attachReticle(navs[n], 'a');
    }
    var wraps = scope.querySelectorAll('.table-wrap');
    for (var w = 0; w < wraps.length; w++) {
      attachReticle(wraps[w], 'tbody tr');
    }
    var tLists = scope.querySelectorAll('.today-list');
    for (var t = 0; t < tLists.length; t++) {
      attachReticle(tLists[t], '.today-row');
    }
    var wLists = scope.querySelectorAll('.well-list');
    for (var l = 0; l < wLists.length; l++) {
      attachReticle(wLists[l], '.well-row');
    }
  }

  function tracePanel(panelEl) {
    if (!panelEl || !motionAllowed()) return;
    var svg = panelEl.querySelector(':scope > .panel-trace-svg');
    var rect = svg ? svg.querySelector('.panel-trace-rect') : null;
    if (!svg) {
      svg = document.createElementNS(SVG_NS, 'svg');
      svg.setAttribute('class', 'panel-trace-svg');
      svg.setAttribute('aria-hidden', 'true');
      rect = document.createElementNS(SVG_NS, 'rect');
      rect.setAttribute('class', 'panel-trace-rect');
      rect.setAttribute('x', '0');
      rect.setAttribute('y', '0');
      rect.setAttribute('width', '100%');
      rect.setAttribute('height', '100%');
      rect.setAttribute('rx', '12');
      rect.setAttribute('pathLength', '100');
      svg.appendChild(rect);
      panelEl.appendChild(svg);
    }
    if (!rect) return;
    rect.classList.remove('is-tracing');
    void rect.getBoundingClientRect();
    rect.classList.add('is-tracing');
  }

  window.QuiverMotion = {
    motionAllowed: motionAllowed,
    setOdometer: setOdometer,
    attachReticle: attachReticle,
    initReticles: initReticles,
    tracePanel: tracePanel
  };

  /* ---- 1. Light / Dark Theme Persistence (localStorage + Cookie) ---- */
  function persistTheme(theme) {
    var clean = theme === 'dark' ? 'dark' : 'light';
    document.documentElement.setAttribute('data-theme', clean);
    try { localStorage.setItem('quiver_theme', clean); } catch (err) {}
    try { document.cookie = 'quiver_theme=' + clean + '; path=/; max-age=31536000; SameSite=Lax'; } catch (err2) {}
  }

  function currentTheme() {
    return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
  }

  function initSavedTheme() {
    try {
      var stored = localStorage.getItem('quiver_theme');
      if (stored === 'dark' || stored === 'light') {
        persistTheme(stored);
      }
    } catch (err) {}
  }

  function syncThemeButtons() {
    var isDark = currentTheme() === 'dark';
    var btns = document.querySelectorAll('[data-theme-toggle]');
    for (var i = 0; i < btns.length; i++) {
      btns[i].setAttribute('aria-pressed', isDark ? 'true' : 'false');
      btns[i].textContent = isDark ? '☀ Light' : '☾ Dark';
      btns[i].title = isDark ? 'Switch to light theme' : 'Switch to dark theme';
    }
  }

  document.addEventListener('click', function (e) {
    var toggle = e.target.closest('[data-theme-toggle]');
    if (!toggle) return;
    var next = currentTheme() === 'dark' ? 'light' : 'dark';
    persistTheme(next);
    syncThemeButtons();
  });

  /* ---- 2. Segmented Tabs (Instant Panel Swap, Crisp Pill Slider) ---- */
  function syncPillGroup(group) {
    if (!group) return;
    var slider = group.querySelector('.pill-tabs__slider');
    var active = group.querySelector('.pill-tab[aria-selected="true"], .pill-tab[aria-current="page"]');
    if (!slider || !active) return;
    slider.style.width = active.offsetWidth + 'px';
    slider.style.transform = 'translateX(' + (active.offsetLeft - slider.offsetLeft) + 'px)';
  }

  function syncAllPills() {
    var groups = document.querySelectorAll('[data-pill-group]');
    for (var i = 0; i < groups.length; i++) {
      syncPillGroup(groups[i]);
    }
  }

  document.addEventListener('click', function (e) {
    var tab = e.target.closest('.pill-tab[data-tab-target]');
    if (!tab) return;
    var group = tab.closest('[data-pill-group]');
    var targetId = tab.getAttribute('data-tab-target');
    if (!group || !targetId) return;

    var tabs = group.querySelectorAll('.pill-tab[data-tab-target]');
    for (var i = 0; i < tabs.length; i++) {
      var isMatch = tabs[i] === tab;
      tabs[i].setAttribute('aria-selected', isMatch ? 'true' : 'false');
      var panelId = tabs[i].getAttribute('data-tab-target');
      var panel = panelId ? document.getElementById(panelId) : null;
      if (panel) {
        panel.hidden = !isMatch;
      }
    }
    syncPillGroup(group);
  });

  function activateTabForTarget(id) {
    if (!id) return;
    var btn = document.querySelector('.pill-tab[data-tab-target="' + id + '"]');
    if (btn) btn.click();
  }

  /* ---- 3. Password Show / Hide Button ---- */
  document.addEventListener('click', function (e) {
    var pwBtn = e.target.closest('[data-toggle-pw]');
    if (!pwBtn) return;
    var fieldId = pwBtn.getAttribute('data-toggle-pw');
    var input = fieldId ? document.getElementById(fieldId) : null;
    if (!input) return;
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    pwBtn.textContent = show ? 'Hide' : 'Show';
    pwBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
  });

  /* ---- 4. Multi-Step Form Wizard (Progressive Enhancement) ---- */
  function initSteppedForms() {
    var wizards = document.querySelectorAll('[data-step-form]');
    for (var i = 0; i < wizards.length; i++) {
      (function (wiz) {
        wiz.classList.add('js-stepped');
        var steps = wiz.querySelectorAll('.form-step');
        var total = steps.length;
        var labelEl = wiz.querySelector('[data-step-label]');
        var pctEl = wiz.querySelector('[data-step-pct]');
        var fillEl = wiz.querySelector('[data-step-fill]');

        function showStep(num, focusFirst) {
          for (var s = 0; s < steps.length; s++) {
            var idx = Number(steps[s].getAttribute('data-step') || (s + 1));
            var active = idx === num;
            steps[s].classList.toggle('is-active', active);
            if (active) {
              var title = steps[s].getAttribute('data-step-title') || '';
              var pct = Math.round((num / total) * 100) + '%';
              if (labelEl) labelEl.textContent = 'Step ' + num + ' of ' + total + (title ? ' · ' + title : '');
              if (pctEl) pctEl.textContent = pct;
              if (fillEl) fillEl.style.width = pct;
              if (focusFirst) {
                var firstInput = steps[s].querySelector('input, select, textarea');
                if (firstInput) firstInput.focus();
              }
            }
          }
        }

        var initialStep = Number(wiz.getAttribute('data-initial-step') || '1');
        showStep(initialStep, false);

        wiz.addEventListener('click', function (ev) {
          var navBtn = ev.target.closest('[data-goto-step]');
          if (!navBtn) return;
          var targetStep = Number(navBtn.getAttribute('data-goto-step'));
          var currentEl = wiz.querySelector('.form-step.is-active');
          var currentNum = currentEl ? Number(currentEl.getAttribute('data-step') || '1') : 1;

          if (targetStep > currentNum && currentEl) {
            var reqs = currentEl.querySelectorAll('input[required], select[required], textarea[required]');
            for (var r = 0; r < reqs.length; r++) {
              if (!reqs[r].checkValidity()) {
                reqs[r].reportValidity();
                return;
              }
            }
          }
          showStep(targetStep, true);
        });
      })(wizards[i]);
    }
  }

  /* ---- 5. Live Password Rule Chips ---- */
  function initPasswordHints() {
    var regPw = document.getElementById('reg_password');
    var regCf = document.getElementById('reg_confirm');
    var chipLen = document.getElementById('pw-chip-len');
    var chipMatch = document.getElementById('pw-chip-match');
    if (!regPw || !chipLen) return;

    function updateChips() {
      var lenOk = regPw.value.length >= 10;
      chipLen.classList.toggle('is-met', lenOk);
      chipLen.textContent = lenOk
        ? '✓ 10+ characters'
        : '○ At least 10 characters (' + regPw.value.length + '/10)';

      if (regCf && chipMatch) {
        var matchOk = regCf.value.length > 0 && regPw.value === regCf.value;
        chipMatch.classList.toggle('is-met', matchOk);
        chipMatch.textContent = matchOk ? '✓ Passwords match' : '○ Both passwords match';
      }
    }
    regPw.addEventListener('input', updateChips);
    if (regCf) regCf.addEventListener('input', updateChips);
  }

  /* ---- 6. Copy Button with Tactile Detent + Inline SVG Stroke-Draw Receipt ---- */
  function enhanceCopyButton(btn) {
    if (!btn || btn.getAttribute('data-copy-ready') === '1') return;
    var origLabel = (btn.textContent || '').trim() || 'Copy';
    btn.setAttribute('data-copy-ready', '1');
    btn.setAttribute('data-orig-label', origLabel);
    btn.textContent = '';

    var svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('class', 'copy-icon');
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.7');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');

    var clipRect = document.createElementNS(SVG_NS, 'rect');
    clipRect.setAttribute('data-copy-clip', '1');
    clipRect.setAttribute('x', '4');
    clipRect.setAttribute('y', '3');
    clipRect.setAttribute('width', '8');
    clipRect.setAttribute('height', '10');
    clipRect.setAttribute('rx', '1.5');

    var checkPath = document.createElementNS(SVG_NS, 'path');
    checkPath.setAttribute('class', 'copy-check-path');
    checkPath.setAttribute('data-copy-check', '1');
    checkPath.setAttribute('pathLength', '1');
    checkPath.setAttribute('d', 'M3.2 8.4L6.4 11.6L12.8 4.4');
    checkPath.style.display = 'none';

    svg.appendChild(clipRect);
    svg.appendChild(checkPath);

    var labelSpan = document.createElement('span');
    labelSpan.setAttribute('data-copy-label', '1');
    labelSpan.textContent = origLabel;

    btn.appendChild(svg);
    btn.appendChild(labelSpan);
  }

  function initCopyButtons() {
    var btns = document.querySelectorAll('[data-copy-text], [data-copy]');
    for (var i = 0; i < btns.length; i++) {
      enhanceCopyButton(btns[i]);
    }
  }

  document.addEventListener('click', function (e) {
    var copyBtn = e.target.closest('[data-copy-text], [data-copy]');
    if (!copyBtn || copyBtn.disabled) return;
    var val = copyBtn.getAttribute('data-copy-text') || copyBtn.getAttribute('data-copy') || '';
    if (!val || !navigator.clipboard || !navigator.clipboard.writeText) return;

    enhanceCopyButton(copyBtn);
    var origLabel = copyBtn.getAttribute('data-orig-label') || 'Copy';
    var clipEl = copyBtn.querySelector('[data-copy-clip]');
    var checkEl = copyBtn.querySelector('[data-copy-check]');
    var labelEl = copyBtn.querySelector('[data-copy-label]');

    if (!copyBtn.style.minWidth) {
      copyBtn.style.minWidth = copyBtn.offsetWidth + 'px';
    }

    navigator.clipboard.writeText(val).then(function () {
      if (copyBtn._copyTimer) {
        window.clearTimeout(copyBtn._copyTimer);
      }
      if (clipEl) clipEl.style.display = 'none';
      if (checkEl) {
        checkEl.style.display = '';
        checkEl.classList.remove('is-drawn', 'is-instant');
        if (motionAllowed()) {
          requestAnimationFrame(function () {
            requestAnimationFrame(function () {
              checkEl.classList.add('is-drawn');
            });
          });
        } else {
          checkEl.classList.add('is-instant');
        }
      }
      if (labelEl) labelEl.textContent = 'Copied';

      copyBtn._copyTimer = window.setTimeout(function () {
        if (checkEl) {
          checkEl.style.display = 'none';
          checkEl.classList.remove('is-drawn', 'is-instant');
        }
        if (clipEl) clipEl.style.display = '';
        if (labelEl) labelEl.textContent = origLabel;
        copyBtn.style.minWidth = '';
      }, 1500);
    });
  });

  /* ---- 7. Admin Directory Reset Target + Hash Panel Perimeter Trace ---- */
  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
      return;
    }

    var resetLink = e.target.closest('a[data-reset-user]');
    if (resetLink) {
      var resetPanel = document.getElementById('reset');
      var resetInput = document.getElementById('reset_username');
      if (resetPanel && resetInput) {
        e.preventDefault();
        var user = resetLink.getAttribute('data-reset-user') || '';
        var href = resetLink.getAttribute('href');
        if (href && window.history && window.history.replaceState) {
          window.history.replaceState(null, '', href);
        }

        var allRows = document.querySelectorAll('tr[data-account-user]');
        for (var i = 0; i < allRows.length; i++) {
          var rowUser = allRows[i].getAttribute('data-account-user') || '';
          allRows[i].classList.toggle('is-selected', rowUser.toLowerCase() === user.toLowerCase());
        }

        var eyebrow = document.getElementById('reset-eyebrow');
        if (eyebrow) {
          eyebrow.textContent = 'Selected account · @' + user;
          eyebrow.classList.add('panel__eyebrow--active');
        }
        resetPanel.classList.add('panel--focus');
        var submitBtn = document.getElementById('reset-submit-btn');
        if (submitBtn) submitBtn.classList.add('btn--primary');

        resetInput.value = user;

        var rect = resetPanel.getBoundingClientRect();
        if (rect.top < 0 || rect.bottom > window.innerHeight) {
          resetPanel.scrollIntoView({ behavior: motionAllowed() ? 'smooth' : 'auto', block: 'nearest' });
        }
        try {
          resetInput.focus({ preventScroll: true });
        } catch (err) {
          resetInput.focus();
        }
        tracePanel(resetPanel);
        return;
      }
    }

    var hashLink = e.target.closest('a[href^="#"]');
    if (hashLink) {
      var hash = hashLink.getAttribute('href') || '';
      if (hash.length > 1) {
        var targetEl = document.getElementById(hash.slice(1));
        if (targetEl && (targetEl.classList.contains('panel') || targetEl.classList.contains('join-card'))) {
          tracePanel(targetEl);
        }
      }
    }
  });

  /* ---- 8. Close <details class="row-more"> on outside click or Escape ---- */
  document.addEventListener('click', function (e) {
    var openMenus = document.querySelectorAll('details.row-more[open]');
    for (var i = 0; i < openMenus.length; i++) {
      if (!openMenus[i].contains(e.target)) {
        openMenus[i].removeAttribute('open');
      }
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      var openMenus = document.querySelectorAll('details.row-more[open]');
      for (var i = 0; i < openMenus.length; i++) {
        openMenus[i].removeAttribute('open');
      }
    }
  });

  /* ---- 9. Global [data-confirm] Submit Guard & [data-autosubmit] Selects ---- */
  document.addEventListener('change', function (e) {
    if (e.target && e.target.matches && e.target.matches('[data-autosubmit]') && e.target.form) {
      e.target.form.submit();
    }
  });

  document.addEventListener('submit', function (e) {
    if (e.defaultPrevented || e._quiverConfirmed) return;
    var submitterMsg = e.submitter && e.submitter.getAttribute ? e.submitter.getAttribute('data-confirm') : null;
    var formMsg = e.target && e.target.getAttribute ? e.target.getAttribute('data-confirm') : null;
    var msg = submitterMsg || formMsg;
    if (msg) {
      e._quiverConfirmed = true;
      if (!window.confirm(msg)) {
        e.preventDefault();
      }
    }
  });

  /* ---- 10. Frame-1 Settled Progress Bars (Zero Page-Load Animation) ---- */
  function initProgressBars() {
    var bars = document.querySelectorAll('.progress-fill[data-fill-pct]');
    for (var i = 0; i < bars.length; i++) {
      bars[i].style.width = bars[i].getAttribute('data-fill-pct') + '%';
    }
  }

  initSavedTheme();
  syncThemeButtons();
  initSteppedForms();
  initPasswordHints();
  initCopyButtons();
  syncAllPills();
  initProgressBars();
  initReticles(document);

  if (window.location.hash) {
    var h = window.location.hash.slice(1);
    if (h === 'register') activateTabForTarget('panel-register');
    if (h === 'reset') activateTabForTarget('panel-reset');
  }

  window.addEventListener('resize', syncAllPills);
  window.addEventListener('load', syncAllPills);
})();
