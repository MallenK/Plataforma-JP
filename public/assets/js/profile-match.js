/**
 * «Ya existe un perfil con estos datos»: aviso en vivo mientras se escribe. Solo informa.
 *
 * Marcado:
 *   <div data-match="alumno|externo" data-csrf-name="…" data-csrf="…">
 *     <input data-match-field="name|first_name|last_name|email|phone|guardian_phone|birth_date">
 *     <div data-match-panel></div>   (opcional: si falta, se añade al principio)
 *   </div>
 *
 * Pregunta a POST /personas/coincidencias. JPMatch.refreshAll() si se vacían campos por código.
 */
(function () {
    'use strict';

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function fieldsOf(root) {
        var out = {};
        [].forEach.call(root.querySelectorAll('[data-match-field]'), function (el) {
            var v = String(el.value || '').trim();
            if (v !== '') out[el.getAttribute('data-match-field')] = v;
        });
        return out;
    }

    /** Mismo criterio que el servidor (ProfileMatchService::isSearchable), para no preguntar de más. */
    function searchable(f) {
        var name = (f.name || ((f.first_name || '') + ' ' + (f.last_name || ''))).trim();
        var phone = function (v) { return String(v || '').replace(/\D/g, '').length >= 9; };
        return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(f.email || '') || phone(f.phone) || phone(f.guardian_phone) || name.length >= 5;
    }

    function badge(m) {
        var b = m.kind === 'externo' ? ['EXTERNO', '#ede9fe', '#5b21b6']
            : m.status === 'inactive' ? ['INACTIVO', '#fee2e2', '#991b1b']
            : m.status === 'blocked' ? ['BLOQUEADO', '#fee2e2', '#991b1b']
            : ['ACTIVO', '#dcfce7', '#166534'];
        return '<span style="background:' + b[1] + ';color:' + b[2] + ';border-radius:999px;padding:1px 8px;font-size:10.5px;'
            + 'font-weight:800;letter-spacing:.03em;white-space:nowrap">' + b[0] + '</span>';
    }

    function kindLabel(m) {
        if (m.kind === 'equipo') return 'Cuenta del equipo';
        return m.kind === 'externo' ? 'Persona externa' : 'Alumno';
    }

    /** Qué conviene hacer, según dónde se está escribiendo. */
    function advice(m, context) {
        var byEmail = m.matched.indexOf('email') !== -1;
        var byName = m.matched.indexOf('nombre') !== -1;
        var off = m.status === 'inactive' || m.status === 'blocked';

        if (context === 'alumno') {
            if (m.kind === 'equipo') return 'Ese email ya es de una cuenta del equipo: usa otro.';
            if (m.kind === 'externo') return 'Si es la misma persona, conviértela en alumno desde su ficha: así conserva su historial.';
            if (byEmail) return 'Ese email ya está en uso: no se puede crear otro alumno con él.' + (off ? ' Reactívalo en lugar de crearlo.' : '');
            return off ? 'Si es la misma persona, reactívalo en lugar de crear otro.' : 'Comprueba que no sea la misma persona antes de crearlo.';
        }

        if (m.kind === 'equipo') return 'Ese email es de una cuenta del equipo.';
        if (m.kind === 'externo') {
            if (m.reuse) return 'Se usará su ficha: no se duplica.';
            if (!byName) return 'Comparte contacto con otra persona (¿familiar?): se creará una ficha aparte.';
            return 'Si es la misma persona, pon su mismo teléfono o email para no crear otra ficha.';
        }
        return off ? 'Es un alumno dado de baja. Si vuelve, mejor reactívalo que apuntarlo como externo.'
            : 'Ya es alumno: mejor añádelo como «Alumno registrado».';
    }

    function link(url, text) {
        return url ? ' <a href="' + esc(url) + '" target="_blank" rel="noopener" style="font-weight:700;color:inherit;text-decoration:underline;white-space:nowrap;margin-right:8px">'
            + esc(text) + '</a>' : '';
    }

    function html(matches, context) {
        if (!matches.length) {
            return '<div style="font-size:12px;color:#166534;margin:4px 0"><i class="bi bi-check-circle-fill me-1"></i>'
                + 'No hay ningún perfil guardado con estos datos.</div>';
        }
        var strong = matches.some(function (m) { return m.strong; });
        var off = matches.some(function (m) { return m.status === 'inactive' || m.status === 'blocked'; });
        var tone = off && strong ? ['#fef2f2', '#fca5a5', '#7f1d1d'] : strong ? ['#fff7ed', '#fdba74', '#7c2d12'] : ['#fefce8', '#fde68a', '#713f12'];

        return '<div role="alert" style="background:' + tone[0] + ';border:1px solid ' + tone[1] + ';color:' + tone[2]
            + ';border-radius:8px;padding:10px 14px;margin:4px 0;font-size:13px;line-height:1.45">'
            + '<div style="font-weight:700"><i class="bi bi-exclamation-triangle-fill me-2"></i>'
            + (strong ? 'Ya existe un perfil con estos datos' : 'Posible coincidencia') + '</div>'
            + matches.map(function (m) {
                return '<div style="margin-top:8px;padding-top:8px;border-top:1px solid ' + tone[1] + '">'
                    + '<div><strong>' + esc(m.name) + '</strong> · ' + kindLabel(m) + ' ' + (m.kind === 'equipo' && m.status === 'active' ? '' : badge(m)) + '</div>'
                    + (m.matched.length ? '<div style="font-size:12px;opacity:.85">Coincide: ' + esc(m.matched.join(', ')) + '</div>' : '')
                    + '<div style="font-size:12px">' + esc(advice(m, context))
                    + link(m.url, 'Ver ficha') + link(m.reactivate_url, 'Alumnos inactivos') + '</div></div>';
            }).join('') + '</div>';
    }

    var instances = [];

    function attach(root) {
        if (!root) return null;
        if (root._jpMatch) return root._jpMatch;

        var context = root.getAttribute('data-match') === 'externo' ? 'externo' : 'alumno';
        var panel = root.querySelector('[data-match-panel]');
        if (!panel) {
            panel = document.createElement('div');
            panel.setAttribute('data-match-panel', '');
            root.insertBefore(panel, root.firstChild);
        }
        panel.setAttribute('aria-live', 'polite');

        var token = root.getAttribute('data-csrf') || '';
        var timer = null, seq = 0, lastKey = '';

        function clear() { panel.innerHTML = ''; lastKey = ''; seq++; }

        function run() {
            var f = fieldsOf(root);
            if (!searchable(f)) { clear(); return; }
            var key = JSON.stringify(f);
            if (key === lastKey) return;
            lastKey = key;

            var body = new URLSearchParams(f);
            body.append(root.getAttribute('data-csrf-name'), token);
            var mine = ++seq;
            fetch('/personas/coincidencias', {
                method: 'POST', body: body, credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            })
                .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
                .then(function (d) {
                    if (d.csrf) token = d.csrf;
                    if (mine !== seq) return;
                    panel.innerHTML = html(d.matches || [], context);
                })
                .catch(function () { if (mine === seq) { panel.innerHTML = ''; lastKey = ''; } });
        }

        function refresh(delay) {
            clearTimeout(timer);
            timer = setTimeout(run, delay === undefined ? 350 : delay);
        }

        root.addEventListener('input', function (e) { if (e.target.hasAttribute('data-match-field')) refresh(); });
        root.addEventListener('change', function (e) { if (e.target.hasAttribute('data-match-field')) refresh(); });
        // La lista de externos vacía o rellena el borrador por código (sin eventos de entrada).
        root.addEventListener('click', function (e) {
            if (e.target.closest('[data-ex-save],[data-ex-edit],[data-ex-del]')) refresh(0);
        });
        root.addEventListener('keydown', function (e) { if (e.key === 'Enter') refresh(0); });

        var api = { refresh: refresh };
        root._jpMatch = api;
        instances.push(api);
        refresh(0);   // al volver de un error, los campos ya vienen rellenos
        return api;
    }

    function scan() { [].forEach.call(document.querySelectorAll('[data-match]'), attach); }

    window.JPMatch = {
        attach: attach, scan: scan, html: html, advice: advice, searchable: searchable,
        refreshAll: function () { instances.forEach(function (i) { i.refresh(0); }); }
    };

    // date-es.js convierte las fechas al cargar: se espera a que el documento esté listo.
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan);
    else scan();
})();
