<?php

namespace App\Controllers;

use App\Services\BonoCoverageService;
use App\Services\ClasesService;

class ClasesController extends BaseController
{
    protected ClasesService $clasesService;

    public function initController(
        \CodeIgniter\HTTP\RequestInterface  $request,
        \CodeIgniter\HTTP\ResponseInterface $response,
        \Psr\Log\LoggerInterface            $logger
    ) {
        parent::initController($request, $response, $logger);
        $this->clasesService = new ClasesService();
    }

    // ────────────────────────────────────────────────────────────────
    //  Calendario (index)
    // ────────────────────────────────────────────────────────────────

    public function index()
    {
        $userId    = $this->currentUserId();
        $role      = session('role');
        $canManage = in_array($role, ['superadmin', 'admin', 'staff', 'coach']);
        $isAdminRole = in_array($role, ['superadmin', 'admin']);
        $showScopeToggle = $isAdminRole && $this->clasesService->hasOwnAssignedSessions($userId);
        // Selector "Ver calendario de…" (TICKET-011): quién puede figurar
        // como responsable, para el desplegable. Solo hace falta calcularlo
        // para admin/superadmin.
        $responsableOptions = $isAdminRole ? $this->clasesService->getResponsableFilterOptions() : ['coaches' => [], 'staff' => []];

        return view('clases/index', [
            'title'               => 'Clases — JP Preparation',
            'stats'               => $this->clasesService->getStats($userId, $role),
            'isAdmin'             => $this->isAdmin(),
            'canManage'           => $canManage,
            'isAdminRole'         => $isAdminRole,
            'showScopeToggle'     => $showScopeToggle,
            'responsableOptions'  => $responsableOptions,
            'currentUserId'       => $userId,
            'role'                => $role,
        ]);
    }

    // ────────────────────────────────────────────────────────────────
    //  AJAX: datos del calendario
    // ────────────────────────────────────────────────────────────────

    public function calendario()
    {
        $year  = (int)($this->request->getGet('year')  ?: date('Y'));
        $month = (int)($this->request->getGet('month') ?: date('n'));
        $parsed = ClasesService::parseScopeParam($this->request->getGet('scope'));

        $sessions = $this->clasesService->getSessionsForCalendar(
            $year, $month,
            $this->currentUserId(),
            session('role'),
            $parsed['onlyMine'],
            $parsed['responsableFilter']
        );

        return $this->response->setJSON($sessions);
    }

    // ────────────────────────────────────────────────────────────────
    //  AJAX: buscador (clase / entrenador / jugador)
    // ────────────────────────────────────────────────────────────────

    public function buscar(): \CodeIgniter\HTTP\ResponseInterface
    {
        $q = (string) ($this->request->getGet('q') ?? '');

        return $this->response->setJSON(
            $this->clasesService->search($q, (int) $this->currentUserId(), (string) session('role'))
        );
    }

    // ────────────────────────────────────────────────────────────────
    //  AJAX: opciones para quick-create
    // ────────────────────────────────────────────────────────────────

    public function opciones()
    {
        return $this->response->setJSON($this->clasesService->getAllOptions());
    }

    // ────────────────────────────────────────────────────────────────
    //  AJAX: comprobar conflicto de instalación
    // ────────────────────────────────────────────────────────────────

    public function checkLocation(): \CodeIgniter\HTTP\ResponseInterface
    {
        $locationId = (int)$this->request->getGet('location_id');
        $date       = $this->request->getGet('date')  ?? '';
        $start      = $this->request->getGet('start') ?? '';
        $end        = $this->request->getGet('end')   ?? '';
        $excludeId  = (int)($this->request->getGet('exclude') ?? 0) ?: null;

        if (!$locationId || !$date || !$start || !$end) {
            return $this->response->setJSON(['conflicts' => []]);
        }

        $conflicts = $this->clasesService->checkLocationConflict($locationId, $date, $start, $end, $excludeId);
        return $this->response->setJSON(['conflicts' => $conflicts]);
    }

    // ────────────────────────────────────────────────────────────────
    //  Crear
    // ────────────────────────────────────────────────────────────────

    public function create()
    {
        return view('clases/create', [
            'title'           => 'Nueva Clase — JP Preparation',
            'session'         => null,
            'isAdmin'         => $this->isAdmin(),
            'coachOptions'    => $this->clasesService->getCoachOptions(),
            'staffOptions'    => $this->clasesService->getStaffOptions(),
            'playerOptions'   => $this->clasesService->getPlayerOptions(),
            'locationOptions' => $this->clasesService->getLocationOptions(),
            'externosAvailable' => (new \App\Services\ExternosService())->available(),
            // Precio y cobro del externo: solo con acceso total a Finanzas
            'externosCanMoney'  => \App\Services\FinanceAccessService::canFull() && (new \App\Services\ExternosService())->moneyAvailable(),
            'externosMethods'   => (\App\Services\FinanceAccessService::canFull() && (new \App\Services\ExternosService())->moneyAvailable())
                                    ? (new \App\Services\FinanceService())->methods() : [],
        ]);
    }

    /**
     * AJAX: vista previa de cobertura de bono para una serie/sesión
     * (TICKET-013). Cruza alumnos × fechas con su saldo, sin crear nada.
     */
    public function coverage()
    {
        $post      = (array) $this->request->getPost();
        $playerIds = array_map('intval', (array) ($post['player_ids'] ?? []));

        // Mismas reglas que al crear (ClasesService::resolveSeriesDates): lo que
        // se previsualiza es exactamente lo que se va a crear.
        $series = ClasesService::resolveSeriesDates($post);
        if ($series['ok']) {
            $dates = $series['dates'];
        } elseif (!empty($post['session_date']) && strtotime((string) $post['session_date']) !== false) {
            $dates = [date('Y-m-d', strtotime((string) $post['session_date']))];
        } else {
            $dates = [];
        }

        // Tope de seguridad: una serie razonable no pasa de un año.
        $dates = array_slice($dates, 0, 120);

        $coverage = (new BonoCoverageService())->analyze($playerIds, $dates);

        return $this->response->setJSON([
            'success' => true,
            'dates'   => $dates,
            'players' => BonoCoverageService::payload($coverage),
            'csrf'    => csrf_hash(),
        ]);
    }

    public function store()
    {
        $uid    = $this->currentUserId();
        $result = (new \App\Services\ExternosService())->createClass(
            fn(array $p) => $this->clasesService->createSession($p, $uid),
            (array) $this->request->getPost(),
            $uid,
            \App\Services\FinanceAccessService::canFull()
        );

        if (!$result['success']) {
            session()->setFlashdata('error', $result['error'] ?? 'Error al crear la clase.');
            return redirect()->back()->withInput();
        }

        $count = $result['count'] ?? 1;
        $msg   = $count > 1
            ? "Clase recurrente creada: {$count} sesiones generadas."
            : 'Sesión creada correctamente.';

        session()->setFlashdata('success', $msg);
        return redirect()->to('/clases/' . $result['id']);
    }

    // ────────────────────────────────────────────────────────────────
    //  AJAX: quick-create desde Dashboard / Torneos
    // ────────────────────────────────────────────────────────────────

    public function quickCreate()
    {
        $uid    = $this->currentUserId();
        $result = (new \App\Services\ExternosService())->createClass(
            fn(array $p) => $this->clasesService->quickCreate($p, $uid),
            (array) $this->request->getPost(),
            $uid,
            \App\Services\FinanceAccessService::canFull()
        );

        return $this->response->setJSON($result);
    }

    // ────────────────────────────────────────────────────────────────
    //  Detalle
    // ────────────────────────────────────────────────────────────────

    public function show(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $userId      = $this->currentUserId();
        $role        = session('role');
        $isPlayer    = in_array($role, ['alumno', 'player']);
        $isCoach     = $role === 'coach';
        $canManage   = in_array($role, ['superadmin', 'admin', 'staff', 'coach']);
        $isAdminRole = in_array($role, ['superadmin', 'admin', 'staff']);

        // Jugadores solo ven sesiones en las que están asignados
        if ($isPlayer) {
            $assigned = false;
            foreach ($session['players'] as $p) {
                if ((int)$p['user_id'] === $userId) { $assigned = true; break; }
            }
            if (!$assigned) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
        }

        // Coach y staff solo ven sesiones donde están asignados como responsable
        if ($isCoach || $role === 'staff') {
            $assigned = false;
            foreach ($session['coaches'] as $c) {
                if ((int)$c['user_id'] === $userId) { $assigned = true; break; }
            }
            if (!$assigned) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
        }

        // Entrar a la clase deja leídas sus notificaciones (la campanita no sigue contándolas).
        (new \App\Models\NotificationModel())->markReadBySource((int) $userId, \App\Models\NotificationModel::SOURCE_CLASS, $id);

        // Entrada propia del jugador
        $myPlayer = null;
        foreach ($session['players'] as $p) {
            if ((int)$p['user_id'] === $userId) { $myPlayer = $p; break; }
        }

        // Continuación de clases recurrentes: solo admin/superadmin pueden
        // generar el mes siguiente. seriesRenewal viene null si la sesión no
        // pertenece a una clase recurrente.
        $canRenewSeries  = in_array($role, ['superadmin', 'admin']);
        $seriesRenewal   = null;
        $renewalDefaults = null;
        if ($canRenewSeries && !empty($session['class_id'])) {
            $seriesRenewal = $this->clasesService->getRecurringSeriesStatus((int) $session['class_id']);
            if ($seriesRenewal !== null && !$seriesRenewal['already_renewed']) {
                $renewalDefaults = $this->clasesService->getRenewalDefaults((int) $session['class_id']);
            }
        }

        // Externos (clase de prueba / suelta, sin cuenta de alumno). Datos personales: solo admin.
        $externosSvc = new \App\Services\ExternosService();
        $canSeeExternosPersonal = \App\Services\ExternosService::canSeePersonal($role);

        return view('clases/show', [
            'title'              => $session['title'] . ' — JP Preparation',
            'session'            => $session,
            // El dinero del externo (precio, cobros) solo lo ve quien tiene acceso total a Finanzas.
            'externos'                => $canManage ? $externosSvc->forSession($id, $canSeeExternosPersonal, \App\Services\FinanceAccessService::canFull()) : [],
            'canSeeExternosPersonal'  => $canSeeExternosPersonal,
            'externosAvailable'       => $externosSvc->available(),
            'externosCanMoney'        => \App\Services\FinanceAccessService::canFull() && $externosSvc->moneyAvailable(),
            'externosMethods'         => (\App\Services\FinanceAccessService::canFull() && $externosSvc->moneyAvailable()) ? (new \App\Services\FinanceService())->methods() : [],
            'isAdmin'            => $this->isAdmin(),
            'canManage'          => $canManage,
            'isAdminRole'        => $isAdminRole,
            'coachOptions'       => $canManage ? $this->clasesService->getCoachOptions()    : [],
            'staffOptions'       => $canManage ? $this->clasesService->getStaffOptions()    : [],
            'playerOptions'      => $isAdminRole ? $this->clasesService->getPlayerOptions() : [],
            'locationOptions'    => $canManage ? $this->clasesService->getLocationOptions() : [],
            'currentUserId'      => $userId,
            'myPlayer'           => $myPlayer,
            'noticePolicy'       => $this->clasesService->noticePolicy(),
            // "Cambiar responsable" (TICKET-011): nº de sesiones futuras de
            // la misma serie, para ofrecer el alcance "esta y las siguientes".
            'seriesFutureCount'  => $canManage ? $this->clasesService->countFutureSeriesSessions($id) : 0,
            'canRenewSeries'     => $canRenewSeries,
            'seriesRenewal'      => $seriesRenewal,
            'renewalDefaults'    => $renewalDefaults,
            'attachLimits'       => self::attachmentLimits(),  // TICKET-012: aviso previo de tamaño
            // Clase en un día/hora cerrado (festivo): aviso para el equipo mientras no se haya dado.
            'closedWarnings'     => $canManage && $session['status'] === 'scheduled' && empty($session['lista_pasada_at'])
                ? (new \App\Services\ClosureService())->warningsFor([[
                    'date' => $session['session_date'], 'start' => $session['start_time'], 'end' => $session['end_time'],
                ]])
                : [],
        ]);
    }

    // ────────────────────────────────────────────────────────────────
    //  Editar
    // ────────────────────────────────────────────────────────────────

    public function edit(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para editar esta sesión.');
            return redirect()->to('/clases');
        }

        return view('clases/create', [
            'title'           => 'Editar Clase — JP Preparation',
            'session'         => $session,
            'isAdmin'         => $this->isAdmin(),
            'coachOptions'    => $this->clasesService->getCoachOptions(),
            'staffOptions'    => $this->clasesService->getStaffOptions(),
            'playerOptions'   => $this->clasesService->getPlayerOptions(),
            'locationOptions' => $this->clasesService->getLocationOptions(),
            // Para ofrecer "solo esta sesión" / "esta y las siguientes" al
            // cambiar el responsable, igual que el modal de show.php (TICKET-011).
            'seriesFutureCount' => $this->clasesService->countFutureSeriesSessions($id),
        ]);
    }

    public function update(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para editar esta sesión.');
            return redirect()->to('/clases');
        }

        $data = $this->request->getPost();

        // Una clase no puede quedar sin responsable ni sin alumnos.
        $participantsErr = null;
        if (!empty($data['coach_ids_present'])) {
            $participantsErr = \App\Services\ClasesService::participantsError($data['coach_ids'] ?? [], [1]);
        }
        if ($participantsErr === null && isset($data['player_ids'])) {
            $participantsErr = \App\Services\ClasesService::participantsError([1], $data['player_ids']);
        }
        if ($participantsErr !== null) {
            session()->setFlashdata('error', $participantsErr);
            return redirect()->back()->withInput();
        }

        // Si la sesión pertenece a una clase recurrente y se pidió aplicar el
        // cambio de responsable a "esta y las siguientes", ese campo se
        // gestiona aparte con changeResponsible() (misma lógica que el modal
        // de la ficha, TICKET-011) — updateSession() no sabe de "series".
        // coach_ids_present distingue "el formulario incluye la tarjeta de
        // responsable" de "no venía ese campo": si se deja sin nadie
        // asignado, el navegador no manda coach_ids[] en absoluto.
        $coachScope = (string) ($data['coach_scope'] ?? 'single');
        if ($coachScope === 'series' && !empty($session['class_id']) && !empty($data['coach_ids_present'])) {
            $newCoachId = !empty($data['coach_ids'][0]) ? (int) $data['coach_ids'][0] : null;
            $resp = $this->clasesService->changeResponsible($id, $newCoachId, 'series', $this->currentUserId());
            if (!$resp['success']) {
                session()->setFlashdata('error', $resp['error'] ?? 'No se pudo cambiar el responsable de la serie.');
                return redirect()->back()->withInput();
            }
            unset($data['coach_ids']); // ya aplicado; que updateSession() no lo vuelva a tocar solo para esta sesión
        }

        $ok = $this->clasesService->updateSession($id, $data);

        if (!$ok) {
            session()->setFlashdata('error', 'Error al actualizar la sesión.');
            return redirect()->back()->withInput();
        }

        session()->setFlashdata('success', 'Sesión actualizada correctamente.' . $this->keptPlayersNotice());
        return redirect()->to('/clases/' . $id);
    }

    // ────────────────────────────────────────────────────────────────
    //  Eliminar / Completar / Cancelar
    // ────────────────────────────────────────────────────────────────

    public function destroy(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para eliminar esta sesión.');
            return redirect()->to('/clases');
        }

        // v1.33.0 «Nada se borra»: solo se eliminan sesiones futuras sin histórico.
        $r = $this->clasesService->deleteSession($id);
        if (!$r['success']) {
            session()->setFlashdata('error', $r['error']);
            return redirect()->to('/clases/' . $id);
        }
        session()->setFlashdata('success', 'Sesión eliminada.');
        return redirect()->to('/clases');
    }

    /**
     * Elimina TODA la serie recurrente a la que pertenece la sesión $id
     * (sesiones + plantilla), devolviendo los bonos ya descontados.
     */
    public function destroySeries(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para eliminar esta serie.');
            return redirect()->to('/clases');
        }
        if (empty($session['class_id'])) {
            session()->setFlashdata('error', 'Esta clase no pertenece a una serie recurrente.');
            return redirect()->to('/clases/' . $id);
        }

        $r = $this->clasesService->deleteSeries((int) $session['class_id']);

        // v1.33.0: las sesiones con histórico (pasadas, con lista o bonos) se conservan.
        $msg = $r['template_deleted']
            ? "Serie eliminada: {$r['sessions']} " . $this->plural($r['sessions'], 'sesión', 'sesiones') . '.'
            : "Se " . $this->plural($r['sessions'], 'ha eliminado', 'han eliminado') . " {$r['sessions']} "
              . $this->plural($r['sessions'], 'sesión futura', 'sesiones futuras') . " de la serie. "
              . "Se " . $this->plural($r['kept'], 'conserva', 'conservan') . " {$r['kept']} con histórico "
              . "(ya dadas, con lista pasada, avisos o bonos); cancélalas si alguna no se va a dar.";
        session()->setFlashdata('success', $msg);
        return redirect()->to($r['template_deleted'] ? '/clases' : '/clases/' . $id);
    }

    /** Ayudante mínimo de plural para los mensajes flash. */
    protected function plural(int $n, string $one, string $many): string
    {
        return $n === 1 ? $one : $many;
    }

    public function cerrarSesion(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para cerrar esta sesión.');
            return redirect()->to('/clases');
        }

        $result = $this->clasesService->cerrarSesion($id, $this->currentUserId());
        session()->setFlashdata('success', 'Sesión cerrada y marcada como completada.');
        $this->flagRenewalOffer($result);
        return redirect()->to('/clases/' . $id . '/lista');
    }

    /**
     * Si cerrarSesion() indica que era la última sesión programada de una
     * clase recurrente sin continuar, deja el aviso en flash para que la
     * vista de "pasar lista" ofrezca generar el mes siguiente.
     */
    private function flagRenewalOffer(array $cerrarSesionResult): void
    {
        if (!empty($cerrarSesionResult['offer_renewal']) && in_array($this->currentRole(), ['superadmin', 'admin'])) {
            session()->setFlashdata('offer_series_renewal_class_id', $cerrarSesionResult['class_id']);
        }
    }

    /**
     * Reabre una sesión cerrada (o reactiva una cancelada): vuelve a 'scheduled'.
     * Cerrar/cancelar deja así de ser irreversible.
     */
    public function reabrirSesion(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para reabrir esta sesión.');
            return redirect()->to('/clases');
        }

        $result = $this->clasesService->reabrirSesion($id, (string) ($this->request->getPost('reason') ?? ''), $this->currentUserId());

        if (!$result['success']) {
            session()->setFlashdata('error', $result['error'] ?? 'No se pudo reabrir la sesión.');
            return redirect()->to('/clases/' . $id);
        }

        if (($result['from'] ?? '') === 'cancelled') {
            $n = (int) ($result['cleared'] ?? 0);
            session()->setFlashdata('success', 'Sesión reactivada: vuelve a estar programada y se ha avisado a alumnos y entrenadores.'
                . ($n > 0 ? ' Se ' . ($n === 1 ? 'ha retirado 1 aviso de ausencia' : 'han retirado ' . $n . ' avisos de ausencia') . '.' : ''));
            return redirect()->to('/clases/' . $id);
        }

        session()->setFlashdata('success', 'Sesión reabierta: ya puedes editar la asistencia de nuevo.');
        return redirect()->to('/clases/' . $id . '/lista');
    }

    /**
     * Continúa una clase recurrente terminada generando el mes siguiente
     * (mismo patrón de días, editable en el modal antes de confirmar).
     * Solo admin/superadmin (filtro de ruta); $classId es classes.id, no
     * una sesión.
     */
    public function renewSeries(int $classId)
    {
        $result = $this->clasesService->renewRecurringClass($classId, (array) $this->request->getPost(), $this->currentUserId());

        if (!$result['success']) {
            session()->setFlashdata('error', $result['error'] ?? 'No se pudo continuar la clase recurrente.');
            return redirect()->back()->withInput();
        }

        session()->setFlashdata('success', sprintf(
            'Clases recurrentes continuadas: se %s %d sesión%s más.',
            $result['count'] === 1 ? 'ha creado' : 'han creado',
            $result['count'],
            $result['count'] === 1 ? '' : 'es'
        ) . $this->closedSlotsNote((int) ($result['class_id'] ?? 0)));
        return redirect()->to('/clases/' . $result['id']);
    }

    /**
     * Añade N clases idénticas a la última de la serie (mismos días, hora,
     * lugar, responsable y alumnos). $classId es classes.id.
     */
    public function extendSeries(int $classId)
    {
        $count  = (int) $this->request->getPost('count');
        $result = $this->clasesService->addSessionsToSeries($classId, $count, $this->currentUserId());

        if (!$result['success']) {
            session()->setFlashdata('error', $result['error'] ?? 'No se pudieron añadir las clases.');
            return redirect()->back();
        }

        session()->setFlashdata('success', sprintf(
            'Se %s %d clase%s más a la serie.',
            $result['count'] === 1 ? 'ha añadido' : 'han añadido',
            $result['count'],
            $result['count'] === 1 ? '' : 's'
        ) . $this->closedSlotsNote((int) ($result['class_id'] ?? 0)));
        return redirect()->to('/clases/' . $result['id']);
    }

    /** Coletilla del aviso cuando la serie tiene clases en días/horas cerrados (se crean igualmente). */
    private function closedSlotsNote(int $classId): string
    {
        $n = (new \App\Services\ClosureService())->countSeriesInClosedSlots($classId);
        return $n === 0 ? '' : sprintf(
            ' Ojo: %d de las clases de esta serie %s en horario cerrado (en naranja en el calendario).',
            $n,
            $n === 1 ? 'cae' : 'caen'
        );
    }

    public function cancel(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para cancelar esta sesión.');
            return redirect()->to('/clases');
        }

        $refunded = $this->clasesService->countDeductedBonos($id);
        $this->clasesService->cancelSession($id);

        $msg = 'Sesión cancelada.';
        if ($refunded > 0) {
            $msg .= " Se {$this->plural($refunded, 'ha devuelto', 'han devuelto')} {$refunded} "
                  . $this->plural($refunded, 'bono ya descontado', 'bonos ya descontados')
                  . ' (la clase no se imparte).';
        }
        session()->setFlashdata('success', $msg);
        return redirect()->to('/clases/' . $id);
    }

    // ────────────────────────────────────────────────────────────────
    //  Helpers de autorización
    // ────────────────────────────────────────────────────────────────

    /**
     * Devuelve true si el usuario puede gestionar la sesión:
     * - superadmin/admin siempre pueden
     * - coach/staff solo si están en la lista de coaches asignados
     */
    protected function isAssignedOrAdmin(array $session): bool
    {
        $role = $this->currentRole();

        if (in_array($role, ['superadmin', 'admin'])) {
            return true;
        }

        if ($role === 'coach' || $role === 'staff') {
            $userId = $this->currentUserId();
            foreach ($session['coaches'] as $c) {
                if ((int)$c['user_id'] === $userId) {
                    return true;
                }
            }
            return false;
        }

        return false;
    }

    // ────────────────────────────────────────────────────────────────
    //  Avisar ausencia (alumno)
    // ────────────────────────────────────────────────────────────────

    public function notifyAbsence(int $id)
    {
        $kinds = [
            'enfermo' => 'Enfermo o lesionado',
            'colegio' => 'Colegio o exámenes',
            'viaje'   => 'Viaje o familia',
            'otro'    => 'Otro motivo',
        ];
        $kind   = (string) $this->request->getPost('reason_kind');
        $extra  = trim((string) ($this->request->getPost('student_note') ?? ''));
        $note   = isset($kinds[$kind])
            ? $kinds[$kind] . ($extra !== '' ? ': ' . $extra : '')
            : $extra;
        $note   = mb_substr($note, 0, 300);
        $result = $this->clasesService->notifyAbsence(
            $this->currentUserId(),
            $id,
            $note
        );

        if (!$result['success']) {
            session()->setFlashdata('error', $result['error'] ?? 'Error al registrar el aviso.');
        } else {
            $msg = 'Listo, hemos avisado al equipo de que no vas a ir a esta clase.';
            if ($result['lateNotice'] ?? false) {
                $msg .= ' Como faltaban menos de ' . (int) ($result['hours'] ?? 24) . ' horas, es un aviso tardío'
                      . (($result['deducted'] ?? false) ? ' y se ha descontado una sesión de tu bono hasta que el entrenador cierre la clase.' : '.');
            }
            session()->setFlashdata('success', $msg);
        }

        return redirect()->to('/clases/' . $id);
    }

    /**
     * El alumno (o su familia) pide recuperar una clase cancelada o con aviso de ausencia. NO cambia nada:
     * solo avisa al equipo. Reactivar o retirar el aviso es cosa de admin/entrenador.
     */
    public function requestRecover(int $id)
    {
        $result = $this->clasesService->requestRecover(
            $this->currentUserId(),
            $id,
            (string) ($this->request->getPost('note') ?? '')
        );

        if (!$result['success']) {
            session()->setFlashdata('error', $result['error'] ?? 'No se ha podido enviar la petición.');
        } else {
            session()->setFlashdata('success', 'Petición enviada. La administración la revisará y te confirmará: tu clase no cambia hasta entonces.');
        }
        return redirect()->to('/clases/' . $id);
    }

    /** El equipo retira el aviso de ausencia de un alumno de esta clase (motivo obligatorio). */
    public function withdrawAbsenceNotice(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para modificar esta sesión.');
            return redirect()->to('/clases');
        }

        $result = $this->clasesService->withdrawAbsenceNotice(
            $id,
            (int) $this->request->getPost('user_id'),
            (string) ($this->request->getPost('reason') ?? ''),
            $this->currentUserId()
        );

        session()->setFlashdata($result['success'] ? 'success' : 'error',
            $result['success'] ? 'Aviso de ausencia retirado: la clase sigue en pie y se ha avisado al alumno y al equipo.' : ($result['error'] ?? 'No se ha podido retirar el aviso.'));
        return redirect()->to('/clases/' . $id);
    }

    // ────────────────────────────────────────────────────────────────
    //  Mensaje del alumno al equipo (sobre una clase concreta)
    // ────────────────────────────────────────────────────────────────

    public function studentMessage(int $id)
    {
        $result = $this->clasesService->sendStudentMessage(
            $this->currentUserId(),
            $id,
            (string) ($this->request->getPost('student_message') ?? '')
        );

        if (!$result['success']) {
            session()->setFlashdata('error', $result['error'] ?? 'No se ha podido enviar el mensaje.');
        } else {
            session()->setFlashdata('success', 'Mensaje enviado. Lo verán tu entrenador y la administración.');
        }

        return redirect()->to('/clases/' . $id);
    }

    // ────────────────────────────────────────────────────────────────
    //  Observaciones
    // ────────────────────────────────────────────────────────────────

    public function saveObservations(int $id)
    {
        $this->clasesService->saveObservations($id, $this->request->getPost());
        session()->setFlashdata('success', 'Observaciones guardadas.');
        return redirect()->to('/clases/' . $id);
    }

    // ────────────────────────────────────────────────────────────────
    //  Adjuntos de observaciones (fotos/vídeos/documentos)
    // ────────────────────────────────────────────────────────────────

    /** Extensiones permitidas en adjuntos de observaciones de clase. */
    private const ATTACHMENT_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'webp', 'gif',
        'pdf', 'doc', 'docx',
        'mp4', 'mov',
    ];

    private const ATTACHMENT_VIDEO_EXTENSIONS = ['mp4', 'mov'];

    /**
     * Límites de tamaño. Públicos: las vistas los pasan a attach-upload.js
     * para avisar ANTES de subir (un vídeo de móvil tarda minutos en subir
     * y el servidor solo lo rechazaba al final). Un minuto de vídeo de
     * iPhone (.mov) ronda los 100-200 MB (400 MB en 4K); 500 MB es lo que cabe en post_max_size=520M del .htaccess.
     */
    public const ATTACHMENT_MAX_DEFAULT_BYTES = 5 * 1024 * 1024;    // imágenes/documentos
    public const ATTACHMENT_MAX_VIDEO_BYTES   = 500 * 1024 * 1024;  // vídeo (igual que Documentación)

    /**
     * Límites efectivos para el aviso previo del navegador: el tope de la app
     * recortado por lo que el PHP del servidor acepte de verdad
     * (upload_max_filesize / post_max_size). Si el hosting ignora los
     * `php_value` del .htaccess (LiteSpeed/FPM), el aviso refleja la realidad.
     *
     * @return array{video:int, other:int}
     */
    public static function attachmentLimits(): array
    {
        $phpCap = array_filter([
            (int) ini_parse_quantity((string) ini_get('upload_max_filesize')),
            (int) ini_parse_quantity((string) ini_get('post_max_size')),
        ], static fn (int $v): bool => $v > 0);
        $cap = $phpCap ? min($phpCap) : PHP_INT_MAX;

        return [
            'video' => min(self::ATTACHMENT_MAX_VIDEO_BYTES, $cap),
            'other' => min(self::ATTACHMENT_MAX_DEFAULT_BYTES, $cap),
        ];
    }

    /**
     * Sube un adjunto ligado a las observaciones de la sesión.
     * `player_uid` (opcional, POST): si viene, el adjunto queda ligado a la
     * observación individual de ese alumno en vez de a la sesión completa.
     */
    public function uploadAttachment(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        // attach-upload.js sube por XHR (con barra de progreso) y espera JSON;
        // sin JS el formulario sigue funcionando con redirect + flash.
        $ajax = $this->request->isAJAX();
        $fail = function (string $msg, int $status = 422) use ($id, $ajax) {
            if ($ajax) {
                return $this->response->setStatusCode($status)
                    ->setJSON(['error' => $msg, 'csrf' => csrf_hash()]);
            }
            session()->setFlashdata('error', $msg);
            return redirect()->to('/clases/' . $id);
        };

        if (!$this->isAssignedOrAdmin($session)) {
            return $fail('No tienes permiso para adjuntar archivos a esta sesión.', 403);
        }

        $file = $this->request->getFile('attachment');
        if (!$file || !$file->isValid()) {
            return $fail('No se ha recibido ningún archivo válido.');
        }

        $result = $this->handleAttachmentUpload($file);
        if (isset($result['error'])) {
            return $fail($result['error']);
        }

        $playerUid = $this->request->getPost('player_uid');
        $playerUid = $playerUid !== null && $playerUid !== '' ? (int) $playerUid : null;

        $saved = $this->clasesService->addAttachment($id, $playerUid, $this->currentUserId(), $result);
        if (!$saved['success']) {
            return $fail($saved['error'] ?? 'No se pudo guardar el adjunto.');
        }

        session()->setFlashdata('success', 'Adjunto guardado.');
        if ($ajax) {
            return $this->response->setJSON(['success' => true, 'csrf' => csrf_hash()]);
        }
        return redirect()->to('/clases/' . $id);
    }

    public function downloadAttachment(int $attachId)
    {
        $attach = $this->clasesService->getAttachment($attachId);
        if (!$attach) {
            return $this->response->setStatusCode(404);
        }

        $session = $this->clasesService->getSession($attach['session_id']);
        if (!$session || !$this->canAccessAttachment($session, $attach)) {
            return $this->response->setStatusCode(403);
        }

        helper('upload');
        $fullPath = upload_resolve_stored($attach['file_path']);
        if ($fullPath === null) {
            return $this->response->setStatusCode(404);
        }

        return $this->response->download($fullPath, null)->setFileName($attach['file_name']);
    }

    public function deleteAttachment(int $attachId)
    {
        $attach = $this->clasesService->getAttachment($attachId);
        if (!$attach) {
            return $this->response->setStatusCode(404);
        }

        $session = $this->clasesService->getSession($attach['session_id']);
        $ajax    = $this->request->isAJAX();   // ajax-delete.js: quita el chip sin recargar
        if (!$session || !$this->isAssignedOrAdmin($session)) {
            if ($ajax) {
                return $this->response->setStatusCode(403)
                    ->setJSON(['success' => false, 'error' => 'No tienes permiso para borrar este adjunto.']);
            }
            session()->setFlashdata('error', 'No tienes permiso para borrar este adjunto.');
            return redirect()->to('/clases/' . $attach['session_id']);
        }

        $this->clasesService->deleteAttachment($attachId);
        if ($ajax) {
            return $this->response->setJSON(['success' => true, 'message' => 'Adjunto eliminado.', 'csrf' => csrf_hash()]);
        }
        session()->setFlashdata('success', 'Adjunto eliminado.');
        return redirect()->to('/clases/' . $attach['session_id']);
    }

    /**
     * ¿Puede el usuario actual descargar este adjunto?
     * admin/superadmin y coach/staff asignados a la sesión: siempre.
     * Alumno: solo si está en la sesión y el adjunto es general o suyo.
     */
    private function canAccessAttachment(array $session, array $attach): bool
    {
        if ($this->isAssignedOrAdmin($session)) {
            return true;
        }

        $role = $this->currentRole();
        if (!in_array($role, ['alumno', 'player'], true)) {
            return false;
        }

        $userId = $this->currentUserId();
        $myPlayer = null;
        foreach ($session['players'] as $p) {
            if ((int) $p['user_id'] === $userId) { $myPlayer = $p; break; }
        }
        if (!$myPlayer) {
            return false;
        }

        // Adjunto general de la sesión: cualquier alumno asignado lo ve.
        if ($attach['player_id'] === null) {
            return true;
        }

        // Adjunto individual: solo el propio alumno.
        return (int) $attach['player_id'] === (int) $myPlayer['id'];
    }

    private function handleAttachmentUpload(\CodeIgniter\HTTP\Files\UploadedFile $file): array
    {
        helper('upload');

        $allowed = [
            'image/jpeg', 'image/png', 'image/webp', 'image/gif',
            'application/pdf', 'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];

        $clientExt = strtolower(pathinfo($file->getClientName(), PATHINFO_EXTENSION));
        $isVideo   = in_array($clientExt, self::ATTACHMENT_VIDEO_EXTENSIONS, true);
        $maxSize   = $isVideo ? self::ATTACHMENT_MAX_VIDEO_BYTES : self::ATTACHMENT_MAX_DEFAULT_BYTES;

        if ($file->getSize() > $maxSize) {
            $limitMb = (int) ($maxSize / (1024 * 1024));
            return ['error' => "El archivo supera el límite de {$limitMb} MB."];
        }

        try {
            $mime = $file->getMimeType();
        } catch (\Throwable $e) {
            log_message('error', 'ClasesController::handleAttachmentUpload getMimeType failed: ' . $e->getMessage());
            return ['error' => 'No se pudo procesar el archivo. Inténtalo de nuevo.'];
        }

        // Igual que en Mensajes: para vídeo aceptamos cualquier subtipo
        // "video/*", el control de seguridad real es la lista blanca de
        // extensión + nombre aleatorio + fuera del webroot + sin ejecución.
        $mimeOk = in_array($mime, $allowed, true)
            || ($isVideo && is_string($mime) && str_starts_with($mime, 'video/'));

        if (!$mimeOk) {
            return ['error' => 'Tipo de archivo no permitido.'];
        }

        $ext = upload_allowed_extension($file->getClientExtension(), self::ATTACHMENT_EXTENSIONS);
        if ($ext === null) {
            return ['error' => 'Extensión de archivo no permitida.'];
        }

        // Fuera del webroot: solo se sirve por ClasesController::downloadAttachment().
        $uploadDir = upload_private_dir('clases');
        upload_harden_dir($uploadDir);

        $newName = bin2hex(random_bytes(16)) . '.' . $ext;
        try {
            $file->move($uploadDir, $newName);
        } catch (\Throwable $e) {
            log_message('error', 'ClasesController::handleAttachmentUpload move failed: ' . $e->getMessage());
            return ['error' => 'No se pudo guardar el archivo. Inténtalo de nuevo.'];
        }

        return [
            'path' => upload_stored_path('clases', $newName),
            'name' => $file->getClientName(),
            'size' => $file->getSize(),
            'mime' => $mime,
        ];
    }

    // ────────────────────────────────────────────────────────────────
    //  Pasar Lista — Vista semanal (admin/superadmin)
    // ────────────────────────────────────────────────────────────────

    public function pasarListaIndex()
    {
        $weekOffset = (int)($this->request->getGet('semana') ?? 0);
        $search     = trim($this->request->getGet('buscar') ?? '');

        $data = $this->clasesService->getWeekSessions($weekOffset, $search);

        return view('clases/pasar_lista_semanal', [
            'title'        => 'Pasar lista',
            'pageTitle'    => 'Pasar lista',
            'pageSubtitle' => 'Asistencia por sesión de la semana',
            'isAdmin'      => $this->isAdmin(),
            'weekData'     => $data,
            'search'       => $search,
        ]);
    }

    // ────────────────────────────────────────────────────────────────
    //  Pasar Lista — por sesión individual (único punto de marcado)
    // ────────────────────────────────────────────────────────────────

    /**
     * ¿Puede el usuario actual ver y mover bonos desde Pasar lista?
     * Admin, superadmin y coach (este último solo en sesiones donde es entrenador,
     * lo comprueba guardBonoAction()). Staff sigue sin ver bonos.
     */
    protected function canManageBonos(): bool
    {
        return in_array($this->currentRole(), ['superadmin', 'admin', 'coach'], true);
    }

    public function pasarLista(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        // Añadir bono activo a cada jugador
        $bonoModel = new \App\Models\PlayerBonoModel();
        $db        = \Config\Database::connect();
        $today     = date('Y-m-d');

        foreach ($session['players'] as &$p) {
            $activeBono = $db->table('player_bonos pb')
                ->select('pb.id, pb.sessions_remaining, pb.expires_at, bt.name AS bono_name')
                ->join('bono_types bt', 'bt.id = pb.bono_type_id')
                ->where('pb.player_id', (int)$p['user_id'])
                ->where('pb.sessions_remaining >', 0)
                ->groupStart()
                    ->where('pb.expires_at IS NULL')
                    ->orWhere('pb.expires_at >=', $today)
                ->groupEnd()
                ->orderBy('pb.created_at', 'ASC')
                ->get()->getRowArray();

            $p['active_bono'] = $activeBono ?: null;

            // Todos los bonos que puede gastar (si hay varios, se elige a mano).
            $p['usable_bonos'] = $bonoModel->getUsableBonos((int)$p['user_id']);

            // Bono del que ya se descontó esta sesión (para mostrarlo / cambiarlo).
            $p['deducted_bono'] = null;
            if (!empty($p['bono_deducted_at']) && !empty($p['bono_deducted_from_id'])) {
                $p['deducted_bono'] = $db->table('player_bonos pb')
                    ->select('pb.id, bt.name AS bono_name')
                    ->join('bono_types bt', 'bt.id = pb.bono_type_id', 'left')
                    ->where('pb.id', (int)$p['bono_deducted_from_id'])
                    ->get()->getRowArray() ?: null;
            }
        }
        unset($p);

        return view('clases/pasar_lista', [
            'canBonos'       => $this->canManageBonos(),
            'title'          => 'Pasar lista — ' . $session['title'],
            'pageTitle'      => 'Pasar lista',
            'pageSubtitle'   => $session['title'],
            'session'        => $session,
            'isAdmin'        => $this->isAdmin(),
            'absenceReasons' => ['Enfermedad', 'Viaje', 'Personal', 'Sin aviso', 'Lesión', 'Otro'],
            // Personas externas de la clase (sin datos personales: aquí solo se marca si vinieron).
            'externos'       => (new \App\Services\ExternosService())->forSession($id, false),
        ]);
    }

    public function guardarLista(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para gestionar esta sesión.');
            return redirect()->to('/clases');
        }

        // Solo se pasa lista sobre sesiones programadas. Una cerrada hay que
        // reabrirla primero (invariante "cerrada = bloqueada").
        if (($session['status'] ?? '') !== 'scheduled') {
            session()->setFlashdata('error', ($session['status'] ?? '') === 'completed'
                ? 'La sesión está cerrada. Pulsa "Reabrir sesión" para editar la asistencia.'
                : 'Esta sesión no admite cambios de asistencia en su estado actual.');
            return redirect()->to('/clases/' . $id . '/lista');
        }

        $res = $this->clasesService->guardarLista(
            $id,
            $this->currentUserId(),
            $this->request->getPost('attendance') ?? [],
            $this->request->getPost('absence_reason') ?? [],
            $this->request->getPost('absence_notes') ?? []
        );

        // Asistencia de las personas externas (clase de prueba / suelta), en el mismo guardado.
        $extRes = (new \App\Services\ExternosService())->saveAttendanceMap($id, (array) ($this->request->getPost('externo_attendance') ?? []));

        $devueltos = (int) ($res['bonos_devueltos'] ?? 0);
        $cierre    = '';

        // "Guardar y cerrar": un solo gesto para no dejar la sesión a medias.
        $cerrar = (string) $this->request->getPost('cerrar') === '1';
        if ($cerrar && ($session['status'] ?? '') === 'scheduled') {
            $cierreResult = $this->clasesService->cerrarSesion($id, $this->currentUserId());
            $this->flagRenewalOffer($cierreResult);
            $cierre = ' y sesión cerrada (puedes reabrirla si necesitas corregir algo)';
        }

        $msg = 'Asistencia guardada' . $cierre . '.';
        if ($cerrar && $extRes['pending'] > 0) {
            $msg .= ' Ojo: ' . $this->plural($extRes['pending'], 'queda 1 persona externa', 'quedan ' . $extRes['pending'] . ' personas externas')
                  . ' sin marcar si vino; reabre la sesión para marcarla.';
        }
        if ($devueltos > 0 && $this->canManageBonos()) {
            $msg .= " Se {$this->plural($devueltos, 'ha devuelto', 'han devuelto')} {$devueltos} "
                  . $this->plural($devueltos, 'bono', 'bonos')
                  . " al cambiar la asistencia de {$this->plural($devueltos, 'un alumno', 'varios alumnos')}.";
        }
        $auto = (int) ($res['bonos_auto'] ?? 0);
        if ($auto > 0) {
            $msg .= " Se {$this->plural($auto, 'ha descontado', 'han descontado')} {$auto} "
                  . $this->plural($auto, 'sesión', 'sesiones')
                  . ' automáticamente (falta sin justificar o aviso tardío). Se puede devolver desde esta misma lista.';
        }
        session()->setFlashdata('success', $msg);

        return redirect()->to('/clases/' . $id . '/lista');
    }

    public function deductBono(int $id, int $playerId)
    {
        if ($resp = $this->guardBonoAction($id)) {
            return $resp;
        }
        // La asistencia elegida en el selector (aún sin guardar) viaja en el
        // cuerpo: descontar bono también la registra.
        $want = $this->request->getJsonVar('attendance')
            ?? $this->request->getPost('attendance');
        // Bono elegido a mano (obligatorio si el alumno tiene varios).
        $bonoId = (int) ($this->request->getJsonVar('bono_id') ?? $this->request->getPost('bono_id'));

        return $this->response->setJSON(
            $this->clasesService->deductBonoForPlayer($id, $playerId, $want ? (string) $want : null, $bonoId ?: null)
        );
    }

    /** Cambiar el bono del que se descontó la sesión de un alumno. */
    public function changeBono(int $id, int $playerId)
    {
        if ($resp = $this->guardBonoAction($id)) {
            return $resp;
        }
        $bonoId = (int) ($this->request->getJsonVar('bono_id') ?? $this->request->getPost('bono_id'));
        if ($bonoId <= 0) {
            return $this->response->setJSON(['success' => false, 'error' => 'Elige el bono al que quieres pasar la sesión.']);
        }

        return $this->response->setJSON(
            $this->clasesService->changeBonoForPlayer($id, $playerId, $bonoId)
        );
    }

    /** Devolver (revertir) el bono descontado a un alumno de una sesión. */
    public function refundBono(int $id, int $playerId)
    {
        if ($resp = $this->guardBonoAction($id)) {
            return $resp;
        }
        return $this->response->setJSON(
            $this->clasesService->refundBonoForPlayer($id, $playerId)
        );
    }

    /**
     * Guarda común de las acciones AJAX de bono: la sesión existe y el usuario
     * puede gestionarla. Devuelve una respuesta JSON de error o null si todo OK.
     */
    private function guardBonoAction(int $sessionId)
    {
        // Admin y coach mueven bonos; staff pasa lista pero no ve ni mueve bonos.
        if (!$this->canManageBonos()) {
            return $this->response->setStatusCode(403)
                ->setJSON(['success' => false, 'error' => 'No tienes permiso para gestionar los bonos.']);
        }
        $session = $this->clasesService->getSession($sessionId);
        if (!$session) {
            return $this->response->setStatusCode(404)
                ->setJSON(['success' => false, 'error' => 'Sesión no encontrada.']);
        }
        if (!$this->isAssignedOrAdmin($session)) {
            return $this->response->setStatusCode(403)
                ->setJSON(['success' => false, 'error' => 'No tienes permiso para gestionar esta sesión.']);
        }
        if (($session['status'] ?? '') !== 'scheduled') {
            return $this->response->setStatusCode(409)
                ->setJSON(['success' => false, 'error' => 'La sesión no está programada. Reábrela para gestionar los bonos.']);
        }
        return null;
    }

    // ────────────────────────────────────────────────────────────────
    //  Entrenadores
    // ────────────────────────────────────────────────────────────────

    public function addCoach(int $id)
    {
        $result = $this->clasesService->addCoach($id, (int)$this->request->getPost('user_id'));

        session()->setFlashdata(
            $result['success'] ? 'success' : 'error',
            $result['success'] ? 'Entrenador añadido.' : ($result['error'] ?? 'Error.')
        );

        return redirect()->to('/clases/' . $id);
    }

    public function removeCoach(int $id, int $coachId)
    {
        $r = $this->clasesService->removeCoach($id, $coachId);
        session()->setFlashdata($r['success'] ? 'success' : 'error', $r['success'] ? 'Entrenador eliminado.' : $r['error']);
        return redirect()->to('/clases/' . $id);
    }

    /**
     * Cambia el responsable de una sesión (y, si se pide, de las siguientes
     * de la misma clase recurrente). TICKET-011.
     */
    public function changeResponsible(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para cambiar el responsable de esta sesión.');
            return redirect()->to('/clases/' . $id);
        }

        $raw       = $this->request->getPost('user_id');
        $newUserId = ($raw === '' || $raw === null) ? null : (int) $raw;
        $scope     = $this->request->getPost('scope') === 'series' ? 'series' : 'single';

        $result = $this->clasesService->changeResponsible($id, $newUserId, $scope, (int) $this->currentUserId());

        if (!$result['success']) {
            session()->setFlashdata('error', $result['error'] ?? 'No se pudo cambiar el responsable.');
            return redirect()->to('/clases/' . $id);
        }

        $count = $result['sessions_changed'];
        $msg   = $count > 1
            ? "Responsable actualizado en {$count} sesiones."
            : 'Responsable actualizado.';
        session()->setFlashdata('success', $msg);
        return redirect()->to('/clases/' . $id);
    }

    /**
     * Cambio rápido del campo/instalación de una sesión desde su ficha,
     * sin tener que abrir el formulario completo de "Editar sesión".
     * Solo esta sesión (no toca el resto de la serie).
     */
    public function changeLocation(int $id)
    {
        $session = $this->clasesService->getSession($id);
        if (!$session) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if (!$this->isAssignedOrAdmin($session)) {
            session()->setFlashdata('error', 'No tienes permiso para cambiar el campo de esta sesión.');
            return redirect()->to('/clases/' . $id);
        }
        if ($session['status'] !== 'scheduled') {
            session()->setFlashdata('error', 'No se puede cambiar el campo de una sesión cerrada o cancelada.');
            return redirect()->to('/clases/' . $id);
        }

        $locationId     = $this->request->getPost('location_id');
        $locationCustom = trim((string) $this->request->getPost('location_custom'));

        $ok = $this->clasesService->updateSession($id, [
            'location_id'     => $locationId !== '' ? $locationId : '',
            'location_custom' => $locationCustom,
        ]);

        session()->setFlashdata($ok ? 'success' : 'error', $ok ? 'Campo actualizado.' : 'No se pudo cambiar el campo.');
        return redirect()->to('/clases/' . $id);
    }

    // ────────────────────────────────────────────────────────────────
    //  Jugadores
    // ────────────────────────────────────────────────────────────────

    public function addPlayer(int $id)
    {
        $result = $this->clasesService->addPlayer($id, $this->request->getPost());

        $msg = 'Jugador añadido.';
        if (!empty($result['success']) && ($result['coverage'] ?? null) === BonoCoverageService::UNCOVERED) {
            $msg .= ' Ojo: no tiene saldo de bono para esta clase (queda como pendiente de bono; si asiste, se registrará una deuda).';
        } elseif (!empty($result['success']) && ($result['coverage'] ?? null) === BonoCoverageService::AT_RISK) {
            $msg .= ' Ojo: su bono caduca antes de esta clase; puedes ampliarlo desde Bonos.';
        }

        session()->setFlashdata(
            $result['success'] ? 'success' : 'error',
            $result['success'] ? $msg : ($result['error'] ?? 'Error.')
        );

        return redirect()->to('/clases/' . $id);
    }

    public function removePlayer(int $id, int $playerId)
    {
        // v1.33.0: no se quita a un alumno que ya tiene asistencia, aviso o bono en la sesión.
        $r = $this->clasesService->removePlayer($id, $playerId);
        session()->setFlashdata($r['success'] ? 'success' : 'error', $r['success'] ? 'Jugador quitado de la sesión.' : $r['error']);
        return redirect()->to('/clases/' . $id);
    }

    /**
     * Aviso (texto) si al guardar la lista de alumnos alguno no se pudo quitar
     * por tener histórico en esa sesión (v1.33.0). Vacío si no hubo ninguno.
     */
    protected function keptPlayersNotice(): string
    {
        $kept = $this->clasesService->takeKeptPlayers();
        if (!$kept) {
            return '';
        }
        $ids   = array_values(array_unique(array_column($kept, 'user_id')));
        $names = array_column((new \App\Models\UserModel())->select('id, name')->whereIn('id', $ids)->findAll(), 'name');
        return ' No se ' . $this->plural(count($names), 'ha quitado a', 'ha quitado a') . ' ' . implode(', ', $names)
             . ': ya tiene asistencia, aviso de ausencia o bono registrado en alguna sesión (marca su ausencia en lugar de quitarlo).';
    }
}
