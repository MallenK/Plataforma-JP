<?php
/**
 * Ventana «Días cerrados» (festivos). Solo admin/superadmin. La mueve public/assets/js/closed-days.js.
 * Se usa en /clases y en el dashboard.
 */
?>
<div id="cdModal" class="cd-overlay d-none">
    <div class="cd-modal" role="dialog" aria-modal="true" aria-labelledby="cd-title">
        <div class="cd-head">
            <span id="cd-title"><i class="bi bi-calendar-x-fill me-2" style="color:var(--accent)"></i>Días cerrados</span>
            <button type="button" class="cd-x" data-cd-close aria-label="Cerrar ventana"><i class="bi bi-x-lg"></i></button>
        </div>

        <div class="cd-body">
            <div class="cd-cols">
                <div>
                    <div class="cd-label">1 · Elige los días</div>
                    <div class="cd-nav">
                        <button type="button" data-cd-prev aria-label="Mes anterior"><i class="bi bi-chevron-left"></i></button>
                        <strong id="cd-month-label"></strong>
                        <button type="button" data-cd-next aria-label="Mes siguiente"><i class="bi bi-chevron-right"></i></button>
                    </div>
                    <div id="cd-grid" class="cd-grid"></div>
                    <div id="cd-selected" class="cd-selected"></div>
                </div>

                <div>
                    <div class="cd-label">2 · ¿Qué se cierra?</div>
                    <div class="cd-modes">
                        <label><input type="radio" name="cd-mode" value="day" checked><span>Todo el día</span></label>
                        <label><input type="radio" name="cd-mode" value="morning"><span>Mañana <small>hasta las 14:00</small></span></label>
                        <label><input type="radio" name="cd-mode" value="afternoon"><span>Tarde <small>desde las 14:00</small></span></label>
                        <label><input type="radio" name="cd-mode" value="custom"><span>Horas concretas</span></label>
                    </div>
                    <div id="cd-custom" class="cd-custom d-none">
                        <label>Desde <input type="time" id="cd-from" class="form-control-jp"></label>
                        <label>Hasta <input type="time" id="cd-to" class="form-control-jp"></label>
                    </div>

                    <label class="cd-label" for="cd-reason" style="margin-top:12px">3 · Motivo (opcional)</label>
                    <input type="text" id="cd-reason" class="form-control-jp" maxlength="150" placeholder="Ej.: Nochebuena">
                    <div class="cd-muted" style="margin-top:4px">Se verá en el calendario, también el de los alumnos.</div>
                </div>
            </div>

            <div id="cd-preview" class="d-none"></div>
            <div id="cd-msg" class="cd-msg d-none" role="status"></div>

            <div class="cd-actions">
                <span id="cd-hint" class="cd-muted"></span>
                <button type="button" class="btn-jp btn-jp-primary" id="cd-save">Cerrar</button>
            </div>

            <div class="cd-label" style="margin-top:18px">Cierres programados</div>
            <div id="cd-list" class="cd-list"><p class="cd-muted">Cargando…</p></div>
        </div>
    </div>
</div>

<style>
.cd-overlay { position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:1050;display:flex;align-items:center;justify-content:center;padding:12px; }
.cd-overlay.d-none { display:none; }
.cd-modal { background:var(--bg-card,#fff);border-radius:12px;width:min(720px,100%);max-height:calc(100dvh - 24px);display:flex;flex-direction:column;box-shadow:0 24px 60px rgba(15,23,42,.3); }
.cd-head { display:flex;justify-content:space-between;align-items:center;padding:14px 18px;border-bottom:1px solid var(--border);font-weight:700;color:var(--text-h); }
.cd-x { background:none;border:0;cursor:pointer;color:var(--text-muted);padding:8px;line-height:1; }
.cd-body { padding:16px 18px;overflow-y:auto; }
.cd-cols { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px; }
@media (max-width:640px) { .cd-cols { grid-template-columns:minmax(0,1fr); } }
.cd-label { display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--text-muted);margin-bottom:8px; }
.cd-nav { display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;color:var(--text-h);font-size:14px; }
.cd-nav button { background:var(--bg-app);border:1px solid var(--border);border-radius:8px;width:36px;height:32px;cursor:pointer;color:var(--text-h); }
.cd-grid { display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:3px;text-align:center; }
.cd-wd { font-size:10px;font-weight:700;color:var(--text-muted);padding:2px 0; }
.cd-day { height:36px;border:1px solid var(--border);background:var(--bg-card);color:var(--text-h);border-radius:7px;cursor:pointer;font-size:13px;font-weight:600; }
.cd-day:hover:not(:disabled) { border-color:var(--accent); }
.cd-day:disabled { opacity:.35;cursor:default; }
.cd-day.cd-today { border-color:var(--text-h); }
.cd-day.cd-full { background:repeating-linear-gradient(135deg,#f1f5f9 0 5px,#cbd5e1 5px 10px); }
.cd-day.cd-part { box-shadow:inset 0 -5px 0 #94a3b8; }
.cd-day.cd-sel { background:var(--accent);border-color:var(--accent);color:#fff;box-shadow:none; }
.cd-selected { font-size:12.5px;color:var(--text-h);margin-top:8px;min-height:20px; }
.cd-muted { font-size:12px;color:var(--text-muted);margin:0; }
.cd-link { background:none;border:0;padding:4px 6px;color:var(--accent);font-weight:600;font-size:12.5px;cursor:pointer; }
.cd-modes { display:flex;flex-direction:column;gap:6px; }
.cd-modes label { display:flex;align-items:center;gap:9px;border:1px solid var(--border);border-radius:8px;padding:8px 10px;cursor:pointer;font-size:13px;color:var(--text-h);margin:0; }
.cd-modes label:has(input:checked) { border-color:var(--accent);background:var(--accent-light); }
.cd-modes small { color:var(--text-muted);margin-left:4px; }
.cd-custom { display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:8px; }
.cd-custom.d-none { display:none; }
.cd-custom label { font-size:12px;color:var(--text-muted);margin:0; }
.cd-preview { margin-top:14px;border-radius:8px;padding:10px 14px;font-size:13px;line-height:1.5; }
.cd-preview ul { margin:6px 0 0;padding-left:20px; }
.cd-preview a { color:inherit; }
.cd-preview-ok { background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46; }
.cd-preview-warn { background:#fff7ed;border:1px solid #fdba74;color:#9a3412; }
.cd-msg { margin-top:12px;border-radius:8px;padding:9px 12px;font-size:13px;font-weight:600; }
.cd-msg-ok { background:#ecfdf5;color:#065f46; }
.cd-msg-error { background:#fef2f2;color:#991b1b; }
.cd-actions { display:flex;justify-content:flex-end;align-items:center;gap:12px;margin-top:14px;flex-wrap:wrap; }
.cd-actions #cd-save[aria-disabled="true"] { opacity:.5; }
.cd-list { max-height:190px;overflow-y:auto;border:1px solid var(--border);border-radius:8px;padding:2px 10px; }
.cd-list p { padding:8px 0; }
.cd-item { display:flex;justify-content:space-between;align-items:center;gap:10px;padding:7px 0;border-bottom:1px solid var(--border);font-size:13px;color:var(--text-h); }
.cd-item:last-child { border-bottom:0; }
</style>
