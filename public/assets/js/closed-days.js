/**
 * Días y horarios cerrados (festivos). Un cierre AVISA, nunca bloquea ni cancela.
 *
 *  · JPClosed.load(months) + JPClosed.decorate(gridEl): pintan los cierres en los calendarios
 *    (celdas del mes con data-date, franjas con data-date + data-hour, cabeceras de semana/día).
 *  · JPClosed.watch({panel, collect, verb}): aviso al crear o mover una clase.
 *  · JPClosed.initManager({...}) / JPClosed.openManager(): ventana «Días cerrados»
 *    (marcado en app/Views/clases/_modal_closed_days.php; solo admin).
 */
(function () {
    'use strict';

    var MONTHS = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    var WDAYS = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];

    // ── Puras ────────────────────────────────────────────────────
    function pad(n) { return String(n).padStart(2, '0'); }
    function iso(y, m, d) { return y + '-' + pad(m) + '-' + pad(d); }
    function todayIso() { var n = new Date(); return iso(n.getFullYear(), n.getMonth() + 1, n.getDate()); }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /** '2026-12-24' → 'jue 24/12/2026' */
    function niceDate(d) {
        var p = String(d).split('-');
        if (p.length !== 3) return String(d);
        var w = new Date(+p[0], +p[1] - 1, +p[2]).getDay();
        return WDAYS[w] + ' ' + p[2] + '/' + p[1] + '/' + p[0];
    }

    function toMin(t) {
        var p = String(t).split(':');
        return (parseInt(p[0], 10) || 0) * 60 + (parseInt(p[1], 10) || 0);
    }

    /** Minutos [inicio, fin) de un cierre. Sin horas = día entero; fin 00:00 = medianoche. */
    function interval(c) {
        var from = c.start ? toMin(c.start) : 0;
        var to = c.end && c.end !== '00:00' ? toMin(c.end) : 1440;
        return [from, to];
    }

    /** ¿La franja de la hora `hour` (hour:00–hour+1:00) toca algún cierre? */
    function slotClosed(closures, hour) {
        var s = hour * 60, e = s + 60;
        return (closures || []).some(function (c) {
            var i = interval(c);
            return s < i[1] && i[0] < e;
        });
    }

    /** Texto de la etiqueta de un día: motivo, o «Cerrado», o el tramo si no es todo el día. */
    function dayTag(closures) {
        if (!closures || !closures.length) return null;
        var full = closures.some(function (c) { return c.full; });
        var reasons = closures.map(function (c) { return c.reason; }).filter(function (r, i, a) { return r && a.indexOf(r) === i; });
        var ranges = closures.map(function (c) { return c.label; }).join(', ');
        return {
            full: full,
            text: full ? (reasons[0] || 'Cerrado') : ranges,
            title: 'Cerrado ' + (full ? 'todo el día' : ranges) + (reasons.length ? ' · ' + reasons.join(', ') : '')
        };
    }

    /** Primer y último día que cubren los meses pedidos ([{y, m}]). */
    function monthsRange(months) {
        var keys = months.map(function (x) { return x.y * 12 + (x.m - 1); });
        var lo = Math.min.apply(null, keys), hi = Math.max.apply(null, keys);
        var ly = Math.floor(lo / 12), lm = (lo % 12) + 1;
        var hy = Math.floor(hi / 12), hm = (hi % 12) + 1;
        return { from: iso(ly, lm, 1), to: iso(hy, hm, new Date(hy, hm, 0).getDate()) };
    }

    function groupByDate(list) {
        var out = {};
        (list || []).forEach(function (c) { (out[c.date] = out[c.date] || []).push(c); });
        return out;
    }

    // ── Red ──────────────────────────────────────────────────────
    function getJson(url) {
        return fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) {
                if (!r.ok) throw new Error(r.status);
                return r.json();
            });
    }

    // ── Calendarios ──────────────────────────────────────────────
    var byDate = {};
    var loadSeq = 0;

    /** Nunca rechaza: si falla, el calendario se pinta sin cierres. */
    function load(months) {
        if (!months || !months.length) return Promise.resolve();
        var r = monthsRange(months);
        var mine = ++loadSeq;
        return getJson('/clases/api/cierres?from=' + r.from + '&to=' + r.to)
            .then(function (list) { if (mine === loadSeq) byDate = groupByDate(list); })
            .catch(function () { if (mine === loadSeq) byDate = {}; });
    }

    function setData(list) { byDate = groupByDate(list); }

    function tagElement(t) {
        var el = document.createElement('div');
        el.className = 'cal-closed-tag';
        el.title = t.title;
        el.innerHTML = '<i class="bi bi-lock-fill"></i> ' + esc(t.text);
        return el;
    }

    function decorate(grid) {
        if (!grid) return;
        injectCss();
        [].forEach.call(grid.querySelectorAll('[data-date]'), function (el) {
            var list = byDate[el.getAttribute('data-date')];
            if (!list) return;
            var t = dayTag(list);
            if (el.classList.contains('cal-hour-slot')) {
                if (slotClosed(list, parseInt(el.getAttribute('data-hour'), 10))) {
                    el.classList.add('cal-slot-closed');
                    el.title = t.title;
                }
                return;
            }
            if (el.classList.contains('cal-week-head')) {
                el.appendChild(tagElement(t));
                return;
            }
            el.classList.add(t.full ? 'cal-closed' : 'cal-closed-partial');
            var num = el.querySelector('.cal-day-num');
            el.insertBefore(tagElement(t), num ? num.nextSibling : el.firstChild);
        });
    }

    var cssDone = false;
    function injectCss() {
        if (cssDone || document.getElementById('jp-closed-css')) return;
        cssDone = true;
        var s = document.createElement('style');
        s.id = 'jp-closed-css';
        s.textContent =
            '.cal-cell.cal-closed{background:repeating-linear-gradient(135deg,#f1f5f9 0 7px,#e2e8f0 7px 14px)}' +
            '.cal-cell.cal-closed:hover{background:#e2e8f0}' +
            '.cal-cell.cal-closed-partial{box-shadow:inset 3px 0 0 #64748b}' +
            '.cal-closed-tag{font-size:10px;font-weight:700;color:#475569;background:#e2e8f0;border-radius:4px;padding:1px 5px;' +
            'margin-bottom:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;line-height:1.5;text-transform:none;letter-spacing:0}' +
            '.cal-week-head .cal-closed-tag{margin:2px 0 0;font-size:9.5px}' +
            '.cal-hour-slot.cal-slot-closed{background:repeating-linear-gradient(135deg,#f1f5f9 0 7px,#e2e8f0 7px 14px)}';
        document.head.appendChild(s);
    }

    // ── Aviso al crear / mover una clase ─────────────────────────
    function warningHtml(warnings, verb) {
        var lines = warnings.slice(0, 5).map(function (w) {
            return '<strong>' + esc(niceDate(w.date)) + '</strong> cerrado ' + esc(w.label) + (w.reason ? ' (' + esc(w.reason) + ')' : '');
        });
        if (warnings.length > 5) lines.push('y ' + (warnings.length - 5) + ' más…');
        return '<div role="alert" style="background:#fff7ed;border:1px solid #fdba74;color:#9a3412;border-radius:8px;'
            + 'padding:10px 14px;font-size:13px;line-height:1.5">'
            + '<i class="bi bi-exclamation-triangle-fill me-2"></i>Horario cerrado<br>' + lines.join('<br>')
            + '<div style="font-size:12px;margin-top:4px;opacity:.85">Puedes ' + esc(verb || 'crear la clase')
            + ' igualmente: quedará marcada en naranja.</div></div>';
    }

    function watch(cfg) {
        var timer = null, seq = 0;

        function paint(warnings) {
            var panel = cfg.panel;
            if (!panel) return;
            panel.innerHTML = warnings.length ? warningHtml(warnings, cfg.verb) : '';
            panel.classList.toggle('d-none', !warnings.length);
            if (typeof cfg.onChange === 'function') cfg.onChange(warnings);
        }
        function run() {
            var mine = ++seq;
            var params = cfg.collect();
            if (!params) { paint([]); return; }
            getJson('/clases/api/cierres/comprobar?' + params.toString())
                .then(function (d) { if (mine === seq) paint((d && d.warnings) || []); })
                .catch(function () { if (mine === seq) paint([]); });
        }
        return {
            refresh: function () { clearTimeout(timer); timer = setTimeout(run, 250); },
            reset: function () { seq++; clearTimeout(timer); paint([]); }
        };
    }

    // ── Ventana «Días cerrados» (admin) ──────────────────────────
    var mgr = null;

    function initManager(cfg) {
        var overlay = document.getElementById('cdModal');
        if (!overlay) return;
        injectCss();

        function $(id) { return document.getElementById(id); }
        var now = new Date();
        var state = {
            year: now.getFullYear(), month: now.getMonth() + 1,
            selected: {}, last: null, closures: {}, csrfHash: cfg.csrfHash, previewSeq: 0, timer: null, busy: false
        };

        function selectedDates() { return Object.keys(state.selected).sort(); }
        function mode() { var r = overlay.querySelector('input[name="cd-mode"]:checked'); return r ? r.value : 'day'; }

        function customError() {
            if (mode() !== 'custom') return '';
            var f = $('cd-from').value, t = $('cd-to').value;
            if (!f || !t) return 'Indica desde y hasta qué hora.';
            if (t !== '00:00' && t <= f) return '«Hasta» tiene que ser posterior a «desde».';
            return '';
        }

        function message(kind, text) {
            var el = $('cd-msg');
            el.textContent = text || '';
            el.className = text ? 'cd-msg cd-msg-' + kind : 'cd-msg d-none';
        }

        function renderPicker() {
            $('cd-month-label').textContent = MONTHS[state.month - 1] + ' ' + state.year;
            var offset = (new Date(state.year, state.month - 1, 1).getDay() + 6) % 7;
            var days = new Date(state.year, state.month, 0).getDate();
            var today = todayIso();
            var html = ['L', 'M', 'X', 'J', 'V', 'S', 'D'].map(function (d) { return '<span class="cd-wd">' + d + '</span>'; }).join('');
            for (var i = 0; i < offset; i++) html += '<span></span>';
            for (var day = 1; day <= days; day++) {
                var d = iso(state.year, state.month, day);
                var t = dayTag(state.closures[d]);
                var cls = 'cd-day' + (d === today ? ' cd-today' : '') + (state.selected[d] ? ' cd-sel' : '')
                    + (t ? (t.full ? ' cd-full' : ' cd-part') : '');
                html += '<button type="button" class="' + cls + '" data-cd-day="' + d + '"' + (d < today ? ' disabled' : '')
                    + ' aria-pressed="' + (state.selected[d] ? 'true' : 'false') + '"'
                    + ' aria-label="' + esc(niceDate(d) + (t ? ', ' + t.title : '')) + '"'
                    + (t ? ' title="' + esc(t.title) + '"' : '') + '>' + day + '</button>';
            }
            $('cd-grid').innerHTML = html;
        }

        function loadPickerMonth() {
            var r = monthsRange([{ y: state.year, m: state.month }]);
            var key = state.year * 12 + state.month;
            renderPicker();
            return getJson('/clases/api/cierres?from=' + r.from + '&to=' + r.to).then(function (list) {
                if (key !== state.year * 12 + state.month) return;
                var grouped = groupByDate(list);
                Object.keys(state.closures).forEach(function (d) { if (d >= r.from && d <= r.to) delete state.closures[d]; });
                Object.keys(grouped).forEach(function (d) { state.closures[d] = grouped[d]; });
                renderPicker();
            }).catch(function () { /* el selector sigue funcionando sin marcas */ });
        }

        function renderSelection() {
            var dates = selectedDates();
            var el = $('cd-selected');
            if (!dates.length) {
                el.innerHTML = '<span class="cd-muted">Toca los días en el calendario (con Mayús eliges un rango).</span>';
            } else {
                var shown = dates.slice(0, 6).map(function (d) { var p = d.split('-'); return p[2] + '/' + p[1]; }).join(', ');
                el.innerHTML = '<strong>' + dates.length + (dates.length === 1 ? ' día elegido' : ' días elegidos') + ':</strong> '
                    + esc(shown) + (dates.length > 6 ? '…' : '') + ' <button type="button" class="cd-link" data-cd-clear>Quitar selección</button>';
            }
            var save = $('cd-save');
            var missing = !dates.length ? 'Falta: elegir al menos un día.' : customError();
            save.setAttribute('aria-disabled', missing || state.busy ? 'true' : 'false');
            $('cd-hint').textContent = state.busy ? '' : missing;
            save.innerHTML = state.busy
                ? '<i class="bi bi-hourglass-split me-1"></i>Guardando…'
                : '<i class="bi bi-lock-fill me-1"></i>Cerrar ' + (dates.length > 1 ? dates.length + ' días' : (dates.length ? '1 día' : ''));
        }

        function preview() {
            clearTimeout(state.timer);
            var box = $('cd-preview');
            var mine = ++state.previewSeq;
            var dates = selectedDates();
            if (!dates.length || customError()) { box.className = 'd-none'; box.innerHTML = ''; return; }
            state.timer = setTimeout(function () {
                var q = new URLSearchParams();
                dates.forEach(function (d) { q.append('dates[]', d); });
                q.append('mode', mode());
                q.append('from', $('cd-from').value);
                q.append('to', $('cd-to').value);
                getJson('/clases/cierres/afectadas?' + q.toString()).then(function (res) {
                    if (mine !== state.previewSeq) return;
                    var list = (res && res.sessions) || [];
                    if (!list.length) {
                        box.className = 'cd-preview cd-preview-ok';
                        box.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>No hay clases programadas en lo que vas a cerrar.';
                        return;
                    }
                    box.className = 'cd-preview cd-preview-warn';
                    box.innerHTML = '<i class="bi bi-exclamation-triangle-fill me-1"></i><strong>'
                        + (list.length === 1 ? 'Hay 1 clase programada' : 'Hay ' + list.length + ' clases programadas')
                        + '</strong> en lo que vas a cerrar. No se cancelan: se marcarán en naranja.<ul>'
                        + list.slice(0, 8).map(function (s) {
                            return '<li><a href="/clases/' + s.id + '" target="_blank" rel="noopener">' + esc(niceDate(s.date)) + ' · '
                                + esc(s.start) + ' · ' + esc(s.title) + '</a></li>';
                        }).join('')
                        + (list.length > 8 ? '<li>y ' + (list.length - 8) + ' más…</li>' : '') + '</ul>';
                }).catch(function () { if (mine === state.previewSeq) { box.className = 'd-none'; } });
            }, 250);
        }

        function refreshForm() { message(); renderSelection(); preview(); }

        function loadList() {
            return getJson('/clases/api/cierres/proximos').then(function (res) {
                var el = $('cd-list');
                if (res && res.available === false) {
                    el.innerHTML = '<p class="cd-muted">Falta aplicar la migración de días cerrados en la base de datos.</p>';
                    return;
                }
                var items = (res && res.items) || [];
                if (!items.length) { el.innerHTML = '<p class="cd-muted">No hay ningún cierre programado.</p>'; return; }
                el.innerHTML = items.map(function (c) {
                    var what = c.full ? 'todo el día' : c.label;
                    return '<div class="cd-item"><span><strong>' + esc(niceDate(c.date)) + '</strong> · ' + esc(what)
                        + (c.reason ? ' · ' + esc(c.reason) : '') + '</span>'
                        + '<button type="button" class="cd-link" data-cd-reopen="' + c.id + '" data-cd-label="'
                        + esc(niceDate(c.date) + ' (' + what + ')') + '">Reabrir</button></div>';
                }).join('');
            }).catch(function () { $('cd-list').innerHTML = '<p class="cd-muted">No se pudo cargar la lista.</p>'; });
        }

        function post(url, fd) {
            fd.append(cfg.csrfName, state.csrfHash);
            return fetch(url, {
                method: 'POST', body: fd, credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).then(function (res) {
                return res.text().then(function (raw) {
                    var data = null;
                    try { data = JSON.parse(raw); } catch (e) { /* no era JSON */ }
                    if (data && data.csrf) state.csrfHash = data.csrf;
                    if (res.redirected || res.status === 401 || (res.status === 403 && !(data && data.error))) {
                        return { error: 'Tu sesión ha caducado. Recarga la página (F5); no se ha guardado nada.' };
                    }
                    return data || { error: 'El servidor ha respondido con un error (' + res.status + ').' };
                });
            }).catch(function () { return { error: 'No se pudo contactar con el servidor. No se ha guardado nada.' }; });
        }

        function afterChange() {
            state.closures = {};
            loadPickerMonth();
            loadList();
            preview();
            if (typeof cfg.onChange === 'function') cfg.onChange();
        }

        function save() {
            var dates = selectedDates();
            if (state.busy) return;
            if (!dates.length) { message('error', 'Elige al menos un día en el calendario.'); return; }
            var ce = customError();
            if (ce) { message('error', ce); $('cd-from').focus(); return; }

            var fd = new FormData();
            dates.forEach(function (d) { fd.append('dates[]', d); });
            fd.append('mode', mode());
            fd.append('from', $('cd-from').value);
            fd.append('to', $('cd-to').value);
            var reason = $('cd-reason').value;
            fd.append('reason', reason);
            state.busy = true;
            message();
            renderSelection();
            post('/clases/cierres', fd).then(function (data) {
                state.busy = false;
                if (!data.success) {
                    renderSelection();
                    if (window.handleApiError && window.handleApiError(data, 'cierres.store')) return;
                    message('error', data.error || 'No se pudo guardar.');
                    return;
                }
                // Solo se quita lo que se ha enviado: lo elegido mientras se guardaba no se pierde.
                dates.forEach(function (d) { delete state.selected[d]; });
                if ($('cd-reason').value === reason) $('cd-reason').value = '';
                renderPicker();
                renderSelection();
                var n = data.created, s = (data.skipped || []).length;
                var skippedText = s ? s + (s === 1 ? ' ya estaba cerrado.' : ' ya estaban cerrados.') : '';
                message('ok', n === 0
                    ? 'No se ha cambiado nada: ' + skippedText
                    : (n === 1 ? 'Cerrado 1 día.' : 'Cerrados ' + n + ' días.') + (s ? ' ' + skippedText : ''));
                afterChange();
            });
        }

        function reopen(id, label) {
            var ask = window.RadixUI && window.RadixUI.confirm
                ? window.RadixUI.confirm({ title: '¿Reabrir ' + label + '?', description: 'Volverá a estar disponible en el calendario.', confirmLabel: 'Reabrir', cancelLabel: 'Dejar cerrado' })
                : Promise.resolve(window.confirm('¿Reabrir ' + label + '?'));
            ask.then(function (ok) {
                if (!ok) return;
                post('/clases/cierres/' + id + '/reabrir', new FormData()).then(function (data) {
                    if (!data.success) { message('error', data.error || 'No se pudo reabrir.'); return; }
                    message('ok', 'Reabierto.');
                    afterChange();
                });
            });
        }

        function step(delta) {
            state.month += delta;
            if (state.month < 1) { state.month = 12; state.year--; }
            if (state.month > 12) { state.month = 1; state.year++; }
            loadPickerMonth();
        }

        function pick(date, range) {
            if (range && state.last && state.last !== date) {
                var a = state.last < date ? state.last : date;
                var b = state.last < date ? date : state.last;
                var p = a.split('-');
                var cur = new Date(+p[0], +p[1] - 1, +p[2]);
                for (var i = 0; i < 92; i++) {
                    var d = iso(cur.getFullYear(), cur.getMonth() + 1, cur.getDate());
                    if (d > b) break;
                    if (d >= todayIso()) state.selected[d] = true;
                    cur.setDate(cur.getDate() + 1);
                }
            } else if (state.selected[date]) {
                delete state.selected[date];
            } else {
                state.selected[date] = true;
            }
            state.last = date;
            renderPicker();
            refreshForm();
        }

        function close() { overlay.classList.add('d-none'); document.body.style.overflow = ''; }

        function open() {
            var n = new Date();
            state.year = n.getFullYear();
            state.month = n.getMonth() + 1;
            state.selected = {};
            state.last = null;
            state.closures = {};
            overlay.querySelector('input[name="cd-mode"][value="day"]').checked = true;
            $('cd-custom').classList.add('d-none');
            $('cd-reason').value = '';
            overlay.classList.remove('d-none');
            document.body.style.overflow = 'hidden';
            refreshForm();
            loadPickerMonth();
            loadList();
        }

        overlay.addEventListener('click', function (e) {
            if (e.target === overlay || e.target.closest('[data-cd-close]')) { close(); return; }
            var day = e.target.closest('[data-cd-day]');
            if (day) { if (!day.disabled) pick(day.getAttribute('data-cd-day'), e.shiftKey); return; }
            if (e.target.closest('[data-cd-prev]')) { step(-1); return; }
            if (e.target.closest('[data-cd-next]')) { step(1); return; }
            if (e.target.closest('[data-cd-clear]')) { state.selected = {}; state.last = null; renderPicker(); refreshForm(); return; }
            var re = e.target.closest('[data-cd-reopen]');
            if (re) { reopen(re.getAttribute('data-cd-reopen'), re.getAttribute('data-cd-label')); return; }
            if (e.target.closest('#cd-save')) save();
        });
        overlay.addEventListener('change', function (e) {
            if (e.target.name === 'cd-mode') $('cd-custom').classList.toggle('d-none', mode() !== 'custom');
            if (e.target.name === 'cd-mode' || e.target.id === 'cd-from' || e.target.id === 'cd-to') refreshForm();
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !overlay.classList.contains('d-none')) close();
        });

        mgr = { open: open, close: close };
    }

    window.JPClosed = {
        load: load, decorate: decorate, setData: setData, watch: watch, warningHtml: warningHtml,
        initManager: initManager, openManager: function () { if (mgr) mgr.open(); },
        interval: interval, slotClosed: slotClosed, dayTag: dayTag, monthsRange: monthsRange, niceDate: niceDate
    };
})();
