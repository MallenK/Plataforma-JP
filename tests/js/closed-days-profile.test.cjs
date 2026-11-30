/**
 * Test de public/assets/js/closed-days.js (días cerrados) y profile-match.js (perfil ya existente).
 *   node tests/js/closed-days-profile.test.cjs     (sale con 2 si no hay jsdom)
 */
'use strict';
const fs = require('fs');
const path = require('path');
let JSDOM;
try { JSDOM = require('jsdom').JSDOM; } catch (e) { console.error('SKIP: jsdom no disponible'); process.exit(2); }

const ROOT = path.join(__dirname, '..', '..');
const JS = (f) => fs.readFileSync(path.join(ROOT, 'public', 'assets', 'js', f), 'utf8');
let fails = 0;
const ok = (c, m) => { if (!c) { fails++; console.error('FALLO: ' + m); } else { console.log('ok  ' + m); } };
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

function page(html, scripts, fetchImpl) {
    const dom = new JSDOM('<!doctype html><html><head></head><body>' + html + '</body></html>',
        { runScripts: 'outside-only', pretendToBeVisual: true, url: 'http://localhost/' });
    dom.window.fetch = fetchImpl;
    scripts.forEach((s) => dom.window.eval(JS(s)));
    return dom;
}
const json = (data) => Promise.resolve({
    ok: true, status: 200, redirected: false,
    json: () => Promise.resolve(data), text: () => Promise.resolve(JSON.stringify(data)),
});

(async () => {
    // ── Calendario ──────────────────────────────────────────
    const full = { id: 1, date: '2026-12-24', start: null, end: null, full: true, label: 'todo el día', reason: 'Nochebuena' };
    const aft = { id: 2, date: '2026-12-31', start: '14:00', end: '00:00', full: false, label: 'desde las 14:00', reason: '<b>x</b>' };
    const urls = [];
    const dom = page(
        '<div id="g">' +
        '<div class="cal-cell" data-date="2026-12-24"><div class="cal-day-num">24</div></div>' +
        '<div class="cal-cell" data-date="2026-12-31"><div class="cal-day-num">31</div></div>' +
        '<div class="cal-cell" data-date="2026-12-23"><div class="cal-day-num">23</div></div>' +
        '<div class="cal-week-head" data-date="2026-12-24"></div>' +
        '<div class="cal-hour-slot" data-date="2026-12-31" data-hour="13"></div>' +
        '<div class="cal-hour-slot" data-date="2026-12-31" data-hour="14"></div>' +
        '</div>',
        ['closed-days.js'], (u) => { urls.push(u); return json([full, aft]); });
    const w = dom.window, d = w.document, C = w.JPClosed;

    ok(C.slotClosed([aft], 14) && C.slotClosed([aft], 23) && !C.slotClosed([aft], 13), 'franja de tarde: desde las 14');
    ok(C.slotClosed([full], 0), 'día completo cierra todas las franjas');
    ok(JSON.stringify(C.monthsRange([{ y: 2027, m: 1 }, { y: 2026, m: 12 }])) === '{"from":"2026-12-01","to":"2027-01-31"}', 'rango de meses cruzando año');

    await C.load([{ y: 2026, m: 12 }]);
    ok(urls[0] === '/clases/api/cierres?from=2026-12-01&to=2026-12-31', 'pide los cierres del mes: ' + urls[0]);
    C.decorate(d.getElementById('g'));
    const cells = d.querySelectorAll('.cal-cell');
    ok(cells[0].classList.contains('cal-closed') && /Nochebuena/.test(cells[0].textContent), 'día completo marcado con su motivo');
    ok(cells[1].classList.contains('cal-closed-partial') && /desde las 14:00/.test(cells[1].textContent), 'cierre parcial marcado');
    ok(!cells[1].querySelector('b'), 'el motivo no inyecta HTML');
    ok(!cells[2].classList.contains('cal-closed') && !cells[2].querySelector('.cal-closed-tag'), 'un día abierto no se marca');
    ok(!!d.querySelector('.cal-week-head .cal-closed-tag'), 'cabecera de semana marcada');
    const slots = d.querySelectorAll('.cal-hour-slot');
    ok(!slots[0].classList.contains('cal-slot-closed') && slots[1].classList.contains('cal-slot-closed'), 'solo la franja cerrada');

    // Fallo de red: no rechaza y no pinta nada
    w.fetch = () => Promise.reject(new Error('sin red'));
    await C.load([{ y: 2026, m: 12 }]);
    ok(true, 'load() no rechaza sin red');

    // ── Aviso al crear clase ────────────────────────────────
    const d2 = page('<div id="p" class="d-none"></div>', ['closed-days.js'],
        () => json({ warnings: [{ date: '2026-12-24', label: 'todo el día', reason: 'Nochebuena' }] }));
    const panel = d2.window.document.getElementById('p');
    const watch = d2.window.JPClosed.watch({ panel, collect: () => new d2.window.URLSearchParams('session_date=2026-12-24') });
    watch.refresh();
    await wait(320);
    ok(!panel.classList.contains('d-none') && /jue 24\/12\/2026/.test(panel.textContent) && /igualmente/.test(panel.textContent),
        'aviso con fecha y «puedes crear igualmente»');
    watch.reset();
    ok(panel.classList.contains('d-none') && panel.innerHTML === '', 'reset() limpia el aviso');

    // ── Ventana de administración ───────────────────────────
    const modal = fs.readFileSync(path.join(ROOT, 'app', 'Views', 'clases', '_modal_closed_days.php'), 'utf8')
        .replace(/<\?php[\s\S]*?\?>/g, '').replace(/<style>[\s\S]*?<\/style>/g, '');
    const posts = [];
    const d3 = page(modal, ['closed-days.js'], (u, o) => {
        if (o && o.method === 'POST') { posts.push([u, o.body]); return json({ success: true, created: 1, skipped: [], csrf: 't2' }); }
        if (/afectadas/.test(u)) return json({ sessions: [{ id: 5, title: 'Tecnificación', date: '2099-01-01', start: '18:00' }] });
        if (/proximos/.test(u)) return json({ available: true, items: [] });
        return json([]);
    });
    const w3 = d3.window, doc = w3.document;
    let changed = 0;
    w3.JPClosed.initManager({ csrfName: 'jp_csrf_token', csrfHash: 't1', onChange: () => changed++ });
    w3.JPClosed.openManager();
    await wait(20);
    const save = doc.getElementById('cd-save');
    ok(!doc.getElementById('cdModal').classList.contains('d-none'), 'la ventana se abre');
    ok(save.getAttribute('aria-disabled') === 'true' && /elegir al menos un día/.test(doc.getElementById('cd-hint').textContent), 'sin días: botón apagado y dice qué falta');
    save.click();
    ok(posts.length === 0, 'sin días no envía nada');

    const day = Array.from(doc.querySelectorAll('[data-cd-day]')).find((b) => !b.disabled);
    const date = day.getAttribute('data-cd-day');
    day.click();
    await wait(320);
    ok(save.getAttribute('aria-disabled') === 'false' && /Cerrar 1 día/.test(save.textContent), 'con un día el botón se activa');
    ok(/1 clase programada/.test(doc.getElementById('cd-preview').textContent) && /naranja/.test(doc.getElementById('cd-preview').textContent), 'previsualiza las clases afectadas');

    const custom = doc.querySelector('input[name="cd-mode"][value="custom"]');
    custom.checked = true;
    custom.dispatchEvent(new w3.Event('change', { bubbles: true }));
    ok(!doc.getElementById('cd-custom').classList.contains('d-none') && save.getAttribute('aria-disabled') === 'true', 'horas concretas pide desde/hasta');
    doc.getElementById('cd-from').value = '16:00';
    doc.getElementById('cd-to').value = '18:00';
    doc.getElementById('cd-to').dispatchEvent(new w3.Event('change', { bubbles: true }));
    doc.getElementById('cd-reason').value = 'Torneo';
    save.click();
    await wait(30);
    ok(posts.length === 1 && posts[0][0] === '/clases/cierres', 'envía el cierre');
    const fd = posts[0][1];
    ok(fd.get('dates[]') === date && fd.get('mode') === 'custom' && fd.get('from') === '16:00' && fd.get('to') === '18:00'
        && fd.get('reason') === 'Torneo' && fd.get('jp_csrf_token') === 't1', 'con los datos y el token CSRF');
    ok(/Cerrado 1 día/.test(doc.getElementById('cd-msg').textContent) && changed === 1, 'confirma y refresca el calendario');

    // ── Perfil ya existente ─────────────────────────────────
    const asked = [];
    const inactive = { kind: 'alumno', name: 'Marc <i>Puig</i>', status: 'inactive', matched: ['email'], strong: true, reuse: false, url: '/alumnos/9', reactivate_url: '/alumnos/inactivos' };
    const d4 = page(
        '<form data-match="alumno" data-csrf-name="jp_csrf_token" data-csrf="abc">' +
        '<input data-match-field="name"><input data-match-field="email"><div data-match-panel></div></form>',
        ['profile-match.js'], (u, o) => { asked.push([u, o.body.toString()]); return json({ matches: /marc%40/.test(o.body.toString()) ? [inactive] : [] }); });
    const w4 = d4.window, p4 = w4.document.querySelector('[data-match-panel]');
    const type = async (field, v) => {
        const el = w4.document.querySelector('[data-match-field="' + field + '"]');
        el.value = v;
        el.dispatchEvent(new w4.Event('input', { bubbles: true }));
        await wait(420);
    };
    await wait(20);
    await type('name', 'Ma');
    ok(asked.length === 0 && p4.innerHTML === '', 'con dos letras no pregunta');
    await type('email', 'marc@example.com');
    ok(asked.length === 1 && asked[0][0] === '/personas/coincidencias' && /jp_csrf_token=abc/.test(asked[0][1]), 'pregunta por POST con CSRF');
    ok(/Ya existe un perfil/.test(p4.textContent) && /INACTIVO/.test(p4.textContent) && /Reactívalo/.test(p4.textContent), 'avisa: ya existe y está inactivo');
    ok(!!p4.querySelector('a[href="/alumnos/9"]') && !!p4.querySelector('a[href="/alumnos/inactivos"]'), 'enlaces a la ficha y a inactivos');
    ok(!p4.querySelector('i:not(.bi)'), 'el nombre no inyecta HTML');
    await type('email', 'otra@example.com');
    ok(/No hay ningún perfil/.test(p4.textContent), 'sin coincidencias lo dice');
    await type('email', '');
    await type('name', '');
    ok(p4.innerHTML === '', 'al vaciar los campos desaparece');

    const M = w4.JPMatch;
    ok(/Se usará su ficha/.test(M.advice({ kind: 'externo', matched: ['nombre', 'teléfono'], reuse: true }, 'externo')), 'externo reutilizable');
    ok(/familiar/.test(M.advice({ kind: 'externo', matched: ['teléfono'], reuse: false }, 'externo')), 'mismo teléfono, otro nombre');
    ok(/Alumno registrado/.test(M.advice({ kind: 'alumno', status: 'active', matched: ['nombre'] }, 'externo')), 'ya es alumno activo');
    ok(/baja/.test(M.advice({ kind: 'alumno', status: 'inactive', matched: ['nombre'] }, 'externo')), 'alumno dado de baja');

    if (fails) { console.error(fails + ' fallo(s)'); process.exit(1); }
    console.log('TODO OK');
    process.exit(0);
})();
