<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// ============================================================
// MATRIZ DE PERMISOS POR ROL
// ============================================================
//
//  superadmin → acceso total a todo
//  admin      → gestión completa (alumnos, entrenadores, config, bonos).
//               Finanzas: SOLO «Revisión de clases» (/finanzas/revision), sin importes.
//  Finanzas completas → por PERSONA, no por rol (filtro 'finance:full', ver FinanceFilter):
//               superadmin raíz (id 2) + quien él autorice en Finanzas › Configuración.
//
//  v1.33.0 «Nada se borra»: las rutas que antes eliminaban (bonos, tipos de
//  bono, sedes, staff, sesiones, quitar alumno) ahora anulan, archivan, dan de
//  baja o se niegan si hay histórico. Todo queda en `audit_log`.
//  coach      → sus grupos, alumnos asignados, clases
//  Organización (/organizacion*) → superadmin, admin, staff, coach (NO player).
//               Cada ítem es del equipo o personal (solo su creador; ver OrganizacionService).
//  alumno     → su propio perfil y documentación
//  staff      → documentación
//
//  NOTA: La funcionalidad de torneos está desactivada temporalmente.
//  Las rutas se conservan comentadas para reactivarlas en el futuro.
//
//  Cada ruta protegida lleva DOS filtros encadenados:
//    1. 'auth'  → verifica que hay sesión activa (redirige a /login si no)
//    2. 'role:X,Y' → verifica que el rol está permitido (devuelve 403 si no)
// ============================================================


// ------------------------------------------------------------
// RUTAS PÚBLICAS — sin sesión requerida
// ------------------------------------------------------------

$routes->get('/', function () {
    return redirect()->to('/login');
});

$routes->get('login',  'AuthController::login');
$routes->post('login', 'AuthController::loginPost');

$routes->get('/forgot-password',  'AuthController::forgotPassword');
$routes->post('/forgot-password', 'AuthController::forgotPasswordPost');

$routes->get('/reset-password',  'AuthController::resetPassword');
$routes->post('/reset-password', 'AuthController::resetPasswordPost');

// Cerrar sesión: solo POST (con CSRF) para que una web externa no pueda
// forzarlo (p. ej. <img src=".../logout">). El GET solo muestra un botón
// de confirmación — útil para pestañas abiertas desde antes del despliegue.
$routes->post('logout', 'AuthController::logout');
$routes->get('logout',  'AuthController::logoutConfirm');


// ------------------------------------------------------------
// DASHBOARD
// Todos los roles autenticados acceden, el contenido varía por rol.
// ------------------------------------------------------------

$routes->get('dashboard', 'DashboardController::index', [
    'filter' => 'auth',
]);

// Stats AJAX — solo admin y superadmin
$routes->post('dashboard/stats', 'DashboardController::getStats', [
    'filter' => ['auth', 'role:superadmin,admin'],
    'as'     => 'dashboard_stats',
]);


// ------------------------------------------------------------
// ALUMNOS
//
//  /alumnos              → listado global — admin, superadmin, coach
//  /alumnos/nuevo        → formulario nuevo alumno — admin, superadmin
//  /alumnos/:id          → perfil completo de un alumno — admin, superadmin, coach
//  /alumnos/:id/editar   → formulario edición — admin, superadmin
//  /alumnos/:id/eliminar → baja lógica (POST) — admin, superadmin
//  /alumnos/:id/derechos-imagen → interruptor (POST, JSON) — todos los roles; el alumno solo el suyo
//  /alumnos/inactivos    → alumnos dados de baja + reactivar (POST /alumnos/:id/reactivar) — admin, superadmin
//  /alumno               → perfil propio — alumno + admin/superadmin para editar
//  /alumno/save          → guardar perfil — alumno + admin/superadmin
// ------------------------------------------------------------

$routes->get('/alumnos', 'AlumnosController::index', [
    'filter' => ['auth', 'role:superadmin,admin,coach'],
]);

$routes->get('/alumnos/nuevo', 'AlumnosController::create', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('/alumnos/nuevo', 'AlumnosController::store', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('/alumnos/inactivos', 'AlumnosController::inactivos', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('/alumnos/(:num)', 'AlumnosController::show/$1', [
    'filter' => ['auth', 'role:superadmin,admin,coach'],
]);

// Derechos de imagen: lo cambia cualquier rol con sesión (el alumno, solo el suyo: lo valida el controller).
$routes->post('/alumnos/(:num)/derechos-imagen', 'AlumnosController::setImageRights/$1', [
    'filter' => 'auth',
]);

$routes->get('/alumnos/(:num)/editar', 'AlumnosController::edit/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('/alumnos/(:num)/editar', 'AlumnosController::update/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('/alumnos/(:num)/eliminar', 'AlumnosController::destroy/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('/alumnos/(:num)/reactivar', 'AlumnosController::reactivate/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Anotaciones de alumno ──────────────────────────────────────────────
//  POST /alumnos/:id/anotaciones        → crear anotación — todos los roles
//  POST /anotaciones/:id/eliminar       → eliminar — autor, admin, superadmin
$routes->post('/alumnos/(:num)/anotaciones', 'AnnotationController::store/$1', [
    'filter' => ['auth', 'role:superadmin,admin,coach,player'],
]);
$routes->post('/anotaciones/(:num)/eliminar', 'AnnotationController::destroy/$1', [
    'filter' => ['auth', 'role:superadmin,admin,coach,player'],
]);

$routes->get('/alumno', 'AlumnosController::profile', [
    'filter' => ['auth', 'role:superadmin,admin,player'],
]);

$routes->post('/alumno/save', 'AlumnosController::saveProfile', [
    'filter' => ['auth', 'role:superadmin,admin,player'],
]);


// ------------------------------------------------------------
// ENTRENADORES
//
//  /entrenadores              → listado — admin, superadmin
//  /entrenadores/rankings     → rankings y estadísticas de entrenadores — admin, superadmin (sin dinero)
//  /entrenadores/nuevo        → formulario nuevo entrenador — admin, superadmin
//  /entrenadores/:id          → perfil completo — admin, superadmin
//  /entrenadores/:id/editar   → formulario edición — admin, superadmin
//  /entrenadores/:id/eliminar → baja lógica (POST) — admin, superadmin
// ------------------------------------------------------------

$routes->get('entrenadores', 'EntrenadoresController::index', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('entrenadores/rankings', 'EntrenadoresController::rankings', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('entrenadores/nuevo', 'EntrenadoresController::create', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('entrenadores/nuevo', 'EntrenadoresController::store', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('entrenadores/(:num)', 'EntrenadoresController::show/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('entrenadores/(:num)/editar', 'EntrenadoresController::edit/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('entrenadores/(:num)/editar', 'EntrenadoresController::update/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('entrenadores/(:num)/eliminar', 'EntrenadoresController::destroy/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('entrenadores/(:num)/reactivar', 'EntrenadoresController::reactivate/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);


// ------------------------------------------------------------
// CLASES Y CALENDARIO
//
//  GET  /clases               → todos los roles autenticados (jugadores ven las suyas)
//  GET  /clases/:id           → todos los roles (el controller filtra por rol)
//  POST /clases/:id/confirmar → cualquier usuario asignado
//  Todo lo demás              → admin, superadmin, staff, coach
// ------------------------------------------------------------

// ── Listado / Calendario ────────────────────────────────────
$routes->get('clases', 'ClasesController::index', [
    'filter' => 'auth',
]);

// ── AJAX: datos calendario y opciones ──────────────────────
$routes->get('clases/api/calendario', 'ClasesController::calendario', [
    'filter' => 'auth',
]);
$routes->get('clases/api/opciones', 'ClasesController::opciones', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->get('clases/api/buscar', 'ClasesController::buscar', [
    'filter' => 'auth',
]);
$routes->post('clases/api/cobertura', 'ClasesController::coverage', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->get('clases/api/check-location', 'ClasesController::checkLocation', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);

// ── «Ya existe un perfil con estos datos» (aviso en vivo) ──
// Alta de alumno y persona externa. Solo equipo; devuelve nombre y estado, nunca contactos.
$routes->post('personas/coincidencias', 'ProfileMatchController::check', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);

// ── Crear ──────────────────────────────────────────────────
$routes->get('clases/nueva', 'ClasesController::create', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/nueva', 'ClasesController::store', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);

// ── Continuar clase recurrente (renovación de la serie) ─────
// Solo admin/superadmin: generan el mes siguiente de una serie recurrente
// ya terminada (o a punto de terminar), a partir de su plantilla (classes.id).
$routes->post('clases/plantilla/(:num)/renovar', 'ClasesController::renewSeries/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// Ampliar la serie con N clases idénticas a la última (admin/superadmin).
$routes->post('clases/plantilla/(:num)/ampliar', 'ClasesController::extendSeries/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Quick-create (AJAX, desde Dashboard / Torneos) ─────────
$routes->post('clases/rapida', 'ClasesController::quickCreate', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);

// ── Detalle ────────────────────────────────────────────────
$routes->get('clases/(:num)', 'ClasesController::show/$1', [
    'filter' => 'auth',
]);

// ── Avisar ausencia (alumno convocado) ─────────────────────
$routes->post('clases/(:num)/ausencia', 'ClasesController::notifyAbsence/$1', [
    'filter' => 'auth',
]);

// ── Organización interna (TICKET-014): tareas por estados, planificador y agenda ──
// Todos los roles salvo el alumno. La visibilidad (equipo/personal) la aplica el servicio.
// OCULTA de momento (sección sin terminar): se activa con OrganizacionService::ENABLED = true.
if (\App\Services\OrganizacionService::ENABLED) {
$routes->group('organizacion', ['filter' => ['auth', 'role:superadmin,admin,staff,coach']], static function ($routes) {
    $routes->get('/',                          'OrganizacionController::index');
    $routes->get('data',                       'OrganizacionController::data');
    $routes->post('tareas/guardar',            'OrganizacionController::taskSave');
    $routes->post('tareas/(:num)/mover',       'OrganizacionController::taskMove/$1');
    $routes->post('tareas/(:num)/archivar',    'OrganizacionController::taskArchive/$1');
    $routes->post('eventos/guardar',           'OrganizacionController::eventSave');
    $routes->post('eventos/(:num)/archivar',   'OrganizacionController::eventArchive/$1');
});
}

// ── Ayuda / cómo funciona (pensada para alumnos y familias; cualquier usuario con sesión) ──
$routes->get('ayuda', 'AyudaController::index', ['filter' => 'auth']);

// ── Mensaje del alumno sobre su clase (llegaré tarde, molestias, dudas) ──
$routes->post('clases/(:num)/mensaje', 'ClasesController::studentMessage/$1', [
    'filter' => ['auth', 'role:player'],
]);

// ── Petición de la familia: «quiero recuperar esta clase». NO cambia el estado de la clase:
//    solo avisa al equipo, que es quien reactiva la clase o retira el aviso. ──
$routes->post('clases/(:num)/recuperar', 'ClasesController::requestRecover/$1', [
    'filter' => ['auth', 'role:player'],
]);
// El equipo retira el aviso de ausencia de un alumno (motivo obligatorio; queda en auditoría).
$routes->post('clases/(:num)/retirar-aviso', 'ClasesController::withdrawAbsenceNotice/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);

// ── Editar / Cancelar / Eliminar ───────────────────────────
$routes->get('clases/(:num)/editar', 'ClasesController::edit/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/editar', 'ClasesController::update/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/cancelar', 'ClasesController::cancel/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/eliminar', 'ClasesController::destroy/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff'],
]);

$routes->post('clases/(:num)/eliminar-serie', 'ClasesController::destroySeries/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff'],
]);

// ── Observaciones ──────────────────────────────────────────
$routes->post('clases/(:num)/observaciones', 'ClasesController::saveObservations/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);

// ── Adjuntos de observaciones (fotos/vídeos/documentos) ────
$routes->post('clases/(:num)/observaciones/adjuntos', 'ClasesController::uploadAttachment/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
// Descarga: filtro solo 'auth', el permiso fino (adjunto general vs
// individual de otro alumno) lo resuelve ClasesController::canAccessAttachment().
$routes->get('clases/adjuntos/(:num)/descargar', 'ClasesController::downloadAttachment/$1', [
    'filter' => ['auth'],
]);
$routes->post('clases/adjuntos/(:num)/eliminar', 'ClasesController::deleteAttachment/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);

// ── Entrenadores ───────────────────────────────────────────
$routes->post('clases/(:num)/coaches/add', 'ClasesController::addCoach/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/coaches/(:num)/remove', 'ClasesController::removeCoach/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin,staff'],
]);
// Cambiar el responsable de una sesión (y opcionalmente de la serie
// recurrente completa) — TICKET-011.
$routes->post('clases/(:num)/responsable', 'ClasesController::changeResponsible/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff'],
]);
// Cambio rápido del campo/instalación de una sesión desde su ficha, sin
// pasar por el formulario completo de "Editar sesión".
$routes->post('clases/(:num)/campo', 'ClasesController::changeLocation/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff'],
]);

// ── Jugadores ──────────────────────────────────────────────
$routes->post('clases/(:num)/jugadores/add', 'ClasesController::addPlayer/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff'],
]);
$routes->post('clases/(:num)/jugadores/(:num)/remove', 'ClasesController::removePlayer/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin,staff'],
]);

// ── Externos (clase de prueba / suelta, sin cuenta de alumno) ──
// Coach/staff solo en sus clases (lo comprueba ExternosController::sessionOrFail).
$routes->post('clases/(:num)/externos/add', 'ExternosController::add/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/externos/(:num)/editar', 'ExternosController::edit/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/externos/(:num)/asistencia', 'ExternosController::attendance/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/externos/(:num)/quitar', 'ExternosController::remove/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
// Dinero del externo (precio y cobros): solo con acceso total a Finanzas, como cualquier importe.
$routes->post('clases/(:num)/externos/(:num)/precio', 'ExternosController::price/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:full'],
]);
$routes->post('clases/(:num)/externos/(:num)/cobro', 'ExternosController::pay/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:full'],
]);
$routes->post('clases/(:num)/externos/cobros/(:num)/anular', 'ExternosController::voidPay/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:full'],
]);

// ── Personas externas: listado, ficha con historial, y conversión a alumno ──
// Solo admin/superadmin (datos personales, a veces de menores). El dinero lo filtra FinanceAccessService en la vista.
$routes->get('externos', 'ExternosPersonasController::index', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->get('externos/(:num)', 'ExternosPersonasController::show/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('externos/(:num)/editar', 'ExternosPersonasController::update/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('externos/(:num)/convertir', 'ExternosPersonasController::convert/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);


// ── Pasar Lista — Vista semanal (solo navegación) ──────────
$routes->get('pasar-lista', 'ClasesController::pasarListaIndex', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Pasar Lista — por sesión (única pantalla de asistencia) ─
$routes->get('clases/(:num)/lista', 'ClasesController::pasarLista/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/lista', 'ClasesController::guardarLista/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/cerrar', 'ClasesController::cerrarSesion/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/reabrir', 'ClasesController::reabrirSesion/$1', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->post('clases/(:num)/jugadores/(:num)/descontar-bono', 'ClasesController::deductBono/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin,coach'],
]);
$routes->post('clases/(:num)/jugadores/(:num)/devolver-bono', 'ClasesController::refundBono/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin,coach'],
]);
$routes->post('clases/(:num)/jugadores/(:num)/cambiar-bono', 'ClasesController::changeBono/$1/$2', [
    'filter' => ['auth', 'role:superadmin,admin,coach'],
]);

// ── Días y horarios cerrados (festivos) ────────────────────
// Ver: cualquier usuario (se pinta en el calendario). Comprobar al crear clase: quien
// puede crear. Cerrar y reabrir: solo admin/superadmin. Un cierre avisa, no bloquea.
$routes->get('clases/api/cierres', 'ClosuresController::index', [
    'filter' => 'auth',
]);
$routes->get('clases/api/cierres/proximos', 'ClosuresController::upcoming', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->get('clases/api/cierres/comprobar', 'ClosuresController::check', [
    'filter' => ['auth', 'role:superadmin,admin,staff,coach'],
]);
$routes->get('clases/cierres/afectadas', 'ClosuresController::affected', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('clases/cierres', 'ClosuresController::store', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('clases/cierres/(:num)/reabrir', 'ClosuresController::reopen/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);


// ------------------------------------------------------------
// BONOS
// Membresías y bonos — solo admin y superadmin.
// ------------------------------------------------------------

$routes->get('bonos', 'BonosController::index', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/store', 'BonosController::store', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/check-active', 'BonosController::checkActive', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// Informe de bonos: lleva importes (emitido / pendiente en €) → acceso total a Finanzas.
$routes->get('bonos/informe', 'BonosController::informe', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:full'],
]);
$routes->get('bonos/deudas', 'BonosController::deudas', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/deudas/(:num)/saldar', 'BonosController::settleDebt/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('bonos/(:num)/saldar-deudas', 'BonosController::saldarDeudas/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('bonos/deudas/(:num)/resolver', 'BonosController::resolveDebt/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/(:num)/ampliar', 'BonosController::extend/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('bonos/(:num)', 'BonosController::show/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/(:num)/assign', 'BonosController::assign/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/(:num)/update', 'BonosController::update/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Finanzas — acceso POR PERSONA, no solo por rol (FinanceFilter) ──────────
//   finance:full   → todo Finanzas: solo el superadmin raíz y quien él autorice
//                    (Finanzas › Configuración › «Quién ve las finanzas»).
//   finance:review → además, el resto de admin/superadmin, SOLO /finanzas/revision
//                    y únicamente el bloque «Clases» (si se dio la clase, lista, cierre,
//                    entrenador…), sin importes ni bonos. NO pueden abrir /finanzas.
//   finance:master → solo el superadmin raíz (gestionar esa lista).
$routes->get('finanzas', 'FinanzasController::index', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:full'],
]);
$routes->get('finanzas/revision', 'FinanzasController::revision', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:review'],
]);
// Acciones de la Revisión que NO tocan dinero: las pueden hacer los dos niveles.
$routes->post('finanzas/revision/cerrar-clases', 'FinanzasController::closeListedClasses', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:review'],
]);
$routes->post('finanzas/revision/eliminar-vacias', 'FinanzasController::deleteEmptyClasses', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:review'],
]);
$routes->get('pendientes', 'FinanzasController::legacyPendientes', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:full'],
]);
// Gestionar quién ve todas las finanzas — solo el superadmin raíz.
$routes->post('finanzas/configuracion/acceso', 'FinanzasController::saveAccess', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:master'],
]);
// Qué usuarios no cuentan en las finanzas (cuentas de prueba) — solo el superadmin raíz.
$routes->post('finanzas/configuracion/excluidos', 'FinanzasController::saveExclusion', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:master'],
]);
// Finanzas 2.0 — pestañas y acciones con importes (acceso total)
$routes->group('finanzas', ['filter' => ['auth', 'role:superadmin,admin', 'finance:full']], static function ($routes) {
    $routes->get('resumen',                 'FinanzasController::resumen');
    $routes->get('movimientos',             'FinanzasController::movimientos');
    $routes->get('cobros',                  'FinanzasController::cobros');
    $routes->post('cobros',                 'FinanzasController::storePayment');
    $routes->post('cobros/(:num)/anular',   'FinanzasController::voidPayment/$1');
    $routes->get('gastos',                  'FinanzasController::gastos');
    $routes->post('gastos',                 'FinanzasController::storeExpense');
    $routes->post('gastos/(:num)/anular',   'FinanzasController::voidExpense/$1');
    $routes->get('gastos/(:num)/adjunto',   'FinanzasController::expenseAttachment/$1');
    $routes->get('alumnos',                 'FinanzasController::alumnos');
    $routes->get('alumnos/(:num)',          'FinanzasController::alumno/$1');
    $routes->get('alumnos/(:num)/historial', 'FinanzasController::historial/$1');
    $routes->post('alumnos/(:num)/cargo',   'FinanzasController::storeCharge/$1');
    $routes->post('cargos/(:num)/anular',   'FinanzasController::voidCharge/$1');
    $routes->get('entrenadores',            'FinanzasController::entrenadores');
    $routes->get('analisis',                'FinanzasController::analisis');
    $routes->get('configuracion',           'FinanzasController::config');
    $routes->post('configuracion',          'FinanzasController::saveConfig');
    $routes->post('configuracion/(metodo|categoria)', 'FinanzasController::saveCatalog/$1');
    $routes->get('exportar',                'FinanzasController::exportar');
    $routes->get('exportar/descargar',      'FinanzasController::exportarDescargar');
    $routes->get('ayuda',                   'FinanzasController::ayuda');
    $routes->get('ayuda/imprimir',          'FinanzasController::ayudaImprimir');
    $routes->get('ayuda/manual.pdf',        'FinanzasController::manualPdf');
    $routes->get('ayuda/img/(:segment)',    'FinanzasController::manualImg/$1');
    $routes->get('ayuda/video/(:segment)',  'FinanzasController::manualVideo/$1');
    // Cierre en bloque de la revisión inicial y precios: tocan dinero → acceso total
    $routes->post('revision/cierre-inicial',    'FinanzasController::initialClose');
    $routes->post('revision/confirmar-precios', 'FinanzasController::confirmAllPrices');
});
// Confirmar el precio pagado de un bono (toca dinero)
$routes->post('bonos/(:num)/precio', 'FinanzasController::confirmPrice/$1', [
    'filter' => ['auth', 'role:superadmin,admin', 'finance:full'],
]);

// v1.33.0 «Nada se borra»: los bonos se anulan (con motivo), no se eliminan.
$routes->post('bonos/(:num)/anular', 'BonosController::void/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
// Ruta antigua: ahora también anula (exige motivo).
$routes->post('bonos/(:num)/delete', 'BonosController::destroy/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/tipos/store', 'BonosController::storeTipoBono', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/tipos/(:num)/update', 'BonosController::updateTipoBono/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('bonos/tipos/(:num)/toggle', 'BonosController::toggleTipoBono/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);


// ------------------------------------------------------------
// TORNEOS Y CAMPUS — DESACTIVADO TEMPORALMENTE
//
// Funcionalidad conservada para reactivación futura.
// Para reactivar: descomentar el bloque completo.
// ------------------------------------------------------------

// // ── Listado ────────────────────────────────────────────────
// $routes->get('torneos', 'TorneosController::index', [
//     'filter' => 'auth',
// ]);
// // ── Crear ──────────────────────────────────────────────────
// $routes->get('torneos/nuevo', 'TorneosController::create', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// $routes->post('torneos/nuevo', 'TorneosController::store', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// // ── Participantes externos ─────────────────────────────────
// $routes->post('torneos/externos/create', 'TorneosController::createExternal', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// // ── Detalle ────────────────────────────────────────────────
// $routes->get('torneos/(:num)', 'TorneosController::show/$1', [
//     'filter' => 'auth',
// ]);
// // ── Confirmación de asistencia (cualquier usuario convocado)
// $routes->post('torneos/(:num)/respond', 'TorneosController::respond/$1', [
//     'filter' => 'auth',
// ]);
// // ── Editar / Cancelar / Eliminar (solo admin) ──────────────
// $routes->get('torneos/(:num)/editar', 'TorneosController::edit/$1', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// $routes->post('torneos/(:num)/editar', 'TorneosController::update/$1', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// $routes->post('torneos/(:num)/cancelar', 'TorneosController::cancel/$1', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// $routes->post('torneos/(:num)/eliminar', 'TorneosController::destroy/$1', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// // ── Equipos ────────────────────────────────────────────────
// $routes->post('torneos/(:num)/equipos/create', 'TorneosController::createTeam/$1', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// $routes->post('torneos/(:num)/equipos/(:num)/delete', 'TorneosController::deleteTeam/$1/$2', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// // ── Miembros ───────────────────────────────────────────────
// $routes->post('torneos/(:num)/equipos/(:num)/miembros/add', 'TorneosController::addMember/$1/$2', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// $routes->post('torneos/(:num)/miembros/(:num)/remove', 'TorneosController::removeMember/$1/$2', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// // ── Notificaciones ─────────────────────────────────────────
// $routes->post('torneos/(:num)/notificar', 'TorneosController::sendNotifications/$1', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);
// // ── Resultados ─────────────────────────────────────────────
// $routes->post('torneos/(:num)/resultado', 'TorneosController::saveResult/$1', [
//     'filter' => ['auth', 'role:superadmin,admin'],
// ]);


// ------------------------------------------------------------
// DOCUMENTACIÓN
// Accesible para todos los roles — es contenido formativo.
// ------------------------------------------------------------

$routes->get('documentacion', 'DocumentacionController::index', [
    'filter' => 'auth',
]);

$routes->get('documentacion/(:num)', 'DocumentacionController::index/$1', [
    'filter' => 'auth',
]);

// ── Archivos: descarga y previsualización ──────────────────────────
// Todos los roles autenticados (el controller valida permisos por carpeta)
$routes->get('documentacion/file/(:num)/download', 'DocumentacionController::download/$1', [
    'filter' => 'auth',
]);
$routes->get('documentacion/file/(:num)/preview', 'DocumentacionController::preview/$1', [
    'filter' => 'auth',
]);
$routes->post('documentacion/file/(:num)/delete', 'DocumentacionController::deleteFile/$1', [
    'filter' => 'auth',
]);

// ── Subida ─────────────────────────────────────────────────────────
$routes->post('documentacion/upload', 'DocumentacionController::upload', [
    'filter' => 'auth',
]);

// ── API JSON de archivos (modal) ────────────────────────────────────
$routes->get('documentacion/folder/(:num)/files', 'DocumentacionController::folderFiles/$1', [
    'filter' => 'auth',
]);

// ── Admin: crear carpeta personal para un usuario ───────────────────
$routes->post('documentacion/folder/user/(:num)/create', 'DocumentacionController::createPersonalFolder/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Gestión de carpetas (solo admin/superadmin) ────────────────────
$routes->post('documentacion/folder/create', 'DocumentacionController::createFolder', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('documentacion/folder/(:num)/delete', 'DocumentacionController::deleteFolder/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Permisos de carpetas internas (solo admin/superadmin) ──────────
$routes->post('documentacion/folder/(:num)/permissions', 'DocumentacionController::savePermissions/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);


// ------------------------------------------------------------
// CONFIGURACIÓN
//
//  GET  /configuracion          → solo admin y superadmin (403 para el resto)
//  POST /configuracion/*        → solo admin y superadmin
// ------------------------------------------------------------

// Guía de instalación de la app (PWA). /instalar es PÚBLICA a propósito: se manda por WhatsApp a quien aún no tiene sesión.
$routes->get('instalar', 'InstalarController::publico');
$routes->get('configuracion/instalar', 'InstalarController::ajustes', ['filter' => 'auth']);

// Preferencias de notificación: personales, TODOS los roles (el resto de /configuracion es solo admin)
$routes->get('configuracion/notificaciones', 'AjustesNotificacionesController::index', [
    'filter' => 'auth',
]);
$routes->post('configuracion/notificaciones/save', 'AjustesNotificacionesController::save', [
    'filter' => 'auth',
]);

$routes->get('configuracion', 'ConfiguracionController::index', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('configuracion/(:num)', 'ConfiguracionController::index/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── General ───────────────────────────────────────────────
$routes->post('configuracion/general/save', 'ConfiguracionController::saveGeneral', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Gestión de Staff ───────────────────────────────────────
$routes->post('configuracion/staff/create', 'ConfiguracionController::createStaff', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('configuracion/staff/(:num)/role', 'ConfiguracionController::updateStaffRole/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('configuracion/staff/(:num)/deactivate', 'ConfiguracionController::deactivateStaff/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('configuracion/staff/(:num)/activate', 'ConfiguracionController::activateStaff/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('configuracion/staff/(:num)/delete', 'ConfiguracionController::deleteStaff/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Campos y Sedes ─────────────────────────────────────────
$routes->post('configuracion/sedes/create', 'ConfiguracionController::createSede', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('configuracion/sedes/(:num)/edit', 'ConfiguracionController::updateSede/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('configuracion/sedes/(:num)/delete', 'ConfiguracionController::deleteSede/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Facturación — Tipos de Bono ────────────────────────────
$routes->post('configuracion/bonos/create', 'ConfiguracionController::createBonoType', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('configuracion/bonos/(:num)/edit', 'ConfiguracionController::updateBonoType/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('configuracion/bonos/(:num)/delete', 'ConfiguracionController::deleteBonoType/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Seguridad ──────────────────────────────────────────────
$routes->post('configuracion/seguridad/save', 'ConfiguracionController::saveSeguridad', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

// ── Web Pública ────────────────────────────────────────────
$routes->post('configuracion/web/save', 'ConfiguracionController::saveWeb', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);


// ------------------------------------------------------------
// PERFIL DE USUARIO
// Cada usuario ve su propio perfil — todos los roles.
// Con $id solo admin/superadmin (la lógica de acceso por ID
// está en PerfilController).
// ------------------------------------------------------------

$routes->get('perfil', 'PerfilController::index', [
    'filter' => 'auth',
]);

// Cambiar la propia contraseña (re-autenticación con la actual).
$routes->get('perfil/password',  'PerfilController::changePasswordForm', [
    'filter' => 'auth',
]);
$routes->post('perfil/password', 'PerfilController::changePassword', [
    'filter' => 'auth',
]);

$routes->get('perfil/(:num)', 'PerfilController::index/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('perfil/update', 'PerfilController::update', [
    'filter' => 'auth',
]);

$routes->post('perfil/(:num)/update', 'PerfilController::update/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('perfil/(:num)/reset-password', 'PerfilController::resetPassword/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);


// ------------------------------------------------------------
// NOTIFICACIONES
//
//  GET  /notificaciones         → centro de notificaciones — todos los roles
//  POST /notificaciones/send    → enviar notificación (individual: todos; grupal: admin,superadmin,coach)
//  POST /notificaciones/:id/read  → marcar una notificación como leída
//  POST /notificaciones/read-all  → marcar todas como leídas
//  GET  /notificaciones/:id/download → descargar adjunto
//  GET  /notificaciones/latest  → AJAX campana navbar (últimas N + unread count)
//  GET  /notificaciones/:id     → detalle de una notificación (solo destinatario o remitente; si no, 404). La marca como leída.
// ------------------------------------------------------------

$routes->get('notificaciones', 'NotificacionesController::index', [
    'filter' => 'auth',
]);

$routes->post('notificaciones/send', 'NotificacionesController::send', [
    'filter' => 'auth',
]);

$routes->post('notificaciones/read-all', 'NotificacionesController::ajaxMarkAllRead', [
    'filter' => 'auth',
]);

$routes->post('notificaciones/(:num)/read', 'NotificacionesController::ajaxMarkRead/$1', [
    'filter' => 'auth',
]);

$routes->get('notificaciones/(:num)/download', 'NotificacionesController::download/$1', [
    'filter' => 'auth',
]);

$routes->get('notificaciones/latest', 'NotificacionesController::ajaxLatest', [
    'filter' => 'auth',
]);

// Sondeo único de la barra superior + actualización en vivo (todos los roles autenticados)
$routes->get('live/ping', 'LiveController::ping', [
    'filter' => 'auth',
]);

// Destino de las notificaciones push (marca leída + salta al origen)
$routes->get('notificaciones/(:num)/ir', 'NotificacionesController::go/$1', [
    'filter' => 'auth',
]);

// ------------------------------------------------------------
// PUSH (PWA) — suscripción de dispositivos a notificaciones push, todos los roles
//
//  POST /push/subscribe    → alta/renovación de la suscripción del navegador
//  POST /push/unsubscribe  → baja del navegador
//  POST /push/test         → notificación de prueba al propio usuario
// ------------------------------------------------------------
$routes->post('push/subscribe', 'PushController::subscribe', ['filter' => 'auth']);
$routes->post('push/unsubscribe', 'PushController::unsubscribe', ['filter' => 'auth']);
$routes->post('push/test', 'PushController::test', ['filter' => 'auth']);

// Detalle: va DESPUÉS de las rutas literales (latest, read-all) por claridad;
// (:num) ya no casa con ellas.
$routes->get('notificaciones/(:num)', 'NotificacionesController::show/$1', [
    'filter' => 'auth',
]);


// ------------------------------------------------------------
// MENSAJES (CHAT)
//
//  GET  /mensajes                     → bandeja de entrada
//  POST /mensajes/open                → abrir/crear conversación
//  POST /mensajes/send                → enviar mensaje
//  GET  /mensajes/:id/poll            → polling mensajes nuevos (AJAX)
//  GET  /mensajes/:id/historial       → bloque de mensajes anteriores (?before=ID, AJAX)
//  GET  /mensajes/conversations       → lista conversaciones (AJAX)
//  GET  /mensajes/download/:id        → descargar archivo de mensaje
//  POST /mensajes/report-error        → reportar error de la UI (crea ticket)
// ------------------------------------------------------------

$routes->get('mensajes', 'MensajesController::index', [
    'filter' => 'auth',
]);

$routes->post('mensajes/open', 'MensajesController::ajaxOpenConversation', [
    'filter' => 'auth',
]);

$routes->post('mensajes/send', 'MensajesController::ajaxSend', [
    'filter' => 'auth',
]);

$routes->get('mensajes/(:num)/poll', 'MensajesController::ajaxPoll/$1', [
    'filter' => 'auth',
]);

$routes->get('mensajes/(:num)/historial', 'MensajesController::ajaxHistory/$1', [
    'filter' => 'auth',
]);

$routes->get('mensajes/conversations', 'MensajesController::ajaxConversations', [
    'filter' => 'auth',
]);

$routes->get('mensajes/download/(:num)', 'MensajesController::download/$1', [
    'filter' => 'auth',
]);

$routes->post('mensajes/report-error', 'MensajesController::reportError', [
    'filter' => 'auth',
]);


// ------------------------------------------------------------
// COMPRAS — sección desactivada temporalmente
// ------------------------------------------------------------
$routes->get('compras', function () { return redirect()->to('/dashboard'); }, ['filter' => 'auth']);
$routes->post('compras/(:any)', function () { return redirect()->to('/dashboard'); }, ['filter' => 'auth']);


// ------------------------------------------------------------
// AVATARES
// Cualquier usuario autenticado puede gestionar su propio avatar.
// Con /:id solo admin/superadmin pueden gestionar el de otro usuario.
// ------------------------------------------------------------

$routes->post('avatar/upload', 'AvatarController::upload', [
    'filter' => 'auth',
]);
$routes->post('avatar/upload/(:num)', 'AvatarController::upload/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->post('avatar/delete', 'AvatarController::delete', [
    'filter' => 'auth',
]);
$routes->post('avatar/delete/(:num)', 'AvatarController::delete/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);


// ------------------------------------------------------------
// TICKETS — sistema de soporte y reporte de incidencias
//
//  Reportar (crear / ver los suyos): TODOS los roles, incluido alumno.
//  Gestión (ver todos, responder, cambiar estado): admin + superadmin.
//
//  GET  /tickets                      → bandeja "mis tickets" — SOLO gestores (oculta temporalmente para el resto)
//  GET  /tickets/create · POST        → nuevo ticket — todos (reportar sigue abierto)
//  GET  /tickets/:id                  → seguimiento de un ticket propio — todos (desde notificaciones)
//  POST /tickets/:id/priority         → prioridad (dueño si abierto, o gestor)
//  GET  /tickets/download/:id         → descargar adjunto (dueño o gestor)
//  GET  /tickets/gestion[/dashboard|/export] → gestión — admin + superadmin
//                                        (/tickets/admin* redirige aquí)
//  GET  /tickets/gestion/pending-count → JSON {count} tickets pendientes — admin + superadmin
//                                        (badge del botón "Soporte" del sidebar)
//  POST /tickets/:id/reply · /status  → responder / estado — admin + superadmin
//  POST /tickets/:id/asignar          → asignar / desasignar — admin + superadmin
//  POST /tickets/:id/ambito           → academia / plataforma — admin + superadmin
//  POST /tickets/:id/archivar         → archivar / desarchivar — admin + superadmin
//                                        (reply acepta is_internal=1 → nota interna)
// ------------------------------------------------------------

// Bandeja "mis tickets" — oculta temporalmente para los no-gestores.
// (Reportar y seguir un ticket concreto siguen abiertos a todos los roles.)
$routes->get('tickets', 'TicketsController::index', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->get('tickets/create', 'TicketsController::create', [
    'filter' => ['auth', 'role:superadmin,admin,coach,staff,player'],
]);

$routes->post('tickets', 'TicketsController::store', [
    'filter' => ['auth', 'role:superadmin,admin,coach,staff,player'],
]);

// Exportar (CSV / vista imprimible). Antes de las rutas con :num y de admin.
$routes->get('tickets/export', 'TicketsController::export', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
// Bandeja de gestión. `tickets/gestion*` es el nombre actual;
// `tickets/admin*` se mantiene como redirección temporal.
$routes->get('tickets/gestion/export', 'TicketsController::adminExport', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->get('tickets/gestion/dashboard', 'TicketsController::dashboard', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->get('tickets/gestion/pending-count', 'TicketsController::pendingCount', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);
$routes->get('tickets/gestion', 'TicketsController::adminIndex', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->addRedirect('tickets/admin/export', 'tickets/gestion/export');
$routes->addRedirect('tickets/admin/dashboard', 'tickets/gestion/dashboard');
$routes->addRedirect('tickets/admin', 'tickets/gestion');

$routes->get('tickets/download/(:num)', 'TicketsController::download/$1', [
    'filter' => ['auth', 'role:superadmin,admin,coach,staff,player'],
]);

$routes->get('tickets/(:num)', 'TicketsController::show/$1', [
    'filter' => ['auth', 'role:superadmin,admin,coach,staff,player'],
]);

$routes->post('tickets/(:num)/reply', 'TicketsController::reply/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('tickets/(:num)/status', 'TicketsController::updateStatus/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('tickets/(:num)/asignar', 'TicketsController::assign/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('tickets/(:num)/ambito', 'TicketsController::changeScope/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('tickets/(:num)/archivar', 'TicketsController::archive/$1', [
    'filter' => ['auth', 'role:superadmin,admin'],
]);

$routes->post('tickets/(:num)/priority', 'TicketsController::updatePriority/$1', [
    'filter' => ['auth', 'role:superadmin,admin,coach,staff,player'],
]);
