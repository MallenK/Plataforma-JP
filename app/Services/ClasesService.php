<?php

namespace App\Services;

use App\Models\ClassModel;
use App\Models\ClassSessionModel;
use App\Models\ClassSessionCoachModel;
use App\Models\ClassSessionPlayerModel;
use App\Models\ClassSessionAttachmentModel;
use App\Models\PlayerBonoModel;
use App\Models\NotificationModel;
use App\Models\UserModel;

class ClasesService
{
    /**
     * Roles que pueden figurar como responsable técnico de una sesión
     * (selector "Entrenadores" / session_type = 'coach').
     * admin y superadmin se incluyen porque también imparten clases.
     */
    public const RESPONSABLE_TECNICO_ROLES = ['coach', 'admin', 'superadmin'];

    /**
     * Roles que pueden figurar como responsable de staff de una sesión
     * (selector "Staff responsable" / session_type = 'staff').
     */
    public const RESPONSABLE_STAFF_ROLES = ['staff', 'admin', 'superadmin'];

    protected ClassModel $classModel;
    protected ClassSessionModel $sessionModel;
    protected ClassSessionCoachModel $coachModel;
    protected ClassSessionPlayerModel $playerModel;
    protected ClassSessionAttachmentModel $attachmentModel;
    protected $db;

    public function __construct()
    {
        $this->classModel      = new ClassModel();
        $this->sessionModel    = new ClassSessionModel();
        $this->coachModel      = new ClassSessionCoachModel();
        $this->playerModel     = new ClassSessionPlayerModel();
        $this->attachmentModel = new ClassSessionAttachmentModel();
        $this->db              = \Config\Database::connect();
    }

    // ────────────────────────────────────────────────────────────────
    //  Validación / normalización de horas
    // ────────────────────────────────────────────────────────────────

    /**
     * Normaliza una hora a formato 'HH:MM' de 24h.
     * Acepta '9:5', '09:05', '09:05:00', ' 09:05 '. Devuelve null si no es
     * una hora válida (fuera de rango, texto, vacío…).
     */
    /** Antelación mínima (horas) con la que el alumno debe avisar de una ausencia. */
    public const ABSENCE_NOTICE_HOURS = 24;

    /**
     * Momento límite para avisar de una ausencia: ABSENCE_NOTICE_HOURS antes
     * del inicio de la clase. Null si la sesión no tiene fecha/hora válidas.
     */
    public static function absenceNoticeDeadline(array $session, ?int $hours = null): ?\DateTimeImmutable
    {
        $date  = $session['session_date'] ?? '';
        $start = self::normalizeTime($session['start_time'] ?? null);
        if ($date === '' || $start === null) {
            return null;
        }

        try {
            $startAt = new \DateTimeImmutable($date . ' ' . $start . ':00');
        } catch (\Exception $e) {
            return null;
        }

        return $startAt->modify('-' . ($hours ?? self::ABSENCE_NOTICE_HOURS) . ' hours');
    }

    /**
     * ¿Llega tarde el aviso? True si ya pasó el límite (24 h antes del inicio).
     * Justo en el límite todavía se considera a tiempo.
     */
    public static function isLateAbsenceNotice(array $session, ?\DateTimeInterface $now = null, ?int $hours = null): bool
    {
        $deadline = self::absenceNoticeDeadline($session, $hours);
        if ($deadline === null) {
            return false;
        }

        return ($now ?? new \DateTimeImmutable()) > $deadline;
    }

    /** Regla de avisos para la vista del alumno. En esta versión no hay descuento automático. */
    public function noticePolicy(): array
    {
        return ['auto' => false, 'hours' => self::ABSENCE_NOTICE_HOURS];
    }

    public static function normalizeTime(?string $time): ?string
    {
        $time = trim((string) $time);
        if ($time === '' || ! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $time, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h > 23 || $min > 59) {
            return null;
        }
        return sprintf('%02d:%02d', $h, $min);
    }

    /**
     * Resuelve y valida el par (start_time, end_time) de una sesión.
     * - start_time es obligatorio y debe ser una hora válida.
     * - end_time es opcional: si falta, se calcula como start + 1h.
     * - end_time, si se indica, debe ser posterior a start_time.
     *
     * @return array{start:?string, end:?string, error:?string}
     */
    private function resolveTimes(array $data): array
    {
        $start = self::normalizeTime($data['start_time'] ?? null);
        if ($start === null) {
            return ['start' => null, 'end' => null, 'error' => 'La hora de inicio es obligatoria y debe tener el formato HH:MM.'];
        }

        $rawEnd = trim((string) ($data['end_time'] ?? ''));
        if ($rawEnd === '') {
            $end = date('H:i', strtotime($start) + 3600);
        } else {
            $end = self::normalizeTime($rawEnd);
            if ($end === null) {
                return ['start' => null, 'end' => null, 'error' => 'La hora de fin no es válida (formato HH:MM).'];
            }
            // '00:00' como fin = medianoche del día siguiente (sesión que cruza medianoche): se permite.
            if ($end !== '00:00' && $end <= $start) {
                return ['start' => null, 'end' => null, 'error' => 'La hora de fin debe ser posterior a la hora de inicio.'];
            }
        }

        return ['start' => $start, 'end' => $end, 'error' => null];
    }

    // ────────────────────────────────────────────────────────────────
    //  Crear
    // ────────────────────────────────────────────────────────────────

    public function createSession(array $data, int $userId): array
    {
        $type = ($data['type'] ?? 'single') === 'recurring' ? 'recurring' : 'single';

        if ($type === 'recurring') {
            return $this->createRecurring($data, $userId);
        }

        if (empty(trim($data['title'] ?? ''))) {
            return ['success' => false, 'error' => 'El título es obligatorio.'];
        }
        if (empty($data['session_date'] ?? '') || strtotime((string) $data['session_date']) === false) {
            return ['success' => false, 'error' => 'La fecha es obligatoria.'];
        }

        $times = $this->resolveTimes($data);
        if ($times['error'] !== null) {
            return ['success' => false, 'error' => $times['error']];
        }
        $data['start_time'] = $times['start'];
        $data['end_time']   = $times['end'];

        // Con una persona externa (clase puntual) no hace falta un alumno registrado:
        // el controller ya validó sus datos y marcó externo_validated.
        if ($err = self::participantsError($data['coach_ids'] ?? [], $data['player_ids'] ?? [], !empty($data['externo_validated']))) {
            return ['success' => false, 'error' => $err];
        }

        $id = $this->insertSingle($data, $userId);
        if (!$id) {
            $errors = $this->sessionModel->errors();
            return ['success' => false, 'error' => !empty($errors) ? implode(' ', $errors) : 'Error al crear la sesión.'];
        }

        $this->syncCoaches($id, $data['coach_ids'] ?? []);
        $this->syncPlayers($id, $data['player_ids'] ?? [], $data['player_coach_map'] ?? []);
        $this->notices()->created([$id], $userId);

        return ['success' => true, 'id' => $id, 'count' => 1];
    }

    /** Avisos de clases (alta, cambios, cancelación, recordatorio). Nunca lanza. */
    private function notices(): ClassNoticeService
    {
        return $this->noticeService ??= new ClassNoticeService($this->db);
    }

    private ?ClassNoticeService $noticeService = null;

    /** Quien hace la acción (sesión web). 0 en CLI/cron: sin remitente no se avisa. */
    private function actorId(): int
    {
        try {
            return (int) session('id');
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Toda clase necesita, como mínimo, un responsable (entrenador o staff) y
     * un alumno. Devuelve el mensaje de error, o null si se cumple. Pura.
     */
    public static function participantsError($coachIds, $playerIds, bool $hasExternal = false): ?string
    {
        $ids = static fn($v) => array_filter(array_map('intval', (array) $v), static fn($i) => $i > 0);
        $noCoach  = $ids($coachIds) === [];
        // Una persona externa (clase de prueba / suelta) cuenta como «quien recibe la clase».
        $noPlayer = $ids($playerIds) === [] && !$hasExternal;
        if ($noCoach && $noPlayer) {
            return 'Una clase necesita al menos un entrenador y un alumno.';
        }
        if ($noCoach) {
            return 'Asigna un entrenador (o staff responsable): una clase no puede quedar sin responsable.';
        }
        if ($noPlayer) {
            return 'Añade al menos un alumno: una clase no puede quedar sin alumnos.';
        }
        return null;
    }

    /**
     * Motivo por el que una clase SIN alumnos no se puede eliminar, o null.
     * Sin alumnos no hay asistencia, bonos ni cobros: es un error o una
     * prueba y se puede borrar aunque ya haya pasado. Solo se conserva si
     * alguien le subió archivos (se cancela en su lugar). Pura.
     */
    public static function emptySessionDeletionBlocker(int $players, int $attachments): ?string
    {
        if ($players > 0) {
            return 'La clase tiene alumnos: no es una clase vacía.';
        }
        if ($attachments > 0) {
            return 'La clase tiene archivos adjuntos: ábrela y cancélala en lugar de eliminarla.';
        }
        return null;
    }

    /**
     * Elimina una clase que no tiene ningún alumno (error, prueba o restos de
     * un alumno quitado o borrado). Deja en auditoría una foto de la sesión.
     *
     * @return array{success:bool,error?:string}
     */
    public function deleteEmptySession(int $id, ?int $actorId = null, string $reason = 'Clase sin alumnos'): array
    {
        $session = $this->sessionModel->find($id);
        if (!$session) {
            return ['success' => false, 'error' => 'Sesión no encontrada.'];
        }
        $players = (int) $this->db->table('class_session_players')->where('session_id', $id)->countAllResults();
        // Una persona externa (clase de prueba / suelta) también es «alguien en la clase»: no se borra.
        if ($this->db->tableExists('class_session_guests')) {
            $players += (int) $this->db->table('class_session_guests')->where('session_id', $id)->countAllResults();
        }
        $files   = $this->db->tableExists('class_session_attachments')
            ? (int) $this->db->table('class_session_attachments')->where('session_id', $id)->countAllResults()
            : 0;
        if ($blocker = self::emptySessionDeletionBlocker($players, $files)) {
            return ['success' => false, 'error' => $blocker];
        }
        $coaches = $this->db->table('class_session_coaches')->where('session_id', $id)->get()->getResultArray();

        AuditService::record('class_session', $id, AuditService::DELETE,
            ['session' => $session, 'coaches' => $coaches], null, $reason, $actorId);

        $this->db->table('class_session_coaches')->where('session_id', $id)->delete();
        $this->sessionModel->delete($id);
        return ['success' => true];
    }

    private function insertSingle(array $data, int $userId, ?int $classId = null): int
    {
        $fmt  = in_array($data['class_format'] ?? '', ['individual', 'pareja']) ? $data['class_format'] : 'individual';
        $sType = in_array($data['session_type'] ?? '', ['coach', 'staff']) ? $data['session_type'] : 'coach';

        // Salvaguarda: nunca persistir horas inválidas aunque un caller se
        // salte resolveTimes(). start_time es NOT NULL en BD.
        $start = self::normalizeTime($data['start_time'] ?? null);
        if ($start === null) {
            throw new \InvalidArgumentException('ClasesService::insertSingle recibió start_time inválido: ' . var_export($data['start_time'] ?? null, true));
        }
        $end = self::normalizeTime($data['end_time'] ?? null) ?? date('H:i', strtotime($start) + 3600);

        return (int)$this->sessionModel->insert([
            'class_id'        => $classId ?? ($data['class_id'] ?? null),
            'title'           => trim($data['title']),
            'session_date'    => $data['session_date'],
            'start_time'      => $start,
            'end_time'        => $end,
            'location_id'     => ($data['location_id'] ?? '') ?: null,
            'location_custom' => ($data['location_custom'] ?? '') ?: null,
            'focus'           => ($data['focus'] ?? '') ?: null,
            'pre_notes'       => ($data['pre_notes'] ?? '') ?: null,
            'post_notes'      => ($data['post_notes'] ?? '') ?: null,
            'status'          => 'scheduled',
            'created_by'      => $userId,
            'class_format'    => $fmt,
            'session_type'    => $sType,
        ]);
    }

    private function createRecurring(array $data, int $userId): array
    {
        $days = array_map('intval', (array)($data['recurrence_days'] ?? []));

        if (empty(trim($data['title'] ?? ''))) {
            return ['success' => false, 'error' => 'El título es obligatorio.'];
        }
        // Fechas de la serie: por patrón (días + inicio + nº de clases y/o fecha
        // límite) o, si el admin desmarcó "mismo día y hora", por calendario
        // clase a clase (`custom_schedule`). Misma función que la vista previa.
        $series = self::resolveSeriesDates($data);
        if (!$series['ok']) {
            return ['success' => false, 'error' => $series['error']];
        }
        $days     = $series['days'];
        $schedule = $series['schedule'];
        $data['recurrence_start'] = $series['schedule'] ? $series['start'] : $data['recurrence_start'];
        $data['recurrence_end']   = $series['end'];
        if ($schedule && empty($data['start_time'])) {
            $data['start_time'] = $schedule[0]['start'];
            $data['end_time']   = $schedule[0]['end'];
        }
        $timeByDate = [];
        foreach ($schedule ?? [] as $it) {
            $timeByDate[$it['date']] = ['start_time' => $it['start'], 'end_time' => $it['end']];
        }

        $times = $this->resolveTimes($data);
        if ($times['error'] !== null) {
            return ['success' => false, 'error' => $times['error']];
        }
        $data['start_time'] = $times['start'];
        $data['end_time']   = $times['end'];

        if ($err = self::participantsError($data['coach_ids'] ?? [], $data['player_ids'] ?? [])) {
            return ['success' => false, 'error' => $err];
        }

        // TICKET-013: la serie no se genera a ciegas — se cruza con el saldo de
        // bono de cada alumno ANTES de crear nada (ni siquiera la plantilla).
        $dates    = $series['dates'];
        $playerIds = array_values(array_unique(array_filter(array_map('intval', (array) ($data['player_ids'] ?? [])))));
        $plan = $this->planSeriesCoverage($playerIds, $dates);
        if (!$plan['success']) {
            return $plan;
        }
        $dates    = $plan['dates'];
        $coverage = $plan['coverage'];

        // Guardar plantilla
        $fmt = in_array($data['class_format'] ?? '', ['individual', 'pareja']) ? $data['class_format'] : 'individual';
        try {
            $classId = (int)$this->classModel->insert([
                'title'                   => trim($data['title']),
                'description'             => ($data['description'] ?? '') ?: null,
                'type'                    => 'recurring',
                'class_format'            => $fmt,
                'recurrence_days'         => json_encode($days),
                'recurrence_start'        => $data['recurrence_start'],
                'recurrence_end'          => $data['recurrence_end'],
                'recurrence_time_start'   => $data['start_time'],
                'recurrence_time_end'     => $data['end_time'],
                'default_location_id'     => ($data['location_id'] ?? '') ?: null,
                'default_location_custom' => ($data['location_custom'] ?? '') ?: null,
                'default_focus'           => ($data['focus'] ?? '') ?: null,
                'created_by'              => $userId,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'ClasesService::createRecurring insert classes failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Error al crear la plantilla recurrente: ' . $e->getMessage()];
        }

        if (!$classId) {
            $errors = $this->classModel->errors();
            $msg    = !empty($errors) ? implode(' ', $errors) : 'Error al crear la plantilla recurrente.';
            log_message('error', 'ClasesService::createRecurring insert returned 0. Errors: ' . $msg);
            return ['success' => false, 'error' => $msg];
        }

        // Generar sesiones (solo las fechas que el plan de cobertura deja pasar)
        $ids = [];
        foreach ($dates as $date) {
            $sessionPlayers = $plan['players_by_date'][$date] ?? $playerIds;

            $sid = $this->insertSingle(array_merge($data, [
                'session_date' => $date,
            ], $timeByDate[$date] ?? []), $userId, $classId);

            if ($sid) {
                $ids[] = $sid;
                $this->syncCoaches($sid, $data['coach_ids'] ?? []);
                $this->syncPlayers($sid, $sessionPlayers, $data['player_coach_map'] ?? [], false);
                foreach ($sessionPlayers as $pid) {
                    $status = $coverage[$pid]['allocation'][$date]['status'] ?? null;
                    if ($status !== null) {
                        $this->db->table('class_session_players')
                            ->where('session_id', $sid)->where('user_id', $pid)
                            ->update(['bono_coverage' => $status]);
                    }
                }
            }
        }

        $this->notices()->created($ids, $userId);

        return [
            'success'  => true,
            'id'       => $ids[0] ?? null,
            'class_id' => $classId,
            'count'    => count($ids),
            'skipped'  => $plan['skipped'],
            'coverage' => $plan['payload'],
        ];
    }

    /**
     * Fechas (y horas) de una serie a partir de lo que llega del formulario.
     * ÚNICA fuente de verdad: la usan createRecurring() y la vista previa de
     * cobertura, así lo que se previsualiza es exactamente lo que se crea.
     *
     * Dos formas de pedirla:
     *  - Patrón: `recurrence_days[]` + `recurrence_start` + `recurrence_count`
     *    y/o `recurrence_end` (fecha límite). Vale el primer límite que se cumpla.
     *  - Calendario clase a clase: `custom_schedule` (JSON [{date,start,end}]),
     *    para cuando no todas las clases son el mismo día/hora.
     *
     * @return array{ok:bool,error?:string,dates?:string[],schedule?:?array,days?:int[],start?:string,end?:string}
     */
    public static function resolveSeriesDates(array $in): array
    {
        $days = array_values(array_unique(array_filter(array_map('intval', (array) ($in['recurrence_days'] ?? [])))));
        sort($days);

        $raw = trim((string) ($in['custom_schedule'] ?? ''));
        if ($raw !== '') {
            $p = self::parseCustomSchedule($raw);
            if (!$p['ok']) {
                return ['ok' => false, 'error' => $p['error']];
            }
            $items = $p['items'];
            $dates = array_column($items, 'date');
            if (empty($days)) {
                foreach ($dates as $d) {
                    $days[] = (int) date('N', strtotime($d));
                }
                $days = array_values(array_unique($days));
                sort($days);
            }
            return ['ok' => true, 'dates' => $dates, 'schedule' => $items, 'days' => $days, 'start' => $dates[0], 'end' => end($dates)];
        }

        $start = (string) ($in['recurrence_start'] ?? '');
        $end   = (string) ($in['recurrence_end'] ?? '');
        $count = (int) ($in['recurrence_count'] ?? 0);

        if (empty($days) || $start === '' || strtotime($start) === false) {
            return ['ok' => false, 'error' => 'Elige los días de la semana y la fecha de inicio de la serie.'];
        }
        if ($count <= 0 && $end === '') {
            return ['ok' => false, 'error' => 'Indica cuántas clases quieres o hasta qué fecha (o las dos cosas).'];
        }
        if ($count > BonoCoverageService::MAX_SERIES_SESSIONS) {
            return ['ok' => false, 'error' => 'Una serie puede tener como máximo ' . BonoCoverageService::MAX_SERIES_SESSIONS . ' clases.'];
        }
        if ($end !== '' && (strtotime($end) === false || strtotime($end) < strtotime($start))) {
            return ['ok' => false, 'error' => 'La fecha límite no puede ser anterior a la fecha de inicio.'];
        }

        $dates = BonoCoverageService::recurrenceDatesLimited($days, $start, $count, $end !== '' ? $end : null);
        if (empty($dates)) {
            return ['ok' => false, 'error' => 'Con esos días y fechas no sale ninguna clase. Revisa el inicio, la fecha límite y los días.'];
        }

        return ['ok' => true, 'dates' => $dates, 'schedule' => null, 'days' => $days, 'start' => $start, 'end' => end($dates)];
    }

    /**
     * Valida el calendario clase a clase (`custom_schedule`, JSON).
     * Cada clase: fecha Y-m-d, hora de inicio HH:MM y hora de fin opcional
     * (= inicio + 1 h). Máx. 60 clases, sin dos clases el mismo día.
     *
     * @return array{ok:bool,error?:string,items?:array<int,array{date:string,start:string,end:string}>}
     */
    public static function parseCustomSchedule(string $json): array
    {
        $rows = json_decode($json, true);
        if (!is_array($rows) || empty($rows)) {
            return ['ok' => false, 'error' => 'El calendario de la serie está vacío. Añade al menos una clase.'];
        }
        if (count($rows) > BonoCoverageService::MAX_SERIES_SESSIONS) {
            return ['ok' => false, 'error' => 'Una serie puede tener como máximo ' . BonoCoverageService::MAX_SERIES_SESSIONS . ' clases.'];
        }

        $items = [];
        $seen  = [];
        foreach (array_values($rows) as $i => $r) {
            $n    = $i + 1;
            $date = (string) ($r['date'] ?? '');
            $ts   = $date !== '' ? strtotime($date) : false;
            if ($ts === false || date('Y-m-d', $ts) !== $date) {
                return ['ok' => false, 'error' => "La clase {$n} no tiene una fecha válida."];
            }
            if (isset($seen[$date])) {
                return ['ok' => false, 'error' => 'Hay dos clases el mismo día (' . date('d/m/Y', $ts) . '). Cambia una de las dos.'];
            }
            $seen[$date] = true;

            $start = self::normalizeTime($r['start'] ?? null);
            if ($start === null) {
                return ['ok' => false, 'error' => "La clase {$n} (" . date('d/m', $ts) . ") no tiene una hora de inicio válida."];
            }
            $endRaw = $r['end'] ?? null;
            $end    = ($endRaw === null || $endRaw === '') ? date('H:i', strtotime($start) + 3600) : self::normalizeTime($endRaw);
            if ($end === null || ($end <= $start && $end !== '00:00')) {
                return ['ok' => false, 'error' => "En la clase {$n} (" . date('d/m', $ts) . ") la hora de fin debe ser posterior a la de inicio."];
            }
            $items[] = ['date' => $date, 'start' => $start, 'end' => $end];
        }

        usort($items, fn($a, $b) => [$a['date'], $a['start']] <=> [$b['date'], $b['start']]);
        return ['ok' => true, 'items' => $items];
    }

    /**
     * Cruza las fechas de una serie con el saldo de bono de sus alumnos
     * (TICKET-013). Solo INFORMA: nunca bloquea ni recorta la serie. Se crean
     * todas las sesiones; las que superan el saldo quedan marcadas
     * "pendiente de bono" (`bono_coverage = uncovered`) y la pantalla avisa con
     * una alerta simple antes de crear. Si el alumno asiste sin bono, abre deuda.
     *
     * @return array{success:bool,dates:string[],coverage:array,players_by_date:array,mode:null,skipped:int,payload:array}
     */
    private function planSeriesCoverage(array $playerIds, array $dates): array
    {
        $plan = [
            'success' => true, 'dates' => $dates, 'coverage' => [], 'players_by_date' => [],
            'mode' => null, 'skipped' => 0, 'payload' => [],
        ];
        if (empty($playerIds) || empty($dates)) {
            return $plan;
        }

        $coverage = (new BonoCoverageService($this->db))->analyze($playerIds, $dates);

        $plan['coverage'] = $coverage;
        $plan['payload']  = BonoCoverageService::payload($coverage);
        foreach ($dates as $date) {
            $plan['players_by_date'][$date] = $playerIds;
        }
        return $plan;
    }

    /**
     * Punto de entrada AJAX único para crear clases.
     * Soporta sesiones puntuales y recurrentes con todos los campos.
     */
    public function quickCreate(array $data, int $userId): array
    {
        $type = ($data['type'] ?? 'single') === 'recurring' ? 'recurring' : 'single';

        if (empty(trim($data['title'] ?? ''))) {
            return ['success' => false, 'error' => 'El título es obligatorio.'];
        }

        if ($type === 'recurring') {
            $result = $this->createRecurring($data, $userId);
            if (!$result['success']) {
                return $result;
            }
            return [
                'success'  => true,
                'id'       => $result['id'],
                'count'    => $result['count'] ?? 1,
                'class_id' => $result['class_id'] ?? null,
                'skipped'  => $result['skipped'] ?? 0,
                'coverage' => $result['coverage'] ?? [],
            ];
        }

        if (empty($data['session_date'] ?? '')) {
            return ['success' => false, 'error' => 'La fecha es obligatoria.'];
        }

        $times = $this->resolveTimes($data);
        if ($times['error'] !== null) {
            return ['success' => false, 'error' => $times['error']];
        }
        $data['start_time'] = $times['start'];
        $data['end_time']   = $times['end'];

        // Con una persona externa (clase puntual) no hace falta alumno registrado (ver ExternosService::createClass).
        if ($err = self::participantsError($data['coach_ids'] ?? [], $data['player_ids'] ?? [], !empty($data['externo_validated']))) {
            return ['success' => false, 'error' => $err];
        }

        try {
            $id = $this->insertSingle($data, $userId);
        } catch (\Throwable $e) {
            log_message('error', 'ClasesService::quickCreate insert error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Error al crear la sesión: ' . $e->getMessage()];
        }

        if (!$id) {
            $errors = $this->sessionModel->errors();
            $msg    = !empty($errors) ? implode(' ', $errors) : 'Error al crear la sesión.';
            log_message('error', 'ClasesService::quickCreate insert returned 0. Errors: ' . $msg);
            return ['success' => false, 'error' => $msg];
        }

        try {
            $this->syncCoaches($id, $data['coach_ids'] ?? []);
            $this->syncPlayers($id, $data['player_ids'] ?? [], $data['player_coach_map'] ?? []);
        } catch (\Throwable $e) {
            log_message('error', 'ClasesService::quickCreate sync error (session=' . $id . '): ' . $e->getMessage() . ' | ' . $e->getFile() . ':' . $e->getLine());
        }

        $this->notices()->created([$id], $userId);

        $session = $this->sessionModel->find($id);
        return [
            'success' => true,
            'id'      => $id,
            'title'   => $session['title'],
            'date'    => $session['session_date'],
            'count'   => 1,
        ];
    }

    // ────────────────────────────────────────────────────────────────
    //  Leer
    // ────────────────────────────────────────────────────────────────

    /**
     * Próximas clases (programadas, de hoy en adelante) en las que participa un
     * alumno, con su estado de cobertura de bono. Para la ficha del bono.
     *
     * @return array{items:array<int,array>,total:int}
     */
    public function getUpcomingSessionsForPlayer(int $playerId, int $limit = 10, ?string $today = null): array
    {
        $today = $today ?: date('Y-m-d');

        $base = fn() => $this->db->table('class_session_players csp')
            ->join('class_sessions cs', 'cs.id = csp.session_id')
            ->where('csp.user_id', $playerId)
            ->where('cs.status', 'scheduled')
            ->where('cs.session_date >=', $today);

        $total = (int) $base()->countAllResults();
        if ($total === 0) {
            return ['items' => [], 'total' => 0];
        }

        $items = $base()
            ->select('cs.id, cs.title, cs.session_date, cs.start_time, cs.end_time, cs.class_format, cs.location_custom,'
                . ' csp.attendance, csp.bono_coverage, csp.bono_deducted_at,'
                . ' (SELECT l.name FROM locations l WHERE l.id = cs.location_id) AS location_name,'
                . ' (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ", ")'
                . '    FROM class_session_coaches csc JOIN users u ON u.id = csc.user_id'
                . '   WHERE csc.session_id = cs.id) AS coach_names', false)
            ->orderBy('cs.session_date', 'ASC')
            ->orderBy('cs.start_time', 'ASC')
            ->limit($limit)
            ->get()->getResultArray();

        // Cobertura en vivo (saldo de hoy), no la marca guardada.
        $live = (new BonoCoverageService($this->db))->liveMarks([$playerId], $today)[$playerId] ?? [];
        foreach ($items as &$it) {
            if (isset($live[(int) $it['id']])) {
                $it['bono_coverage'] = $live[(int) $it['id']];
            }
        }
        unset($it);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Decide si el calendario debe filtrarse por "solo mis sesiones"
     * (join por class_session_coaches). Coach/staff lo aplican siempre;
     * admin/superadmin solo cuando piden explícitamente "Mis clases"
     * ($onlyMine) — toggle documentado en
     * docs/clases/PROPUESTA-calendario-dual-admin-coach.md.
     */
    public static function shouldFilterCalendarByOwnSessions(string $role, bool $onlyMine): bool
    {
        return in_array($role, ['coach', 'staff'], true)
            || ($onlyMine && in_array($role, ['admin', 'superadmin'], true));
    }

    /**
     * Traduce el único parámetro `?scope=` del calendario (Clases y
     * Dashboard) a los dos argumentos que espera getSessionsForCalendar().
     * Un solo parámetro en la URL/localStorage es más simple de mantener
     * sincronizado que dos independientes; la vista sigue usando la clave
     * `jp_cal_scope` de antes (TICKET-011 amplía su vocabulario):
     *
     *   'all'            → todo (comportamiento de siempre)
     *   'mine'           → toggle "Mis clases" (admin/superadmin, v1.7.0)
     *   'none'           → "Sin responsable asignado"
     *   'coach:<id>' / 'staff:<id>' / 'admin:<id>' → "Ver calendario de <persona>"
     *
     * Se aplica igual para cualquier rol; es getSessionsForCalendar() quien
     * ignora $responsableFilter si el rol no es admin/superadmin.
     *
     * @return array{onlyMine: bool, responsableFilter: ?string}
     */
    public static function parseScopeParam(?string $scope): array
    {
        $scope = (string) $scope;

        if ($scope === 'mine') {
            return ['onlyMine' => true, 'responsableFilter' => null];
        }
        if ($scope === 'none') {
            return ['onlyMine' => false, 'responsableFilter' => 'none'];
        }
        if (preg_match('/^(?:coach|staff|admin):(\d+)$/', $scope, $m)) {
            return ['onlyMine' => false, 'responsableFilter' => $m[1]];
        }
        return ['onlyMine' => false, 'responsableFilter' => null];
    }

    /**
     * Texto de "quién viene" para una tarjeta del calendario: el nombre del
     * alumno (o el título de la clase si no hay ninguno, ver
     * attachResponsable()) importa más que el título — varias clases
     * recurrentes comparten nombre genérico ("Tecnificación Grupo I") y no
     * dice quién asiste.
     *
     * 0 alumnos → null (el caller usa el título); 1 o 2 (pareja) → sus
     * nombres; más (clase de grupo) → el primero + cuántos más.
     *
     * @param string[] $names Nombres ya ordenados (ver attachResponsable()).
     */
    public static function playerLabel(array $names): ?string
    {
        $count = count($names);

        return match (true) {
            $count === 0 => null,
            $count <= 2  => implode(', ', $names),
            default      => $names[0] . ' +' . ($count - 1),
        };
    }

    /**
     * @param bool $onlyMine Fuerza el filtro "solo mis sesiones" también
     *                       para admin/superadmin (ver
     *                       shouldFilterCalendarByOwnSessions()).
     * @param string|null $responsableFilter Solo admin/superadmin (TICKET-011):
     *                       'none' = sesiones sin responsable asignado;
     *                       un ID numérico (string) = solo las de esa persona.
     *                       Independiente de $onlyMine (si ambos llegan,
     *                       gana $responsableFilter). Ignorado para el resto
     *                       de roles: un coach/staff/alumno nunca puede ver
     *                       el calendario de otra persona por esta vía.
     */
    public function getSessionsForCalendar(
        int $year,
        int $month,
        int $userId,
        string $role,
        bool $onlyMine = false,
        ?string $responsableFilter = null
    ): array {
        $isPlayer    = in_array($role, ['alumno', 'player']);
        $isAdminRole = in_array($role, ['admin', 'superadmin'], true);
        $isCoachView = self::shouldFilterCalendarByOwnSessions($role, $onlyMine);
        $responsableFilter = $isAdminRole ? $responsableFilter : null;

        $start = sprintf('%04d-%02d-01', $year, $month);
        $end   = date('Y-m-t', strtotime($start));

        $select = 'cs.id, cs.title, cs.session_date, cs.start_time, cs.end_time, cs.status, cs.session_type, cs.lista_pasada_at';

        if ($isPlayer) {
            $sessions = $this->db->table('class_sessions cs')
                ->select($select)
                ->join('class_session_players csp', 'csp.session_id = cs.id')
                ->where('csp.user_id', $userId)
                ->where('cs.session_date >=', $start)
                ->where('cs.session_date <=', $end)
                ->orderBy('cs.session_date', 'ASC')
                ->orderBy('cs.start_time', 'ASC')
                ->get()->getResultArray();
        } elseif ($responsableFilter === 'none') {
            // Filtro "Sin responsable asignado" (solo admin/superadmin).
            $sessions = $this->db->table('class_sessions cs')
                ->select($select)
                ->where('cs.session_date >=', $start)
                ->where('cs.session_date <=', $end)
                ->where('NOT EXISTS (SELECT 1 FROM class_session_coaches csc WHERE csc.session_id = cs.id)', null, false)
                ->orderBy('cs.session_date', 'ASC')
                ->orderBy('cs.start_time', 'ASC')
                ->get()->getResultArray();
        } elseif ($responsableFilter !== null && ctype_digit($responsableFilter)) {
            // Filtro "Ver calendario de <entrenador/staff>" (solo admin/superadmin):
            // misma consulta que "Mis clases" pero para un ID elegido, no el propio.
            $sessions = $this->db->table('class_sessions cs')
                ->select($select)
                ->join('class_session_coaches csc', 'csc.session_id = cs.id')
                ->where('csc.user_id', (int) $responsableFilter)
                ->where('cs.session_date >=', $start)
                ->where('cs.session_date <=', $end)
                ->orderBy('cs.session_date', 'ASC')
                ->orderBy('cs.start_time', 'ASC')
                ->get()->getResultArray();
        } elseif ($isCoachView) {
            // Coach/staff siempre, y admin/superadmin cuando piden "Mis clases":
            // solo las sesiones donde están asignados como responsable.
            $sessions = $this->db->table('class_sessions cs')
                ->select($select)
                ->join('class_session_coaches csc', 'csc.session_id = cs.id')
                ->where('csc.user_id', $userId)
                ->where('cs.session_date >=', $start)
                ->where('cs.session_date <=', $end)
                ->orderBy('cs.session_date', 'ASC')
                ->orderBy('cs.start_time', 'ASC')
                ->get()->getResultArray();
        } else {
            $sessions = $this->sessionModel->getForMonth($year, $month);
        }

        return $this->attachResponsable($sessions, !$isPlayer);
    }

    /**
     * Añade el responsable (id + nombre) de cada sesión con una única
     * consulta extra (máx. 1 responsable por sesión — ver syncCoaches()) y
     * da forma final al evento para el calendario.
     */
    private function attachResponsable(array $sessions, bool $withAlerts = false): array
    {
        $ids = array_map(fn($s) => (int) $s['id'], $sessions);

        $coachMap = [];
        if (!empty($ids)) {
            $rows = $this->db->table('class_session_coaches csc')
                ->select('csc.session_id, csc.user_id, u.name')
                ->join('users u', 'u.id = csc.user_id')
                ->whereIn('csc.session_id', $ids)
                ->get()->getResultArray();
            foreach ($rows as $r) {
                $coachMap[(int) $r['session_id']] = ['id' => (int) $r['user_id'], 'name' => $r['name']];
            }
        }

        // Alumno(s) de la sesión: en el calendario interesa más "quién viene"
        // que el título de la clase (varias clases recurrentes comparten
        // nombre genérico, p. ej. "Tecnificación Grupo I"). 1 alumno → su
        // nombre; 2 (pareja) → los dos; más → el primero + "+N".
        $playerNamesMap = [];
        if (!empty($ids)) {
            $rows = $this->db->table('class_session_players csp')
                ->select('csp.session_id, u.name')
                ->join('users u', 'u.id = csp.user_id')
                ->whereIn('csp.session_id', $ids)
                ->orderBy('u.name', 'ASC')
                ->get()->getResultArray();
            foreach ($rows as $r) {
                $playerNamesMap[(int) $r['session_id']][] = $r['name'];
            }
        }

        // Personas EXTERNAS (clase de prueba / suelta): clases especiales. Solo en la vista de gestión
        // (withAlerts): un alumno nunca ve a otras personas en su calendario.
        $guestMap = [];
        if ($withAlerts && !empty($ids) && $this->db->tableExists('class_session_guests')) {
            $rows = $this->db->table('class_session_guests csg')
                ->select('csg.session_id, g.first_name, g.last_name')
                ->join('class_guests g', 'g.id = csg.guest_id')
                ->whereIn('csg.session_id', $ids)
                ->orderBy('g.first_name', 'ASC')
                ->get()->getResultArray();
            foreach ($rows as $r) {
                $guestMap[(int) $r['session_id']][] = trim($r['first_name'] . ' ' . ($r['last_name'] ?? ''));
            }
        }

        $alertData = $withAlerts ? $this->loadAlertData($ids) : [];

        // Días/horas cerrados (festivos): la clase que caiga ahí se avisa en naranja. Solo gestión.
        $closedByDate = [];
        if ($withAlerts && !empty($sessions)) {
            $dates        = array_column($sessions, 'session_date');
            $closedByDate = (new ClosureService($this->db))->byDate(min($dates), max($dates));
        }

        return array_map(function ($s) use ($coachMap, $playerNamesMap, $guestMap, $withAlerts, $alertData, $closedByDate) {
            $sid   = (int) $s['id'];
            $c     = $coachMap[$sid] ?? null;
            // Los externos se marcan «(ext.)» en la etiqueta: así se distinguen en TODOS los calendarios
            // (semana, día, mes, móvil y lista «+N») sin tocar cada pintado.
            $labelNames = array_merge(
                $playerNamesMap[$sid] ?? [],
                array_map(static fn($n) => $n . ' (ext.)', $guestMap[$sid] ?? [])
            );
            $playerLabel = self::playerLabel($labelNames);

            // Alumno: color clásico por estado. Resto de roles: nivel de alerta.
            $alert = $withAlerts ? self::alertLevel([
                'status'      => $s['status'],
                'date'        => $s['session_date'],
                'end_time'    => $s['end_time'],
                'has_coach'   => $c !== null,
                'list_taken'  => !empty($s['lista_pasada_at']),
                'attendances' => $alertData[$sid]['attendances'] ?? [],
                'absence_notice' => !empty($alertData[$sid]['absence_notice']),
                'closed'      => ClosureService::warnReason(ClosureService::conflictsFor(
                    $closedByDate, $s['session_date'], $s['start_time'], $s['end_time']
                )),
            ]) : null;

            return [
                'id'               => $sid,
                'title'            => $s['title'],
                'date'             => $s['session_date'],
                'start'            => substr($s['start_time'], 0, 5),
                'end'              => substr($s['end_time'], 0, 5),
                'status'           => $s['status'],
                'color'            => $alert ? self::ALERT_COLORS[$alert['level']] : $this->statusColor($s['status']),
                'alert_level'      => $alert['level'] ?? null,
                'alert_reason'     => $alert['reason'] ?? null,
                'session_type'     => $s['session_type'] ?? 'coach',
                'responsable_id'   => $c['id'] ?? null,
                'responsable_name' => $c['name'] ?? null,
                'player_label'     => $playerLabel,
                // Clase especial: con persona externa (sin cuenta de alumno). null si no.
                'special'          => !empty($guestMap[$sid]) ? 'externo' : null,
                'has_guest'        => !empty($guestMap[$sid]),
            ];
        }, $sessions);
    }

    /**
     * Opciones para el selector "Ver calendario de…" (admin/superadmin):
     * solo entrenadores/staff/admin que tienen (o han tenido) alguna sesión
     * asignada, para no llenar el desplegable de gente que nunca ha dado
     * una clase. Un admin/superadmin también puede ser responsable de una
     * sesión (RESPONSABLE_TECNICO_ROLES / RESPONSABLE_STAFF_ROLES), así que
     * debe poder aparecer aquí igual que un coach o un staff.
     *
     * @return array{coaches: array<int,array{id:int,name:string}>, staff: array<int,array{id:int,name:string}>, admins: array<int,array{id:int,name:string}>}
     */
    public function getResponsableFilterOptions(): array
    {
        $rows = $this->db->table('users u')
            ->select('u.id, u.name, u.role')
            ->distinct()
            ->join('class_session_coaches csc', 'csc.user_id = u.id')
            ->whereIn('u.role', ['coach', 'staff', 'admin', 'superadmin'])
            ->where('u.status', 'active')
            ->orderBy('u.name', 'ASC')
            ->get()->getResultArray();

        $result = ['coaches' => [], 'staff' => [], 'admins' => []];
        foreach ($rows as $r) {
            $bucket = match ($r['role']) {
                'staff'                  => 'staff',
                'admin', 'superadmin'    => 'admins',
                default                  => 'coaches',
            };
            $result[$bucket][] = ['id' => (int) $r['id'], 'name' => $r['name']];
        }
        return $result;
    }

    /**
     * Buscador de sesiones por nombre de clase, entrenador o jugador.
     * Respeta el rol: coach/staff solo ven las suyas, el alumno solo las
     * suyas, admin/superadmin ven todas.
     *
     * @return array<int, array{id:int,title:string,date:string,start:string,
     *                           status:string,coaches:string,players:int}>
     */
    public function search(string $q, int $userId, string $role): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }

        $isPlayer     = in_array($role, ['alumno', 'player'], true);
        $isCoachStaff = in_array($role, ['coach', 'staff'], true);

        $b = $this->db->table('class_sessions cs')
            ->select('cs.id, cs.title, cs.session_date, cs.start_time, cs.status')
            ->distinct()
            ->join('class_session_coaches csc', 'csc.session_id = cs.id', 'left')
            ->join('users uc', 'uc.id = csc.user_id', 'left')
            ->join('class_session_players csp', 'csp.session_id = cs.id', 'left')
            ->join('users up', 'up.id = csp.user_id', 'left')
            ->groupStart()
                ->like('cs.title', $q)
                ->orLike('uc.name', $q)
                ->orLike('up.name', $q)
            ->groupEnd()
            ->orderBy('cs.session_date', 'DESC')
            ->orderBy('cs.start_time', 'ASC')
            ->limit(20);

        if ($isPlayer) {
            $b->where('cs.id IN (SELECT session_id FROM class_session_players WHERE user_id = ' . (int) $userId . ')', null, false);
        } elseif ($isCoachStaff) {
            $b->where('cs.id IN (SELECT session_id FROM class_session_coaches WHERE user_id = ' . (int) $userId . ')', null, false);
        }

        $rows = $b->get()->getResultArray();
        $ids  = array_map('intval', array_column($rows, 'id'));
        if (!$ids) {
            return [];
        }

        // Entrenadores y nº de jugadores por sesión (una consulta cada uno).
        $coachMap = [];
        foreach ($this->db->table('class_session_coaches csc')
            ->select('csc.session_id, GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ", ") AS names')
            ->join('users u', 'u.id = csc.user_id')
            ->whereIn('csc.session_id', $ids)
            ->groupBy('csc.session_id')
            ->get()->getResultArray() as $r) {
            $coachMap[(int) $r['session_id']] = $r['names'];
        }

        $playerMap = [];
        foreach ($this->db->table('class_session_players')
            ->select('session_id, COUNT(*) AS n')
            ->whereIn('session_id', $ids)
            ->groupBy('session_id')
            ->get()->getResultArray() as $r) {
            $playerMap[(int) $r['session_id']] = (int) $r['n'];
        }

        return array_map(fn ($s) => [
            'id'      => (int) $s['id'],
            'title'   => $s['title'],
            'date'    => $s['session_date'],
            'start'   => substr((string) $s['start_time'], 0, 5),
            'status'  => $s['status'],
            'coaches' => $coachMap[(int) $s['id']] ?? '',
            'players' => $playerMap[(int) $s['id']] ?? 0,
        ], $rows);
    }

    public function getSession(int $id): ?array
    {
        $session = $this->sessionModel->find($id);
        if (!$session) return null;

        $session['coaches'] = $this->getCoachesForSession($id);
        $session['players'] = $this->getPlayersForSession($id);

        // Adjuntos: generales de la sesión + agrupados por jugador (player_id).
        $session['attachments'] = $this->attachmentModel->getForSession($id);
        $attachmentsByPlayer = [];
        foreach ($this->attachmentModel->where('session_id', $id)->where('player_id IS NOT NULL')->findAll() as $att) {
            $attachmentsByPlayer[(int) $att['player_id']][] = $att;
        }
        // La cobertura de bono se calcula con el saldo de hoy, no se lee la marca guardada
        // (podía quedar vieja si el bono se emitió después de apuntar al alumno).
        $live = ($session['status'] ?? '') === 'scheduled' && $session['players']
            ? (new BonoCoverageService($this->db))->liveMarks(array_map('intval', array_column($session['players'], 'user_id')))
            : [];
        foreach ($session['players'] as &$p) {
            $p['attachments'] = $attachmentsByPlayer[(int) $p['id']] ?? [];
            if (isset($live[(int) $p['user_id']][$id])) {
                $p['bono_coverage'] = $live[(int) $p['user_id']][$id];
            }
        }
        unset($p);

        // Nombre de instalación si hay location_id
        if (!empty($session['location_id'])) {
            $loc = $this->db->table('locations')->where('id', $session['location_id'])->get()->getRowArray();
            $session['location_name'] = $loc['name'] ?? null;
        } else {
            $session['location_name'] = null;
        }

        // Info de la plantilla si es recurrente
        $session['class_info'] = !empty($session['class_id'])
            ? $this->classModel->find($session['class_id'])
            : null;

        return $session;
    }

    public function getUpcomingSessions(int $limit = 5): array
    {
        return $this->sessionModel->getUpcoming($limit);
    }

    /**
     * ¿Se puede escribir el feedback ("Después") de una sesión?
     *
     * El feedback está disponible cuando la clase ya se ha impartido:
     *   - la sesión está completada, o
     *   - ya se ha pasado lista (lista_pasada_at), o
     *   - al menos un alumno está marcado como presente.
     *
     * @param array $session Sesión tal cual la devuelve getSession()
     *                       (debe incluir 'status', 'lista_pasada_at' y 'players').
     */
    public static function isFeedbackUnlocked(array $session): bool
    {
        if (($session['status'] ?? '') === 'completed') {
            return true;
        }
        if (!empty($session['lista_pasada_at'])) {
            return true;
        }
        foreach ($session['players'] ?? [] as $p) {
            if (($p['attendance'] ?? '') === 'present') {
                return true;
            }
        }
        return false;
    }

    // ────────────────────────────────────────────────────────────────
    //  Actualizar
    // ────────────────────────────────────────────────────────────────

    public function updateSession(int $id, array $data): bool
    {
        // Campos que, si vienen, no pueden quedar vacíos ni ponerse a NULL
        // (son NOT NULL en BD y su vacío rompería la sesión).
        $requiredIfPresent = ['title', 'session_date'];
        foreach ($requiredIfPresent as $key) {
            if (array_key_exists($key, $data) && trim((string) $data[$key]) === '') {
                return false;
            }
        }

        // Horas: validar y normalizar antes de tocar la BD. start_time es NOT NULL.
        if (array_key_exists('start_time', $data) || array_key_exists('end_time', $data)) {
            $current = $this->sessionModel->find($id);
            if (!$current) {
                return false;
            }
            $times = $this->resolveTimes([
                'start_time' => $data['start_time'] ?? $current['start_time'],
                'end_time'   => array_key_exists('end_time', $data) ? $data['end_time'] : $current['end_time'],
            ]);
            if ($times['error'] !== null) {
                return false;
            }
            $data['start_time'] = $times['start'];
            $data['end_time']   = $times['end'];
        }

        $allowed = ['title', 'session_date', 'start_time', 'end_time',
                    'location_id', 'location_custom', 'focus',
                    'pre_notes', 'post_notes', 'status', 'session_type'];

        // Campos opcionales: '' se guarda como NULL.
        $nullable = ['location_id', 'location_custom', 'focus', 'pre_notes', 'post_notes'];
        // Campos NOT NULL: si vienen vacíos se ignoran (no se tocan en BD).
        $notNull  = ['title', 'session_date', 'start_time', 'end_time', 'status'];

        $update = [];
        foreach ($allowed as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }
            if ($key === 'session_type') {
                $update[$key] = in_array($data[$key], ['coach', 'staff']) ? $data[$key] : 'coach';
            } elseif (in_array($key, $nullable, true)) {
                $update[$key] = $data[$key] !== '' ? $data[$key] : null;
            } elseif (in_array($key, $notNull, true)) {
                $val = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
                if ($val !== '' && $val !== null) {
                    $update[$key] = $val;
                }
            } else {
                $update[$key] = $data[$key];
            }
        }

        // Una clase no puede quedar sin responsable ni sin alumnos.
        if (isset($data['coach_ids']) && self::participantsError($data['coach_ids'], [1]) !== null) {
            return false;
        }
        if (isset($data['player_ids']) && self::participantsError([1], $data['player_ids']) !== null) {
            return false;
        }

        // Foto previa para avisar de cambios de fecha/hora/sede y de alumnos añadidos.
        $before = $this->sessionModel->find($id);
        $playersBefore = isset($data['player_ids'])
            ? array_map('intval', array_column($this->db->table('class_session_players')->select('user_id')->where('session_id', $id)->get()->getResultArray(), 'user_id'))
            : [];

        if (!empty($update)) {
            $this->sessionModel->update($id, $update);
        }

        if (isset($data['coach_ids'])) {
            $this->syncCoaches($id, $data['coach_ids']);
        }
        if (isset($data['player_ids'])) {
            $this->syncPlayers($id, $data['player_ids'], $data['player_coach_map'] ?? []);
        }

        if ($before && ($actor = $this->actorId()) > 0) {
            $this->notices()->changed($before, $actor);
            if (isset($data['player_ids'])) {
                $playersAfter = array_map('intval', array_column($this->db->table('class_session_players')->select('user_id')->where('session_id', $id)->get()->getResultArray(), 'user_id'));
                $added = array_values(array_diff($playersAfter, $playersBefore));
                if ($added !== []) {
                    // `before` lleva el estado anterior; para el texto del aviso hace falta el actual.
                    $this->notices()->playersChanged($this->sessionModel->find($id) ?? $before, $added, [], $actor);
                }
            }
        }

        return true;
    }

    /**
     * Guarda asistencia y marca la sesión como "lista pasada".
     * Única entrada para el marcado de asistencia por admin/coach.
     */
    public function guardarLista(int $sessionId, int $adminId, array $attendanceMap, array $absenceReasons = [], array $absenceNotes = []): array
    {
        $refunded = 0;
        if (!empty($attendanceMap)) {
            $refunded = $this->updateAttendance($sessionId, $attendanceMap, $absenceReasons, $absenceNotes);
        }

        $this->sessionModel->update($sessionId, [
            'lista_pasada_at' => date('Y-m-d H:i:s'),
            'lista_pasada_by' => $adminId,
        ]);

        return ['success' => true, 'bonos_devueltos' => $refunded, 'bonos_auto' => $this->lastAutoDeducted];
    }

    /**
     * Cierra la sesión: status='completed' + lista_pasada_at si aún no estaba marcada.
     * Única acción que finaliza una sesión.
     *
     * Si la sesión era la última 'scheduled' de una clase recurrente (y esa
     * serie aún no se ha continuado), devuelve `offer_renewal`+`class_id`
     * para que el controller ofrezca generar el mes siguiente.
     */
    public function cerrarSesion(int $sessionId, int $adminId): array
    {
        $session = $this->sessionModel->find($sessionId);
        if (!$session) {
            return ['success' => false, 'error' => 'Sesión no encontrada.'];
        }

        // Comprobar ANTES de actualizar: la propia sesión aún cuenta como
        // 'scheduled' en este punto, así que si el recuento da 1 es que es
        // la última que quedaba.
        $seriesStatus = !empty($session['class_id'])
            ? $this->getRecurringSeriesStatus((int) $session['class_id'])
            : null;
        $offerRenewal = $seriesStatus !== null && $seriesStatus['is_last'] && !$seriesStatus['already_renewed'];

        $update = ['status' => 'completed'];
        if (empty($session['lista_pasada_at'])) {
            $update['lista_pasada_at'] = date('Y-m-d H:i:s');
            $update['lista_pasada_by'] = $adminId;
        }

        $this->sessionModel->update($sessionId, $update);

        return [
            'success'       => true,
            'offer_renewal' => $offerRenewal,
            'class_id'      => $offerRenewal ? (int) $session['class_id'] : null,
        ];
    }

    /**
     * Reabre una sesión cerrada o cancelada: la devuelve a 'scheduled'.
     * Conserva lista_pasada_at y toda la asistencia ya registrada, de modo
     * que cerrar o cancelar deja de ser una acción irreversible.
     *
     * Reactivar una CANCELADA exige un motivo: se anota en la auditoría, se retiran los avisos de
     * ausencia que hubiera (la clase vuelve a estar en pie) y se avisa a alumnos y responsables.
     * Reabrir una CERRADA no pide motivo (corregir la asistencia) y no toca los avisos.
     *
     * @return array{success:bool,from?:string,cleared?:int,error?:string}
     */
    public function reabrirSesion(int $sessionId, ?string $reason = null, ?int $actorId = null): array
    {
        $session = $this->sessionModel->find($sessionId);
        if (!$session) {
            return ['success' => false, 'error' => 'Sesión no encontrada.'];
        }

        $from = $session['status'] ?? '';
        if ($from === 'scheduled') {
            return ['success' => false, 'error' => 'La sesión ya está abierta.'];
        }
        if (!in_array($from, ['completed', 'cancelled'], true)) {
            return ['success' => false, 'error' => 'Esta sesión no se puede reabrir.'];
        }

        $reason = mb_substr(trim((string) $reason), 0, 300);
        if ($from === 'cancelled' && $reason === '') {
            return ['success' => false, 'error' => 'Indica el motivo para reactivar la clase.'];
        }
        $actorId = $actorId ?? $this->actorId();

        $cleared = 0;
        $this->db->transBegin();
        try {
            $this->sessionModel->update($sessionId, ['status' => 'scheduled']);
            if ($from === 'cancelled') {
                foreach ($this->playerModel->where('session_id', $sessionId)->findAll() as $row) {
                    if ($this->clearAbsenceNotice($row, 'Clase reactivada: ' . $reason, $actorId)) {
                        $cleared++;
                    }
                }
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        if ($from === 'cancelled') {
            AuditService::record('class_session', $sessionId, AuditService::RESTORE,
                ['status' => 'cancelled'], ['status' => 'scheduled'], $reason, $actorId ?: null);
            if ($actorId > 0) {
                $this->notices()->reactivated(array_merge($session, ['status' => 'scheduled']), $reason, $actorId);
            }
        }
        return ['success' => true, 'from' => $from, 'cleared' => $cleared];
    }

    // ────────────────────────────────────────────────────────────────
    //  Retirar el aviso de ausencia de un alumno (lo hace SIEMPRE el equipo)
    // ────────────────────────────────────────────────────────────────

    /** Cabecera de la petición «quiero recuperar mi clase» que guarda el alumno en student_message. */
    public const RECOVER_PREFIX = 'Quiere recuperar esta clase';

    /** ¿Este mensaje del alumno es una petición de recuperar la clase? Pura. */
    public static function isRecoverMessage(?string $message): bool
    {
        return $message !== null && str_starts_with($message, self::RECOVER_PREFIX);
    }

    /**
     * Quita el aviso de ausencia (y la petición de recuperar) de una fila de alumno. NADA SE PIERDE:
     * lo que había queda en auditoría (entidad «student_notice») con el motivo, y desde ahí sale en el
     * historial del alumno. Si el aviso había provocado «Avisó ausencia» (con o sin bono descontado por
     * ello), la asistencia vuelve a «pendiente» y se devuelve la sesión. No abre transacción propia.
     *
     * @return bool true si había algo que quitar
     */
    private function clearAbsenceNotice(array $row, string $reason, ?int $actorId): bool
    {
        $hasNotice  = !empty($row['student_noted_at']) || !empty($row['student_note']);
        $hasRecover = self::isRecoverMessage($row['student_message'] ?? null);
        if (!$hasNotice && !$hasRecover) {
            return false;
        }

        $before = [
            'student_note'     => $row['student_note'] ?? null,
            'student_noted_at' => $row['student_noted_at'] ?? null,
            'attendance'       => $row['attendance'] ?? null,
        ];
        $update = [];
        if ($hasNotice) {
            $update['student_note']     = null;
            $update['student_noted_at'] = null;
            if (($row['attendance'] ?? 'pending') === 'declined') {
                // El descuento (si lo hubo) vino de ese aviso tardío: se devuelve con él.
                if (!empty($row['bono_deducted_at'])) {
                    $this->doRefund($row);
                    $before['bono_deducted_at'] = $row['bono_deducted_at'];
                }
                $update['attendance'] = 'pending';
            }
        }
        if ($hasRecover) {
            $before['student_message']    = $row['student_message'];
            $before['student_message_at'] = $row['student_message_at'] ?? null;
            $update['student_message']    = null;
            $update['student_message_at'] = null;
        }

        $this->playerModel->update($row['id'], $update);
        AuditService::record('student_notice', (int) $row['id'], AuditService::UPDATE, $before, [
            'student_note'     => $hasNotice ? null : ($row['student_note'] ?? null),
            'student_noted_at' => $hasNotice ? null : ($row['student_noted_at'] ?? null),
            'attendance'       => $update['attendance'] ?? ($row['attendance'] ?? null),
        ], $reason, $actorId ?: null);
        return true;
    }

    /**
     * El equipo retira el aviso de ausencia de UN alumno de una clase programada («al final sí viene»).
     * Motivo obligatorio. Avisa al alumno y a los responsables. La clase NO cambia de estado.
     *
     * @return array{success:bool,error?:string}
     */
    public function withdrawAbsenceNotice(int $sessionId, int $userId, string $reason, ?int $actorId = null): array
    {
        $reason = mb_substr(trim($reason), 0, 300);
        if ($reason === '') {
            return ['success' => false, 'error' => 'Indica el motivo para retirar el aviso.'];
        }
        $session = $this->sessionModel->find($sessionId);
        if (!$session) {
            return ['success' => false, 'error' => 'Sesión no encontrada.'];
        }
        if (($session['status'] ?? '') !== 'scheduled') {
            return ['success' => false, 'error' => $session['status'] === 'cancelled'
                ? 'La clase está cancelada: reactívala y se retirarán los avisos.'
                : 'La sesión está cerrada: reábrela para corregir.'];
        }
        $row = $this->playerModel->where('session_id', $sessionId)->where('user_id', $userId)->first();
        if (!$row) {
            return ['success' => false, 'error' => 'Ese alumno no está en la sesión.'];
        }
        if (empty($row['student_noted_at']) && empty($row['student_note'])) {
            return ['success' => false, 'error' => 'Este alumno no tiene ningún aviso de ausencia.'];
        }
        $actorId = $actorId ?? $this->actorId();

        $this->db->transBegin();
        try {
            $this->clearAbsenceNotice($row, $reason, $actorId);
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        if ($actorId > 0) {
            $name  = (string) ((new UserModel())->select('name')->find($userId)['name'] ?? 'El alumno');
            $staff = array_map(fn($c) => (int) $c['user_id'], $this->getCoachesForSession($sessionId));
            if (!empty($row['coach_id'])) {
                $staff[] = (int) $row['coach_id'];
            }
            foreach ((new UserModel())->select('id')->whereIn('role', ['admin', 'superadmin'])->where('status', 'active')->findAll() as $a) {
                $staff[] = (int) $a['id'];
            }
            $this->notices()->absenceWithdrawn($session, $userId, $name, $reason, $actorId, array_values(array_unique($staff)));
        }
        return ['success' => true];
    }

    // ────────────────────────────────────────────────────────────────
    //  Petición de la familia: «quiero recuperar esta clase» (NO cambia nada por sí sola)
    // ────────────────────────────────────────────────────────────────

    /**
     * ¿Puede el alumno pedir recuperar esta clase? Sí si es futura (o de hoy) y está cancelada, o está
     * programada con un aviso de ausencia suyo. Pura: no toca la BD.
     */
    public static function canRequestRecover(array $session, ?array $playerRow, ?string $today = null): bool
    {
        if ($playerRow === null) {
            return false;
        }
        if (($session['session_date'] ?? '') < ($today ?? date('Y-m-d'))) {
            return false;
        }
        $status = $session['status'] ?? '';
        if ($status === 'cancelled') {
            return true;
        }
        return $status === 'scheduled' && (!empty($playerRow['student_noted_at']) || !empty($playerRow['student_note']));
    }

    /**
     * El alumno (o su familia) pide al equipo que le devuelva la clase. NO cambia el estado de la clase,
     * ni la asistencia, ni el bono: guarda la petición (visible en la ficha) y avisa a responsables y admin.
     * Reactivarla o retirar el aviso lo decide siempre el equipo.
     *
     * @return array{success:bool,error?:string,duplicate?:bool}
     */
    public function requestRecover(int $userId, int $sessionId, string $note = ''): array
    {
        $session = $this->sessionModel->find($sessionId);
        $player  = $this->playerModel->where('session_id', $sessionId)->where('user_id', $userId)->first();
        if (!$session || !$player) {
            return ['success' => false, 'error' => 'No estás asignado a esta sesión.'];
        }
        if (!self::canRequestRecover($session, $player)) {
            return ['success' => false, 'error' => 'Ahora mismo no se puede pedir recuperar esta clase.'];
        }

        $note    = trim(preg_replace('/\s+/u', ' ', $note) ?? '');
        $note    = mb_substr($note, 0, 300);
        $message = self::RECOVER_PREFIX . '.' . ($note !== '' ? ' «' . $note . '»' : '');

        if (($player['student_message'] ?? null) === $message) {
            return ['success' => true, 'duplicate' => true];   // doble envío
        }

        $this->playerModel->update($player['id'], [
            'student_message'    => $message,
            'student_message_at' => date('Y-m-d H:i:s'),
        ]);

        try {
            $student = (new UserModel())->select('name')->find($userId);
            $name    = $student['name'] ?? 'Un alumno';
            $date    = date('d/m/Y', strtotime($session['session_date']));
            $cancelled = ($session['status'] ?? '') === 'cancelled';
            $this->notifyClassStaff($session, $player, $userId, [
                'title' => '🔄 ' . $name . ' quiere recuperar su clase',
                'body'  => sprintf('%s pide recuperar la clase "%s" del %s%s. %s',
                    $name, $session['title'], $date,
                    $note !== '' ? ' («' . $note . '»)' : '',
                    $cancelled ? 'Si procede, reactívala desde la ficha de la clase.' : 'Si procede, retira su aviso de ausencia desde la ficha de la clase.'),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'requestRecover: notificación falló: ' . $e->getMessage());
        }
        return ['success' => true];
    }

    /**
     * Notifica al alumno y a los admins cuando un bono cae a 1 o 0 sesiones.
     * Usa el sistema de notificaciones internas (sin email).
     */
    private function emitBonoLowSessionsNotification(int $playerId, array $bono): void
    {
        $remaining = (int)$bono['sessions_remaining'];

        // Datos del bono (nombre del tipo) — un join puntual
        $bonoTypeRow = $this->db->table('player_bonos pb')
            ->select('bt.name AS bono_name')
            ->join('bono_types bt', 'bt.id = pb.bono_type_id')
            ->where('pb.id', (int)$bono['id'])
            ->get()->getRow();
        $bonoName = $bonoTypeRow->bono_name ?? 'Bono';

        // Nombre del alumno
        $userModel = new UserModel();
        $player    = $userModel->find($playerId);
        $playerName = $player['name'] ?? 'Alumno';

        if ($remaining === 0) {
            $title = "🎟️ Bono agotado: {$playerName}";
            $body  = "El bono \"{$bonoName}\" de {$playerName} se ha agotado (0 sesiones restantes). "
                   . "Si va a continuar entrenando, asígnale un nuevo bono.";
        } else {
            $title = "⚠️ Última sesión del bono: {$playerName}";
            $body  = "Al alumno {$playerName} le queda 1 sesión en su bono \"{$bonoName}\". "
                   . "Considera renovar o asignar un nuevo bono.";
        }

        // Destinatarios: el propio alumno + todos los admins/superadmins (el creador del
        // bono es casi siempre uno de ellos: no se añade aparte).
        $recipients = [$playerId];

        $admins = $userModel
            ->select('id')
            ->whereIn('role', ['admin', 'superadmin'])
            ->where('status', 'active')
            ->findAll();
        foreach ($admins as $a) {
            $recipients[] = (int)$a['id'];
        }

        $recipients = array_values(array_unique(array_filter($recipients, fn($r) => $r > 0)));
        if (empty($recipients)) {
            return;
        }

        // Sender: el creador del bono si existe; si no, el primer superadmin disponible
        $senderId = (int)($bono['created_by'] ?? 0);
        if ($senderId <= 0) {
            $sa = $userModel->select('id')->where('role', 'superadmin')->where('status', 'active')->first();
            $senderId = (int)($sa['id'] ?? 0);
        }
        if ($senderId <= 0) {
            return; // No hay sender válido, abortar
        }

        (new NotificationModel())->createWithRecipients([
            'sender_id' => $senderId,
            'type'      => 'group',
            'title'     => $title,
            'body'      => $body,
            'category'  => \App\Models\NotificationPreferenceModel::CAT_BONOS,
            'notify_sender' => true,
        ], $recipients);
    }

    /**
     * Aviso por alumno cuando el saldo TOTAL de todos sus bonos vigentes llega a
     * 1 o 0. Solo tiene sentido con varios bonos vigentes: con uno solo, el aviso
     * del propio bono (1 o 0 sesiones) ya dice lo mismo.
     */
    private function emitPlayerLowTotalNotification(int $playerId): bool
    {
        $bonos = $this->db->table('player_bonos pb')
            ->select('pb.sessions_remaining, bt.name AS bono_name')
            ->join('bono_types bt', 'bt.id = pb.bono_type_id', 'left')
            ->where('pb.player_id', $playerId)
            ->groupStart()->where('pb.expires_at IS NULL')->orWhere('pb.expires_at >=', date('Y-m-d'))->groupEnd()
            ->orderBy('pb.created_at', 'ASC')->orderBy('pb.id', 'ASC')
            ->get()->getResultArray();

        if (count($bonos) < 2) {
            return false;
        }
        $total = 0;
        $parts = [];
        foreach ($bonos as $b) {
            $total  += (int) $b['sessions_remaining'];
            $parts[] = ($b['bono_name'] ?? 'Bono') . ': ' . (int) $b['sessions_remaining'];
        }
        if ($total > 1) {
            return false;
        }

        $userModel  = new UserModel();
        $player     = $userModel->find($playerId);
        $playerName = $player['name'] ?? 'Alumno';

        if ($total === 0) {
            $title = "🎟️ Sin saldo en ningún bono: {$playerName}";
            $body  = "{$playerName} se ha quedado sin sesiones en todos sus bonos (" . implode(' · ', $parts) . "). "
                   . "Si va a continuar entrenando, asígnale un nuevo bono.";
        } else {
            $title = "⚠️ Última sesión entre todos sus bonos: {$playerName}";
            $body  = "A {$playerName} le queda 1 sesión en total entre todos sus bonos (" . implode(' · ', $parts) . "). "
                   . "Considera renovar o asignar un nuevo bono.";
        }

        $admins     = $userModel->select('id, role')->whereIn('role', ['admin', 'superadmin'])->where('status', 'active')->findAll();
        $recipients = array_values(array_unique(array_merge([$playerId], array_map(fn($a) => (int) $a['id'], $admins))));
        $sender     = 0;
        foreach ($admins as $a) {
            if ($a['role'] === 'superadmin') {
                $sender = (int) $a['id'];
                break;
            }
        }
        $sender = $sender ?: (int) ($admins[0]['id'] ?? 0);
        if ($sender <= 0) {
            return false;
        }

        (new NotificationModel())->createWithRecipients([
            'sender_id'     => $sender,
            'type'          => 'group',
            'title'         => $title,
            'body'          => $body,
            'category'      => \App\Models\NotificationPreferenceModel::CAT_BONOS,
            'notify_sender' => true,
        ], $recipients);
        return true;
    }

    /**
     * Un solo aviso de saldo bajo por alumno tras descontar: si el saldo TOTAL de sus
     * bonos llega a 1 o 0 (con 2+ bonos) se envía ese; si no, el del propio bono cuando
     * le queda 1 o 0. Antes salían los dos casi a la vez.
     */
    private function emitLowBalanceNotice(int $playerId, array $bono): void
    {
        if ($this->emitPlayerLowTotalNotification($playerId)) {
            return;
        }
        $remaining = (int) ($bono['sessions_remaining'] ?? -1);
        if ($remaining === 1 || $remaining === 0) {
            $this->emitBonoLowSessionsNotification($playerId, $bono);
        }
    }

    /**
     * Estados de asistencia que "consumen" una sesión del bono. Un jugador en
     * cualquier otro estado (absent, declined, pending) NO debe tener bono
     * descontado: si lo tenía y pasa a uno de estos, se le devuelve.
     */
    public const BONO_CONSUMING_ATTENDANCE = ['present', 'confirmed', 'unjustified'];

    /**
     * Estados de asistencia que representan una falta (el alumno no vino) y en
     * los que tiene sentido registrar razón / nota de ausencia.
     */
    public const ABSENCE_ATTENDANCE = ['absent', 'unjustified'];

    /** ¿Un alumno en este estado de asistencia consume una sesión de bono? */
    public static function attendanceConsumesBono(?string $status): bool
    {
        return in_array($status, self::BONO_CONSUMING_ATTENDANCE, true);
    }

    /** ¿Este estado admite razón / nota de ausencia? */
    public static function attendanceIsAbsence(?string $status): bool
    {
        return in_array($status, self::ABSENCE_ATTENDANCE, true);
    }

    /** Todos los valores válidos de `class_session_players.attendance`. */
    public const ATTENDANCE_VALUES = ['present', 'absent', 'pending', 'confirmed', 'declined', 'unjustified'];

    // ────────────────────────────────────────────────────────────────
    //  Finanzas 2.0 — descuento automático (falta sin justificar o aviso tardío)
    // ────────────────────────────────────────────────────────────────

    /**
     * ¿El aviso llegó con menos de $hours horas antes de empezar la clase?
     * Sin hora de aviso (lo marcó el equipo, sin aviso registrado) cuenta como
     * tardío: es reversible. Pura.
     */
    public static function isLateNotice(?string $notedAt, string $sessionDate, ?string $startTime, int $hours): bool
    {
        if ($notedAt === null || $notedAt === '') {
            return true;
        }
        $start = strtotime($sessionDate . ' ' . ($startTime ?: '00:00:00'));
        $noted = strtotime($notedAt);
        if ($start === false || $noted === false) {
            return true;
        }
        return ($start - $noted) < $hours * 3600;
    }

    /**
     * Motivo del descuento automático para una fila de asistencia, o null si
     * no toca. Regla de la academia: falta sin justificar, o «Avisó ausencia»
     * con menos de N horas (por defecto 24). Pura.
     */
    public static function autoDeductReason(array $row, array $session, int $hours): ?string
    {
        $status = $row['attendance'] ?? 'pending';
        if ($status === 'unjustified') {
            return 'Falta sin justificar';
        }
        if ($status === 'declined') {
            $noted = ($row['student_noted_at'] ?? null) ?: ($row['responded_at'] ?? null);
            if (self::isLateNotice($noted, (string) ($session['session_date'] ?? ''), $session['start_time'] ?? null, $hours)) {
                return 'Aviso con menos de ' . $hours . ' h';
            }
        }
        return null;
    }

    /**
     * ¿Esta fila consume sesión? Las de siempre (presente, confirmada, falta
     * sin justificar) y, con la regla nueva, el aviso tardío. Pura.
     */
    public static function rowConsumesBono(array $row, array $session, int $hours): bool
    {
        return self::attendanceConsumesBono($row['attendance'] ?? null)
            || (($row['attendance'] ?? null) === 'declined' && self::autoDeductReason($row, $session, $hours) !== null);
    }

    /** Ajustes de la regla automática: [activa, horas]. */
    private function autoDeductSettings(): array
    {
        $vals = [];
        try {
            foreach ($this->db->table('academy_settings')->whereIn('setting_key', ['fin_auto_deduct', 'fin_notice_hours'])->get()->getResultArray() as $s) {
                $vals[$s['setting_key']] = $s['setting_value'];
            }
        } catch (\Throwable $e) {
            // sin ajustes: regla apagada
        }
        return [($vals['fin_auto_deduct'] ?? '0') === '1', max(1, (int) ($vals['fin_notice_hours'] ?? 24))];
    }

    /**
     * Descuenta automáticamente una sesión del bono que caduca antes. Mismo
     * reclamo atómico que el descuento manual (no puede descontar dos veces).
     * Se deshace como cualquier descuento («Devolver») desde Pasar lista.
     */
    private function autoDeduct(int $sessionId, array $row, string $reason): bool
    {
        $playerId = (int) $row['user_id'];
        $bonoModel = new PlayerBonoModel();
        $usable = $bonoModel->getUsableBonos($playerId);
        if (!$usable) {
            return false;   // sin saldo: queda como clase sin descontar (Revisión)
        }
        usort($usable, fn($a, $b) => [$a['expires_at'] ?? '9999-12-31', (int) $a['id']] <=> [$b['expires_at'] ?? '9999-12-31', (int) $b['id']]);
        $bonoId = (int) $usable[0]['id'];

        $this->db->transBegin();
        try {
            $bono = $bonoModel->deductSessionDetailed($playerId, $bonoId);
            if ($bono === null) {
                $this->db->transRollback();
                return false;
            }
            $this->db->table('class_session_players')
                ->where('id', (int) $row['id'])
                ->where('bono_deducted_at', null)
                ->update(['bono_deducted_at' => date('Y-m-d H:i:s'), 'bono_deducted_from_id' => (int) $bono['id']]);
            if ($this->db->affectedRows() < 1) {
                $this->db->transRollback();
                return false;
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'autoDeduct falló: ' . $e->getMessage());
            return false;
        }

        BonoLedgerService::log($playerId, BonoLedgerService::DEDUCTED, -1, (int) $bono['id'], $sessionId, 'Automático: ' . $reason);
        AuditService::record('class_session_player', (int) $row['id'], AuditService::UPDATE,
            ['bono_deducted_at' => null], ['bono_deducted_from_id' => (int) $bono['id']], 'Descuento automático: ' . $reason);
        try {
            $this->emitLowBalanceNotice($playerId, $bono);
        } catch (\Throwable $e) {
            log_message('error', 'autoDeduct: aviso de saldo bajo falló: ' . $e->getMessage());
        }
        return true;
    }

    /**
     * Resuelve el estado de asistencia efectivo para un "Descontar bono":
     * se usa el estado enviado desde el selector ($want) si es un valor válido;
     * si no, el que ya estaba guardado. Devuelve además si ese estado consume
     * bono y si hay que persistir un cambio.
     *
     * @return array{state:string, consumes:bool, persist:bool}
     */
    public static function resolveDeductAttendance(?string $stored, ?string $want): array
    {
        $wanted = ($want !== null && in_array($want, self::ATTENDANCE_VALUES, true)) ? $want : null;
        $state  = $wanted ?? ($stored ?: 'pending');

        return [
            'state'    => $state,
            'consumes' => self::attendanceConsumesBono($state),
            'persist'  => $wanted !== null && $wanted !== $stored,
        ];
    }

    /**
     * Admin descuenta 1 sesión del bono activo de un jugador.
     *
     * Descontar un bono significa "el alumno ha usado una sesión de su bono",
     * así que la acción también REGISTRA la asistencia elegida ($wantAttendance,
     * el valor del selector de la fila) si aún no estaba guardada — de ese modo
     * no hace falta pulsar "Guardar" antes de descontar. La asistencia efectiva
     * debe ser un estado que consuma bono (presente / confirmado / no justif.).
     *
     * Guarda de qué bono se descontó (`bono_deducted_from_id`) para devolverlo
     * con exactitud.
     *
     * Si el alumno tiene MÁS DE UN bono usable, hay que indicar de cuál con
     * $bonoId: no se elige solo (respuesta `needs_choice`). Con uno solo, se
     * usa ese. Las llamadas internas (saldar deudas) pasan el bono explícito.
     */
    public function deductBonoForPlayer(int $sessionId, int $playerId, ?string $wantAttendance = null, ?int $bonoId = null): array
    {
        $player = $this->playerModel
            ->where('session_id', $sessionId)
            ->where('user_id', $playerId)
            ->first();

        if (!$player) {
            return ['success' => false, 'error' => 'Jugador no asignado a esta sesión.'];
        }

        $att = self::resolveDeductAttendance($player['attendance'] ?? null, $wantAttendance);

        if (!$att['consumes']) {
            return ['success' => false, 'error' => 'Solo se puede descontar bono si el alumno está marcado como Presente, Confirmado o No justificado.'];
        }

        if (!empty($player['bono_deducted_at'])) {
            return ['success' => false, 'error' => 'El bono de este jugador ya fue descontado para esta sesión.'];
        }

        $bonoModel = new PlayerBonoModel();

        $usable = $bonoModel->getUsableBonos($playerId);
        if ($bonoId === null) {
            if (count($usable) > 1) {
                return ['success' => false, 'needs_choice' => true,
                        'error' => 'El alumno tiene varios bonos activos: elige de cuál descontar la sesión.'];
            }
            $bonoId = $usable ? (int) $usable[0]['id'] : null;
        }

        $this->db->transBegin();
        try {
            $bono = $bonoId !== null ? $bonoModel->deductSessionDetailed($playerId, $bonoId) : null;

            if ($bono === null) {
                $this->db->transRollback();
                return ['success' => false, 'error' => $bonoId !== null && $usable
                    ? 'Ese bono no está disponible (sin saldo, caducado o de otro alumno).'
                    : 'El jugador no tiene bono activo.'];
            }

            $update = [
                'bono_deducted_at'      => date('Y-m-d H:i:s'),
                'bono_deducted_from_id' => (int)$bono['id'],
            ];
            // Descontar un bono = el alumno usó una sesión: registra la asistencia
            // elegida en el selector si aún no estaba guardada.
            if ($att['persist']) {
                $update['attendance'] = $att['state'];
                if (!self::attendanceIsAbsence($att['state'])) {
                    $update['absence_reason'] = null;
                    $update['absence_notes']  = null;
                }
            }

            // Reclamo atómico: solo lo consigue quien encuentra bono_deducted_at
            // NULL. Evita el doble descuento si dos peticiones concurren.
            $this->db->table('class_session_players')
                ->where('id', $player['id'])
                ->where('bono_deducted_at', null)
                ->update($update);

            if ($this->db->affectedRows() < 1) {
                $this->db->transRollback();
                return ['success' => false, 'error' => 'El bono de este jugador ya fue descontado para esta sesión.'];
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        $remaining = (int)$bono['sessions_remaining'];

        // El aviso de saldo bajo no debe tumbar el descuento si algo falla.
        try {
            $this->emitLowBalanceNotice($playerId, $bono);
        } catch (\Throwable $e) {
            log_message('error', 'emitLowBalanceNotice falló tras descontar bono: ' . $e->getMessage());
        }

        $typeRow   = $this->db->table('bono_types')->select('name')->where('id', $bono['bono_type_id'])->get()->getRowArray();
        $bonoName  = $typeRow['name'] ?? null;

        BonoLedgerService::log($playerId, BonoLedgerService::DEDUCTED, -1, (int) $bono['id'], $sessionId, null);

        return [
            'success'            => true,
            'sessions_remaining' => $remaining,
            'bono_id'            => (int) $bono['id'],
            'bono_name'          => $bonoName,
            'deducted'           => true,
        ];
    }

    /**
     * Corrige de qué bono se descontó una sesión: devuelve la sesión al bono de
     * origen y la descuenta del bono elegido, todo en una transacción. No cambia
     * la asistencia ni vuelve a avisar de bono bajo.
     *
     * @return array{success:bool,error?:string,from?:array,to?:array}
     */
    public function changeBonoForPlayer(int $sessionId, int $playerId, int $newBonoId): array
    {
        $player = $this->playerModel
            ->where('session_id', $sessionId)
            ->where('user_id', $playerId)
            ->first();

        if (!$player) {
            return ['success' => false, 'error' => 'Alumno no asignado a esta sesión.'];
        }
        if (empty($player['bono_deducted_at'])) {
            return ['success' => false, 'error' => 'Esta sesión no tiene bono descontado: usa "Descontar bono".'];
        }

        $fromId = (int) ($player['bono_deducted_from_id'] ?? 0);
        if ($fromId === $newBonoId) {
            return ['success' => false, 'error' => 'La sesión ya está descontada de ese bono.'];
        }

        $bonoModel = new PlayerBonoModel();
        $origin    = $fromId ? $bonoModel->find($fromId) : null;

        $this->db->transBegin();
        try {
            // Primero el nuevo (valida pertenencia, saldo y caducidad).
            $to = $bonoModel->deductSessionDetailed($playerId, $newBonoId);
            if ($to === null) {
                $this->db->transRollback();
                return ['success' => false, 'error' => 'Ese bono no está disponible (sin saldo, caducado o de otro alumno).'];
            }

            $from = null;
            if ($origin) {
                $cap = (int) ($origin['sessions_total'] ?? 0);
                $new = (int) $origin['sessions_remaining'] + 1;
                if ($cap > 0 && $new > $cap) {
                    $new = $cap;
                }
                $bonoModel->update($origin['id'], ['sessions_remaining' => $new]);
                $from = ['id' => (int) $origin['id'], 'sessions_remaining' => $new];
            }

            $this->db->table('class_session_players')
                ->where('id', $player['id'])
                ->update(['bono_deducted_from_id' => $newBonoId]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        if ($from) {
            BonoLedgerService::log($playerId, BonoLedgerService::REFUNDED, 1, $from['id'], $sessionId, 'Cambio de bono', null, $newBonoId);
        }
        BonoLedgerService::log($playerId, BonoLedgerService::DEDUCTED, -1, $newBonoId, $sessionId, 'Cambio de bono', null, $from['id'] ?? null);

        $typeRow = $this->db->table('bono_types')->select('name')->where('id', $to['bono_type_id'])->get()->getRowArray();

        return [
            'success' => true,
            'from'    => $from,
            'to'      => ['id' => $newBonoId, 'sessions_remaining' => (int) $to['sessions_remaining'], 'bono_name' => $typeRow['name'] ?? null],
        ];
    }

    /**
     * Devuelve al bono la sesión que esta fila había consumido.
     * Idempotente vía `bono_deducted_at`: si no hay descuento, no hace nada.
     *
     * Prefiere el bono de origen (`bono_deducted_from_id`); si ese ya no sirve
     * (caducado, borrado, o al máximo de sesiones) acredita el bono activo del
     * alumno para no dejarle sin la sesión.
     *
     * NO abre transacción propia: el llamador la envuelve cuando hace falta
     * atomicidad con otras escrituras.
     *
     * @param array $player  fila de class_session_players (tal cual la BD)
     * @return array{refunded:bool, bono_id:?int}  bono_id = bono realmente acreditado
     */
    private function doRefund(array $player): array
    {
        if (empty($player['bono_deducted_at'])) {
            return ['refunded' => false, 'bono_id' => null];
        }

        $bonoModel = new PlayerBonoModel();
        $today     = date('Y-m-d');

        $bonoId = (int)($player['bono_deducted_from_id'] ?? 0);
        $origin = $bonoId ? $bonoModel->find($bonoId) : null;

        // El bono de origen sirve si no ha caducado y aún admite otra sesión.
        $originUsable = $origin
            && (int)$origin['sessions_remaining'] < (int)($origin['sessions_total'] ?? 0)
            && (empty($origin['expires_at']) || $origin['expires_at'] >= $today);

        $target = $originUsable
            ? $origin
            : ($bonoModel->getActiveBono((int)$player['user_id']) ?: $origin);

        $creditedId = null;
        if ($target) {
            $newRemaining = (int)$target['sessions_remaining'] + 1;
            $cap = (int)($target['sessions_total'] ?? 0);
            if ($cap > 0 && $newRemaining > $cap) {
                $newRemaining = $cap;
            }
            $bonoModel->update($target['id'], ['sessions_remaining' => $newRemaining]);
            $creditedId = (int)$target['id'];
        } else {
            log_message('warning', "doRefund: no se pudo devolver el bono del jugador {$player['user_id']} (fila csp {$player['id']}): sin bono destino.");
        }

        $this->playerModel->update($player['id'], [
            'bono_deducted_at'      => null,
            'bono_deducted_from_id' => null,
        ]);

        BonoLedgerService::log((int) $player['user_id'], BonoLedgerService::REFUNDED, $creditedId ? 1 : 0, $creditedId, (int) $player['session_id'],
            $creditedId ? null : 'Sin bono destino: la sesión no se pudo acreditar');

        return ['refunded' => true, 'bono_id' => $creditedId];
    }

    /**
     * Devuelve el bono descontado a un jugador concreto de una sesión (acción
     * manual del admin: inverso de "Descontar bono").
     *
     * @return array{success:bool,sessions_remaining?:int,bono_name?:?string,error?:string}
     */
    public function refundBonoForPlayer(int $sessionId, int $playerId): array
    {
        $player = $this->playerModel
            ->where('session_id', $sessionId)
            ->where('user_id', $playerId)
            ->first();

        if (!$player) {
            return ['success' => false, 'error' => 'Alumno no asignado a esta sesión.'];
        }
        if (empty($player['bono_deducted_at'])) {
            return ['success' => false, 'error' => 'Este alumno no tiene ningún bono descontado en esta sesión.'];
        }

        $this->db->transBegin();
        try {
            $credited = $this->doRefund($player)['bono_id'];
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        // Reportar sobre el bono realmente acreditado (así el contador de la
        // pantalla refleja el cambio exacto). Si no se pudo acreditar ninguno,
        // caemos al bono activo del alumno.
        $bono = $credited
            ? $this->db->table('player_bonos pb')
                ->select('pb.sessions_remaining, bt.name AS bono_name')
                ->join('bono_types bt', 'bt.id = pb.bono_type_id')
                ->where('pb.id', $credited)
                ->get()->getRowArray()
            : null;

        if (!$bono) {
            $bono = $this->db->table('player_bonos pb')
                ->select('pb.sessions_remaining, bt.name AS bono_name')
                ->join('bono_types bt', 'bt.id = pb.bono_type_id')
                ->where('pb.player_id', $playerId)
                ->where('pb.sessions_remaining >', 0)
                ->groupStart()
                    ->where('pb.expires_at IS NULL')
                    ->orWhere('pb.expires_at >=', date('Y-m-d'))
                ->groupEnd()
                ->orderBy('pb.created_at', 'ASC')
                ->get()->getRowArray();
        }

        return [
            'success'            => true,
            'sessions_remaining' => $bono ? (int)$bono['sessions_remaining'] : 0,
            'bono_id'            => $credited ?: null,
            'bono_name'          => $bono['bono_name'] ?? null,
        ];
    }

    /** Nº de bonos aún descontados (no revertidos) en una sesión. */
    public function countDeductedBonos(int $sessionId): int
    {
        return (int)$this->playerModel
            ->where('session_id', $sessionId)
            ->where('bono_deducted_at IS NOT NULL', null, false)
            ->countAllResults();
    }

    /**
     * Devuelve TODOS los bonos descontados de una sesión (al cancelar o
     * eliminar la sesión: la clase no se imparte, no debe consumir bonos).
     *
     * @return int  nº de bonos devueltos
     */
    private function refundAllDeductedForSession(int $sessionId): int
    {
        $rows = $this->playerModel
            ->where('session_id', $sessionId)
            ->where('bono_deducted_at IS NOT NULL', null, false)
            ->findAll();

        if (empty($rows)) {
            return 0;
        }

        $n = 0;
        $this->db->transBegin();
        try {
            foreach ($rows as $row) {
                if ($this->doRefund($row)['refunded']) {
                    $n++;
                }
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
        return $n;
    }

    /**
     * Historial de sesiones completadas con resumen de asistencia y estado de bonos.
     */
    public function getAttendanceHistorial(int $limit = 50): array
    {
        $sessions = $this->db->table('class_sessions cs')
            ->select('cs.id, cs.title, cs.session_date, cs.start_time, cs.end_time, cs.status')
            ->where('cs.status', 'completed')
            ->orderBy('cs.session_date', 'DESC')
            ->orderBy('cs.start_time', 'DESC')
            ->limit($limit)
            ->get()->getResultArray();

        $bonoModel = new PlayerBonoModel();

        foreach ($sessions as &$s) {
            $sid = (int)$s['id'];

            // Coaches
            $s['coaches'] = $this->db->table('class_session_coaches csc')
                ->select('u.name')
                ->join('users u', 'u.id = csc.user_id')
                ->where('csc.session_id', $sid)
                ->get()->getResultArray();

            // Jugadores con estado bono actual
            $players = $this->db->table('class_session_players csp')
                ->select('csp.user_id, csp.attendance, csp.absence_reason, csp.bono_deducted_at, u.name')
                ->join('users u', 'u.id = csp.user_id')
                ->where('csp.session_id', $sid)
                ->orderBy('u.name')
                ->get()->getResultArray();

            $counts = ['present' => 0, 'absent' => 0, 'unjustified' => 0, 'pending' => 0, 'other' => 0];
            $today = date('Y-m-d');
            foreach ($players as &$p) {
                $activeBono = $this->db->table('player_bonos pb')
                    ->select('pb.sessions_remaining, bt.name AS bono_name')
                    ->join('bono_types bt', 'bt.id = pb.bono_type_id')
                    ->where('pb.player_id', (int)$p['user_id'])
                    ->where('pb.sessions_remaining >', 0)
                    ->groupStart()
                        ->where('pb.expires_at IS NULL')
                        ->orWhere('pb.expires_at >=', $today)
                    ->groupEnd()
                    ->orderBy('pb.created_at', 'ASC')
                    ->get()->getRowArray();
                $p['sessions_remaining'] = $activeBono ? (int)$activeBono['sessions_remaining'] : null;
                $p['bono_name']          = $activeBono ? $activeBono['bono_name'] : null;

                if ($p['attendance'] === 'present')          $counts['present']++;
                elseif ($p['attendance'] === 'absent')       $counts['absent']++;
                elseif ($p['attendance'] === 'unjustified')  $counts['unjustified']++;
                elseif ($p['attendance'] === 'pending')      $counts['pending']++;
                else                                         $counts['other']++;
            }
            unset($p);

            $s['players']       = $players;
            $s['player_counts'] = $counts;
        }
        unset($s);

        return $sessions;
    }

    /**
     * Devuelve todas las sesiones de una semana, agrupadas por día.
     * $weekOffset: 0 = semana actual, -1 = semana anterior, etc.
     * $search: filtra por nombre de alumno o entrenador (parcial, case-insensitive).
     */
    public function getWeekSessions(int $weekOffset = 0, string $search = ''): array
    {
        $monday = new \DateTime('monday this week');
        if ($weekOffset !== 0) {
            $monday->modify(($weekOffset > 0 ? '+' : '') . $weekOffset . ' weeks');
        }
        $sunday = clone $monday;
        $sunday->modify('+6 days');

        $weekStart = $monday->format('Y-m-d');
        $weekEnd   = $sunday->format('Y-m-d');

        // Obtener sesiones del período
        $sessions = $this->db->table('class_sessions cs')
            ->select('cs.id, cs.title, cs.session_date, cs.start_time, cs.end_time, cs.status, cs.lista_pasada_at, cs.lista_pasada_by, u.name AS lista_pasada_by_name')
            ->join('users u', 'u.id = cs.lista_pasada_by', 'left')
            ->where('cs.session_date >=', $weekStart)
            ->where('cs.session_date <=', $weekEnd)
            ->where('cs.status !=', 'cancelled')
            ->orderBy('cs.session_date', 'ASC')
            ->orderBy('cs.start_time', 'ASC')
            ->get()->getResultArray();

        $today  = date('Y-m-d');
        $search = strtolower(trim($search));
        $externosSvc = new ExternosService();

        foreach ($sessions as &$s) {
            $sid = (int)$s['id'];

            $s['coaches'] = $this->db->table('class_session_coaches csc')
                ->select('csc.user_id, u.name')
                ->join('users u', 'u.id = csc.user_id')
                ->where('csc.session_id', $sid)
                ->orderBy('u.name')
                ->get()->getResultArray();

            $players = $this->db->table('class_session_players csp')
                ->select('csp.id AS csp_id, csp.user_id, csp.attendance, csp.absence_reason, csp.absence_notes, csp.bono_deducted_at, u.name, u.email')
                ->join('users u', 'u.id = csp.user_id')
                ->where('csp.session_id', $sid)
                ->orderBy('u.name')
                ->get()->getResultArray();

            // Enriquecer con bono activo
            foreach ($players as &$p) {
                $activeBono = $this->db->table('player_bonos pb')
                    ->select('pb.sessions_remaining, bt.name AS bono_name')
                    ->join('bono_types bt', 'bt.id = pb.bono_type_id')
                    ->where('pb.player_id', (int)$p['user_id'])
                    ->where('pb.sessions_remaining >', 0)
                    ->groupStart()
                        ->where('pb.expires_at IS NULL')
                        ->orWhere('pb.expires_at >=', $today)
                    ->groupEnd()
                    ->orderBy('pb.created_at', 'ASC')
                    ->get()->getRowArray();
                $p['sessions_remaining'] = $activeBono ? (int)$activeBono['sessions_remaining'] : null;
                $p['bono_name']          = $activeBono ? $activeBono['bono_name'] : null;
            }
            unset($p);

            $s['players'] = $players;

            // Personas externas (sin cuenta de alumno): también pasan lista y cuentan en los contadores.
            $s['externos'] = $externosSvc->available() ? $externosSvc->forSession($sid, false) : [];

            // Contadores
            $counts = ['present' => 0, 'absent' => 0, 'unjustified' => 0, 'pending' => 0];
            foreach ($players as $p) {
                if (isset($counts[$p['attendance']])) $counts[$p['attendance']]++;
                else $counts['pending']++;
            }
            foreach ($s['externos'] as $x) {
                if (isset($counts[$x['attendance']])) $counts[$x['attendance']]++;
                else $counts['pending']++;
            }
            $s['player_counts'] = $counts;
        }
        unset($s);

        // Filtrar por búsqueda (alumno o entrenador)
        if ($search !== '') {
            $sessions = array_filter($sessions, function ($s) use ($search) {
                foreach ($s['players'] as $p) {
                    if (str_contains(strtolower($p['name']), $search)) return true;
                }
                foreach ($s['externos'] ?? [] as $x) {
                    if (str_contains(strtolower($x['name']), $search)) return true;
                }
                foreach ($s['coaches'] as $c) {
                    if (str_contains(strtolower($c['name']), $search)) return true;
                }
                return false;
            });
            $sessions = array_values($sessions);
        }

        // Agrupar por día
        $byDay = [];
        foreach ($sessions as $s) {
            $day = $s['session_date'];
            if (!isset($byDay[$day])) $byDay[$day] = [];
            $byDay[$day][] = $s;
        }

        // Asegurar todos los días de la semana (incluso sin sesiones)
        $result = [];
        $cursor = clone $monday;
        for ($i = 0; $i < 7; $i++) {
            $key = $cursor->format('Y-m-d');
            $result[$key] = $byDay[$key] ?? [];
            $cursor->modify('+1 day');
        }

        return [
            'week_start' => $weekStart,
            'week_end'   => $weekEnd,
            'week_offset' => $weekOffset,
            'by_day'     => $result,
        ];
    }


    public function cancelSession(int $id): bool
    {
        $before = $this->sessionModel->find($id);

        // Una clase cancelada no se imparte: se devuelven los bonos ya descontados.
        $this->refundAllDeductedForSession($id);
        $ok = (bool)$this->sessionModel->update($id, ['status' => 'cancelled']);

        if ($ok && $before && ($actor = $this->actorId()) > 0) {
            $this->notices()->cancelled($before, $actor);
        }
        return $ok;
    }

    // ────────────────────────────────────────────────────────────────
    //  Eliminar
    // ────────────────────────────────────────────────────────────────

    /**
     * Estados de asistencia que ya son histórico: si un alumno tiene uno de
     * estos (o un bono descontado), su fila no se puede borrar (v1.33.0).
     * `pending` y `confirmed` son planificación y sí se pueden quitar.
     */
    public const HISTORY_ATTENDANCE = ['present', 'absent', 'unjustified', 'declined'];

    /** ¿La fila de un alumno en una sesión ya es histórico? Pura. */
    public static function playerRowHasHistory(?array $row): bool
    {
        return $row !== null && (
            in_array($row['attendance'] ?? 'pending', self::HISTORY_ATTENDANCE, true)
            || !empty($row['bono_deducted_at'])
        );
    }

    /**
     * Motivo por el que NO se puede borrar una sesión, o null si se puede.
     * Solo se borran sesiones futuras, programadas y sin nada registrado; el
     * resto se cancela (v1.33.0 «Nada se borra»). Pura.
     *
     * @param array<int,array> $players filas de class_session_players
     */
    public static function sessionDeletionBlocker(array $session, array $players, string $today): ?string
    {
        if (($session['status'] ?? 'scheduled') !== 'scheduled') {
            return 'La sesión ya está cerrada o cancelada: forma parte del histórico y no se puede eliminar.';
        }
        if (($session['session_date'] ?? '') < $today) {
            return 'La sesión ya pasó: cancélala si no se llegó a dar, pero no se elimina.';
        }
        if (!empty($session['lista_pasada_at'])) {
            return 'Ya se pasó lista en esta sesión: cancélala en lugar de eliminarla.';
        }
        foreach ($players as $p) {
            if (self::playerRowHasHistory($p)) {
                return 'Algún alumno ya tiene asistencia, aviso de ausencia o bono registrado: cancela la sesión en lugar de eliminarla.';
            }
        }
        return null;
    }

    /** Motivo por el que NO se puede quitar a un alumno de una sesión, o null. Pura. */
    public static function playerRemovalBlocker(array $session, ?array $row, string $today): ?string
    {
        if ($row === null) {
            return null;
        }
        if (($session['status'] ?? 'scheduled') !== 'scheduled' || ($session['session_date'] ?? '') < $today) {
            return 'La sesión ya pasó o está cerrada: marca su ausencia en lugar de quitarlo.';
        }
        if (self::playerRowHasHistory($row)) {
            return 'Ya tiene asistencia, aviso de ausencia o bono registrado en esta sesión: marca su ausencia en lugar de quitarlo.';
        }
        return null;
    }

    /**
     * Elimina una sesión solo si no tiene histórico (ver sessionDeletionBlocker).
     * Deja en auditoría una foto de la sesión y su lista antes de borrarla.
     *
     * @return array{success:bool,error?:string}
     */
    public function deleteSession(int $id): array
    {
        $session = $this->sessionModel->find($id);
        if (!$session) {
            return ['success' => false, 'error' => 'Sesión no encontrada.'];
        }
        $players = $this->db->table('class_session_players')->where('session_id', $id)->get()->getResultArray();
        $coaches = $this->db->table('class_session_coaches')->where('session_id', $id)->get()->getResultArray();

        // Personas externas (clase de prueba / suelta): si alguna ya tiene asistencia, es histórico.
        $guests = $this->db->tableExists('class_session_guests')
            ? $this->db->table('class_session_guests')->where('session_id', $id)->get()->getResultArray()
            : [];

        $blocker = self::sessionDeletionBlocker($session, $players, date('Y-m-d'));
        if ($blocker === null) {
            foreach ($guests as $g) {
                if (($g['attendance'] ?? 'pending') !== 'pending') {
                    $blocker = 'Una persona externa ya tiene asistencia registrada: cancela la sesión en lugar de eliminarla.';
                    break;
                }
                if (ExternosService::hasPayments((int) $g['id'])) {
                    $blocker = 'Una persona externa tiene cobros registrados: cancela la sesión en lugar de eliminarla.';
                    break;
                }
            }
        }
        if ($blocker !== null) {
            AuditService::record('class_session', $id, AuditService::BLOCKED, null, null, $blocker);
            return ['success' => false, 'error' => $blocker];
        }

        AuditService::record('class_session', $id, AuditService::DELETE,
            ['session' => $session, 'players' => $players, 'coaches' => $coaches, 'guests' => $guests], null,
            'Sesión futura sin histórico');
        if ($guests) {
            // Solo el vínculo con esta clase: la ficha de la persona NO se borra.
            $this->db->table('class_session_guests')->where('session_id', $id)->delete();
        }

        // Por seguridad (no debería haber ninguno si pasó el bloqueo).
        $this->refundAllDeductedForSession($id);
        $this->db->table('class_session_coaches')->where('session_id', $id)->delete();
        $this->db->table('class_session_players')->where('session_id', $id)->delete();
        $this->sessionModel->delete($id);
        return ['success' => true];
    }

    // ────────────────────────────────────────────────────────────────
    //  Entrenadores
    // ────────────────────────────────────────────────────────────────

    public function addCoach(int $sessionId, int $userId): array
    {
        // Max 1 coach per session
        $count = (int)$this->coachModel->where('session_id', $sessionId)->countAllResults();
        if ($count >= 1) {
            return ['success' => false, 'error' => 'Solo se permite 1 entrenador por sesión.'];
        }
        $this->coachModel->insert(['session_id' => $sessionId, 'user_id' => $userId]);
        return ['success' => true];
    }

    public function removeCoach(int $sessionId, int $userId): array
    {
        $others = (int) $this->db->table('class_session_coaches')
            ->where('session_id', $sessionId)->where('user_id !=', $userId)->countAllResults();
        if ($others === 0) {
            return ['success' => false, 'error' => 'Una clase no puede quedar sin responsable: cambia el responsable en lugar de quitarlo.'];
        }
        $this->db->table('class_session_coaches')
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->delete();
        return ['success' => true];
    }

    /**
     * ¿Este usuario aparece como responsable en alguna sesión (pasada o
     * futura)? Decide si un admin/superadmin ve el toggle "Todas" / "Mis
     * clases": si nunca ha sido responsable de nada, no hay nada que aislar.
     */
    public function hasOwnAssignedSessions(int $userId): bool
    {
        return $this->coachModel->where('user_id', $userId)->countAllResults() > 0;
    }

    public function getCoachesForSession(int $sessionId): array
    {
        return $this->db->table('class_session_coaches csc')
            ->select('csc.session_id, csc.user_id, u.name, u.email')
            ->join('users u', 'u.id = csc.user_id')
            ->where('csc.session_id', $sessionId)
            ->orderBy('u.name')
            ->get()->getResultArray();
    }

    /**
     * Nº de sesiones programadas (incluida esta) de la misma clase
     * recurrente a partir de la fecha de esta sesión — para la UI "esta y
     * las siguientes (N sesiones)" al cambiar de responsable (TICKET-011).
     * 0 si la sesión no pertenece a una clase recurrente.
     */
    public function countFutureSeriesSessions(int $sessionId): int
    {
        $session = $this->sessionModel->find($sessionId);
        if (!$session || empty($session['class_id'])) {
            return 0;
        }

        return (int) $this->db->table('class_sessions')
            ->where('class_id', $session['class_id'])
            ->where('session_date >=', $session['session_date'])
            ->where('status', 'scheduled')
            ->countAllResults();
    }

    // ────────────────────────────────────────────────────────────────
    //  Continuación de clases recurrentes (renovación de la serie)
    // ────────────────────────────────────────────────────────────────

    /**
     * Estado de renovación de una clase recurrente: cuántas sesiones
     * 'scheduled' le quedan y si ya se generó su continuación.
     * `is_last` es true tanto si queda exactamente 1 sesión programada
     * (la serie está a punto de terminar) como si ya no queda ninguna (la
     * serie ya terminó) — en ambos casos tiene sentido ofrecer continuarla.
     *
     * @return array{class:array,scheduled_remaining:int,is_last:bool,already_renewed:bool}|null
     *         null si $classId no existe o no es una clase recurrente.
     */
    public function getRecurringSeriesStatus(int $classId): ?array
    {
        $class = $this->classModel->find($classId);
        if (!$class || ($class['type'] ?? '') !== 'recurring') {
            return null;
        }

        $scheduledRemaining = (int) $this->db->table('class_sessions')
            ->where('class_id', $classId)
            ->where('status', 'scheduled')
            ->countAllResults();

        return [
            'class'               => $class,
            'scheduled_remaining' => $scheduledRemaining,
            'is_last'             => $scheduledRemaining <= 1,
            'already_renewed'     => !empty($class['renewed_to_class_id']),
        ];
    }

    /**
     * Valores por defecto para el modal "Continuar clases recurrentes":
     * mismo patrón de días un mes después, mismos horarios/lugar/objetivo
     * de la plantilla, y responsable/alumnos heredados de la última sesión
     * de la serie (esos datos no se guardan en la plantilla, solo por
     * sesión). Todo queda editable en el modal antes de confirmar.
     *
     * @return array|null null si $classId no es una clase recurrente.
     */
    public function getRenewalDefaults(int $classId): ?array
    {
        $class = $this->classModel->find($classId);
        if (!$class || ($class['type'] ?? '') !== 'recurring') {
            return null;
        }

        $refSession = $this->db->table('class_sessions')
            ->where('class_id', $classId)
            ->orderBy('session_date', 'DESC')
            ->orderBy('id', 'DESC')
            ->get(1)->getRowArray();

        $sessionType = $refSession['session_type'] ?? 'coach';
        $coachIds    = $refSession ? array_map('intval', array_column($this->getCoachesForSession((int) $refSession['id']), 'user_id')) : [];
        $playerIds   = $refSession ? array_map('intval', array_column($this->getPlayersForSession((int) $refSession['id']), 'user_id')) : [];

        $days = json_decode((string) $class['recurrence_days'], true);
        $days = is_array($days) ? array_map('intval', $days) : [];

        $newStart = $class['recurrence_start'] ? (new \DateTime($class['recurrence_start']))->modify('+1 month')->format('Y-m-d') : null;
        $newEnd   = $class['recurrence_end']   ? (new \DateTime($class['recurrence_end']))->modify('+1 month')->format('Y-m-d')   : null;

        return [
            'title'            => $class['title'],
            'description'      => $class['description'],
            'class_format'     => $class['class_format'] ?? 'individual',
            'session_type'     => in_array($sessionType, ['coach', 'staff']) ? $sessionType : 'coach',
            'recurrence_days'  => $days,
            'recurrence_start' => $newStart,
            'recurrence_end'   => $newEnd,
            'start_time'       => $class['recurrence_time_start'] ? substr((string) $class['recurrence_time_start'], 0, 5) : null,
            'end_time'         => $class['recurrence_time_end'] ? substr((string) $class['recurrence_time_end'], 0, 5) : null,
            'location_id'      => $class['default_location_id'],
            'location_custom'  => $class['default_location_custom'],
            'focus'            => $class['default_focus'],
            'coach_ids'        => $coachIds,
            'player_ids'       => $playerIds,
        ];
    }

    /**
     * Continúa una clase recurrente ya terminada (o a punto de terminar)
     * generando una nueva plantilla enlazada, con sus sesiones. Reutiliza
     * createRecurring() para la validación y generación — $data ya debe
     * traer los mismos campos que la creación de una clase recurrente
     * (title, recurrence_days[], recurrence_start/end, start_time/end_time,
     * class_format, session_type, location_id/custom, focus, coach_ids[],
     * player_ids[]), normalmente precargados desde getRenewalDefaults() y
     * editados en el modal antes de confirmar.
     *
     * Una serie solo se puede continuar una vez (`renewed_to_class_id`).
     */
    public function renewRecurringClass(int $sourceClassId, array $data, int $userId): array
    {
        $source = $this->classModel->find($sourceClassId);
        if (!$source || ($source['type'] ?? '') !== 'recurring') {
            return ['success' => false, 'error' => 'La clase original no es una serie recurrente.'];
        }
        if (!empty($source['renewed_to_class_id'])) {
            return ['success' => false, 'error' => 'Esta serie recurrente ya se ha continuado.'];
        }
        // El responsable es obligatorio al continuar una serie (a diferencia
        // de crear/editar una clase suelta, donde sí puede quedar sin
        // asignar) — no puede colar en silencio sin entrenador/staff.
        if (empty(array_filter(array_map('intval', (array) ($data['coach_ids'] ?? []))))) {
            return ['success' => false, 'error' => 'Debes asignar un responsable (entrenador o staff) para continuar la serie.'];
        }

        $data['type'] = 'recurring';
        $result = $this->createRecurring($data, $userId);
        if (!$result['success']) {
            return $result;
        }
        if ($result['count'] === 0) {
            // El rango de fechas indicado no contiene ningún día de la
            // semana marcado: no tiene sentido dejar una plantilla vacía.
            $this->classModel->delete((int) $result['class_id']);
            return ['success' => false, 'error' => 'El rango de fechas indicado no genera ninguna sesión con los días de la semana marcados.'];
        }

        $this->classModel->update($sourceClassId, ['renewed_to_class_id' => $result['class_id']]);
        $this->classModel->update((int) $result['class_id'], ['renewed_from_class_id' => $sourceClassId]);

        return $result;
    }

    /**
     * Amplía una clase recurrente con N sesiones más IDÉNTICAS a la última
     * (misma hora, lugar, objetivo, formato, responsable y alumnos), siguiendo
     * los mismos días de la semana a partir del día siguiente a la última
     * sesión. Se quedan dentro de la misma serie (mismo `class_id`).
     *
     * @return array{success:bool,error?:string,count?:int,id?:int,class_id?:int,coverage?:array}
     */
    public function addSessionsToSeries(int $classId, int $count, int $userId): array
    {
        $class = $this->classModel->find($classId);
        if (!$class || ($class['type'] ?? '') !== 'recurring') {
            return ['success' => false, 'error' => 'La clase no es una serie recurrente.'];
        }
        if ($count < 1 || $count > BonoCoverageService::MAX_SERIES_SESSIONS) {
            return ['success' => false, 'error' => 'Indica entre 1 y ' . BonoCoverageService::MAX_SERIES_SESSIONS . ' clases.'];
        }

        // Plantilla = última sesión de la serie (la más reciente no cancelada;
        // si todas están canceladas, la más reciente sin más).
        $ref = $this->db->table('class_sessions')
            ->where('class_id', $classId)->where('status !=', 'cancelled')
            ->orderBy('session_date', 'DESC')->orderBy('id', 'DESC')->get(1)->getRowArray()
            ?? $this->db->table('class_sessions')
                ->where('class_id', $classId)
                ->orderBy('session_date', 'DESC')->orderBy('id', 'DESC')->get(1)->getRowArray();
        if (!$ref) {
            return ['success' => false, 'error' => 'La serie no tiene ninguna sesión que copiar.'];
        }
        $last = $this->db->table('class_sessions')->selectMax('session_date', 'd')
            ->where('class_id', $classId)->get()->getRowArray();
        $lastDate = (string) ($last['d'] ?? $ref['session_date']);

        $days = json_decode((string) $class['recurrence_days'], true);
        $days = is_array($days) ? array_values(array_filter(array_map('intval', $days))) : [];
        if (empty($days)) {
            $days = [(int) date('N', strtotime($ref['session_date']))];
        }

        $from  = (new \DateTime($lastDate))->modify('+1 day')->format('Y-m-d');
        $dates = BonoCoverageService::recurrenceDatesLimited($days, $from, $count, null);
        if (empty($dates)) {
            return ['success' => false, 'error' => 'No se han podido calcular las fechas de las nuevas clases.'];
        }

        $coachIds  = array_map('intval', array_column($this->getCoachesForSession((int) $ref['id']), 'user_id'));
        $playerRows = $this->getPlayersForSession((int) $ref['id']);
        $playerIds = array_map('intval', array_column($playerRows, 'user_id'));
        $coachMap  = [];
        foreach ($playerRows as $pr) {
            if (!empty($pr['coach_id'])) {
                $coachMap[(int) $pr['user_id']] = (int) $pr['coach_id'];
            }
        }

        $plan = $this->planSeriesCoverage($playerIds, $dates);
        $coverage = $plan['coverage'];

        $ids = [];
        foreach ($dates as $date) {
            $sid = $this->insertSingle([
                'title'           => $ref['title'],
                'session_date'    => $date,
                'start_time'      => substr((string) $ref['start_time'], 0, 5),
                'end_time'        => substr((string) $ref['end_time'], 0, 5),
                'location_id'     => $ref['location_id'],
                'location_custom' => $ref['location_custom'],
                'focus'           => $ref['focus'],
                'class_format'    => $ref['class_format'],
                'session_type'    => $ref['session_type'],
            ], $userId, $classId);
            if (!$sid) {
                continue;
            }
            $ids[] = $sid;
            $this->syncCoaches($sid, $coachIds);
            $this->syncPlayers($sid, $playerIds, $coachMap, false);
            foreach ($playerIds as $pid) {
                $status = $coverage[$pid]['allocation'][$date]['status'] ?? null;
                if ($status !== null) {
                    $this->db->table('class_session_players')
                        ->where('session_id', $sid)->where('user_id', $pid)
                        ->update(['bono_coverage' => $status]);
                }
            }
        }

        if (empty($ids)) {
            return ['success' => false, 'error' => 'No se pudo crear ninguna clase.'];
        }

        // La serie ahora llega hasta la última fecha creada.
        $this->classModel->update($classId, ['recurrence_end' => end($dates)]);

        $this->notices()->created($ids, $userId);

        return ['success' => true, 'count' => count($ids), 'id' => $ids[0], 'class_id' => $classId, 'coverage' => $plan['payload']];
    }

    /**
     * Elimina la serie recurrente: borra las sesiones SIN histórico (futuras,
     * programadas, sin asistencia ni bonos) y CONSERVA el resto (v1.33.0).
     * La plantilla y sus enlaces de renovación solo se eliminan si no queda
     * ninguna sesión.
     *
     * @return array{sessions:int,kept:int,refunded:int,template_deleted:bool}
     */
    public function deleteSeries(int $classId): array
    {
        $ids = array_map('intval', array_column(
            $this->db->table('class_sessions')->select('id')->where('class_id', $classId)->get()->getResultArray(),
            'id'
        ));
        $deleted = 0;
        $kept    = 0;
        foreach ($ids as $sid) {
            $r = $this->deleteSession($sid);
            $r['success'] ? $deleted++ : $kept++;
        }

        $templateDeleted = false;
        if ($kept === 0) {
            $template = $this->classModel->find($classId);
            // Desenlazar renovaciones que apuntaran a esta plantilla.
            $this->db->table('classes')->where('renewed_to_class_id', $classId)->update(['renewed_to_class_id' => null]);
            $this->db->table('classes')->where('renewed_from_class_id', $classId)->update(['renewed_from_class_id' => null]);
            if ($template) {
                AuditService::record('class', $classId, AuditService::DELETE, $template, null, 'Serie sin sesiones con histórico');
            }
            $this->classModel->delete($classId);
            $templateDeleted = true;
        }

        return ['sessions' => $deleted, 'kept' => $kept, 'refunded' => 0, 'template_deleted' => $templateDeleted];
    }

    /**
     * Cambia el responsable (entrenador o staff) de una sesión y, si se
     * pide, de las siguientes sesiones programadas de la misma clase
     * recurrente (TICKET-011 — "controlar el calendario de los
     * entrenadores").
     *
     * - Solo sesiones `scheduled`: una cerrada o cancelada no se toca
     *   (misma invariante que el cierre ágil de sesiones, v1.4.0).
     * - El nuevo responsable (si se indica) debe existir, estar activo y
     *   tener un rol válido para el `session_type` de la sesión.
     * - Arrastra a los alumnos cuyo `coach_id` era el responsable anterior
     *   (o no tenían ninguno) al nuevo, para no dejar referencias colgando
     *   a alguien que ya no da la clase. Un alumno con un responsable
     *   distinto asignado a propósito (caso raro, ver TICKET-011 §1) no se
     *   toca.
     * - Avisa por notificación al responsable anterior (si cambia) y al
     *   nuevo, con un solo aviso resumido si afecta a varias sesiones.
     *
     * @param string $scope 'single' = solo esta sesión; 'series' = esta y
     *                       las siguientes sesiones programadas de la misma
     *                       clase recurrente (si no pertenece a una, se
     *                       comporta igual que 'single').
     */
    public function changeResponsible(int $sessionId, ?int $newUserId, string $scope, int $actorId): array
    {
        $session = $this->sessionModel->find($sessionId);
        if (!$session) {
            return ['success' => false, 'error' => 'Sesión no encontrada.'];
        }
        if ($session['status'] !== 'scheduled') {
            return ['success' => false, 'error' => 'No se puede cambiar el responsable de una sesión cerrada o cancelada.'];
        }

        if ($newUserId === null) {
            return ['success' => false, 'error' => 'Una clase no puede quedar sin responsable: elige un entrenador o staff.'];
        }

        $sessionType  = $session['session_type'] ?? 'coach';
        $allowedRoles = $sessionType === 'staff' ? self::RESPONSABLE_STAFF_ROLES : self::RESPONSABLE_TECNICO_ROLES;

        if ($newUserId !== null) {
            $newUser = (new UserModel())->find($newUserId);
            if (!$newUser || $newUser['status'] !== 'active' || !in_array($newUser['role'], $allowedRoles, true)) {
                return ['success' => false, 'error' => 'La persona seleccionada no puede ser responsable de esta sesión.'];
            }
        }

        // Sesiones afectadas: solo esta, o esta y las siguientes programadas
        // de la misma clase recurrente.
        $targetIds = [$sessionId];
        if ($scope === 'series' && !empty($session['class_id'])) {
            $rows = $this->db->table('class_sessions')
                ->select('id')
                ->where('class_id', $session['class_id'])
                ->where('session_date >=', $session['session_date'])
                ->where('status', 'scheduled')
                ->get()->getResultArray();
            $targetIds = array_map('intval', array_column($rows, 'id')) ?: [$sessionId];
        }

        $previousCoachIds = [];

        $this->db->transStart();
        foreach ($targetIds as $sid) {
            $current = $this->getCoachesForSession($sid);
            $oldId   = isset($current[0]) ? (int) $current[0]['user_id'] : null;

            if ($oldId !== null && $oldId !== $newUserId) {
                $previousCoachIds[] = $oldId;
            }

            $this->syncCoaches($sid, $newUserId !== null ? [$newUserId] : []);

            // Los alumnos que tenían al responsable anterior (o ninguno) pasan
            // al nuevo; uno con otro responsable asignado a propósito no se toca.
            $builder = $this->db->table('class_session_players')->where('session_id', $sid);
            if ($oldId !== null) {
                $builder->groupStart()->where('coach_id', $oldId)->orWhere('coach_id', null)->groupEnd();
            } else {
                // whereNull() no existe en esta versión de CI4/MySQLi Builder
                // (misma trampa que orWhereNull(), ver Routes.php/CLAUDE.md).
                $builder->where('coach_id', null);
            }
            $builder->update(['coach_id' => $newUserId, 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $this->db->transComplete();

        if (!$this->db->transStatus()) {
            return ['success' => false, 'error' => 'No se pudo guardar el cambio de responsable.'];
        }

        $this->notifyResponsibleChange(
            $session,
            array_values(array_unique($previousCoachIds)),
            $newUserId,
            count($targetIds),
            $actorId
        );

        return [
            'success'          => true,
            'sessions_changed' => count($targetIds),
            'session_ids'      => $targetIds,
        ];
    }

    /**
     * Aviso de cambio de responsable: al anterior (si tenía y cambia) y al
     * nuevo (si se asigna), sin duplicar si el propio actor es uno de ellos.
     * Un solo aviso resumido cuando afecta a varias sesiones de una serie.
     */
    private function notifyResponsibleChange(array $session, array $previousCoachIds, ?int $newUserId, int $sessionsChanged, int $actorId): void
    {
        if (empty($previousCoachIds) && $newUserId === null) {
            return;
        }

        $title = $sessionsChanged > 1
            ? sprintf('📅 Cambio de responsable: %d sesiones de "%s"', $sessionsChanged, $session['title'])
            : sprintf('📅 Cambio de responsable: %s', $session['title']);
        $dateLabel  = date('d/m/Y', strtotime($session['session_date']));
        $notifModel = new NotificationModel();

        foreach ($previousCoachIds as $oldId) {
            if ($oldId === $actorId) {
                continue;
            }
            $body = $sessionsChanged > 1
                ? "Ya no eres responsable de {$sessionsChanged} sesiones de \"{$session['title']}\" (desde el {$dateLabel})."
                : "Ya no eres responsable de la clase \"{$session['title']}\" del {$dateLabel}.";
            $notifModel->createWithRecipients([
                'sender_id'   => $actorId,
                'type'        => 'individual',
                'title'       => $title,
                'body'        => $body,
                'created_at'  => date('Y-m-d H:i:s'),
                'source_type' => NotificationModel::SOURCE_CLASS,
                'source_id'   => (int) $session['id'],
            ], [$oldId]);
        }

        if ($newUserId !== null && $newUserId !== $actorId) {
            $body = $sessionsChanged > 1
                ? "Se te han asignado {$sessionsChanged} sesiones de \"{$session['title']}\" (desde el {$dateLabel})."
                : "Se te ha asignado como responsable de la clase \"{$session['title']}\" del {$dateLabel}.";
            $notifModel->createWithRecipients([
                'sender_id'   => $actorId,
                'type'        => 'individual',
                'title'       => $title,
                'body'        => $body,
                'created_at'  => date('Y-m-d H:i:s'),
                'source_type' => NotificationModel::SOURCE_CLASS,
                'source_id'   => (int) $session['id'],
            ], [$newUserId]);
        }
    }

    // ────────────────────────────────────────────────────────────────
    //  Jugadores
    // ────────────────────────────────────────────────────────────────

    public function addPlayer(int $sessionId, array $data): array
    {
        $userId = (int)($data['user_id'] ?? 0);
        if (!$userId) return ['success' => false, 'error' => 'Usuario no válido.'];

        if ($this->playerModel->where('session_id', $sessionId)->where('user_id', $userId)->first()) {
            return ['success' => false, 'error' => 'El jugador ya está en esta sesión.'];
        }

        $session = $this->sessionModel->find($sessionId);
        $fmt = $session['class_format'] ?? 'individual';
        $maxPlayers = $fmt === 'pareja' ? 2 : 1;

        $currentCount = $this->db->table('class_session_players')
            ->where('session_id', $sessionId)
            ->countAllResults();
        if ($currentCount >= $maxPlayers) {
            $label = $maxPlayers === 1 ? '1 alumno (clase individual)' : '2 alumnos (clase en pareja)';
            return ['success' => false, 'error' => "Sesión completa: máximo {$label}."];
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('class_session_players')->insert([
            'id'         => $this->nextPlayerRowId(),
            'session_id' => $sessionId,
            'user_id'    => $userId,
            'coach_id'   => ($data['coach_id'] ?? '') ?: null,
            'attendance' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $coverage = $this->markCoverage($sessionId, [$userId])[$userId] ?? null;

        if ($session && ($actor = $this->actorId()) > 0) {
            $this->notices()->playersChanged($session, [$userId], [], $actor);
        }

        return ['success' => true, 'coverage' => $coverage];
    }

    /**
     * Alumnos que NO se pudieron quitar al sincronizar la lista de una sesión
     * por tener histórico (v1.33.0). El controller los lee con takeKeptPlayers().
     *
     * @var array<int,array{session_id:int,user_id:int,reason:string}>
     */
    protected array $keptPlayers = [];

    /** @return array<int,array{session_id:int,user_id:int,reason:string}> y vacía la lista */
    public function takeKeptPlayers(): array
    {
        $out = $this->keptPlayers;
        $this->keptPlayers = [];
        return $out;
    }

    /**
     * Quita a un alumno de una sesión solo si su fila no es histórico (ver
     * playerRemovalBlocker); si lo es, hay que marcar su ausencia. Tampoco
     * quita al último alumno (una clase no queda sin alumnos), salvo que se
     * esté sustituyendo por otro (`$replacing`, desde syncPlayers).
     *
     * @return array{success:bool,error?:string}
     */
    public function removePlayer(int $sessionId, int $userId, bool $replacing = false): array
    {
        $row = $this->playerModel
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->first();
        if (!$row) {
            return ['success' => true];
        }
        $session = $this->sessionModel->find($sessionId) ?? [];
        $blocker = self::playerRemovalBlocker($session, $row, date('Y-m-d'));
        if ($blocker === null && !$replacing && (int) $this->db->table('class_session_players')
                ->where('session_id', $sessionId)->where('user_id !=', $userId)->countAllResults() === 0) {
            $blocker = 'Es el único alumno de la clase y una clase no puede quedar sin alumnos: añade otro antes, o cancela o elimina la clase.';
        }
        if ($blocker !== null) {
            AuditService::record('class_session_player', (int) $row['id'], AuditService::BLOCKED, null, null, $blocker);
            return ['success' => false, 'error' => $blocker];
        }
        AuditService::record('class_session_player', (int) $row['id'], AuditService::DELETE, $row, null, 'Alumno quitado de una sesión futura sin histórico');

        $this->db->transBegin();
        try {
            if ($row) {
                $this->doRefund($row);
            }
            $this->db->table('class_session_players')
                ->where('session_id', $sessionId)
                ->where('user_id', $userId)
                ->delete();
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        if ($session && ($actor = $this->actorId()) > 0) {
            $this->notices()->playersChanged($session, [], [$userId], $actor);
        }
        return ['success' => true];
    }

    public function getPlayersForSession(int $sessionId): array
    {
        return $this->db->table('class_session_players csp')
            ->select('csp.*, u.name, u.email, coach.name AS coach_name')
            ->join('users u', 'u.id = csp.user_id')
            ->join('users coach', 'coach.id = csp.coach_id', 'left')
            ->where('csp.session_id', $sessionId)
            ->orderBy('u.name')
            ->get()->getResultArray();
    }

    // ────────────────────────────────────────────────────────────────
    //  Aviso de ausencia del alumno
    // ────────────────────────────────────────────────────────────────

    /**
     * El alumno indica que no puede asistir, opcionalmente con un motivo.
     * Se advierte si se notifica con menos de 24 h de antelación al inicio de
     * la clase, pero igualmente se registra el aviso (el rechazo de guardar es opcional
     * según la regla de negocio; aquí dejamos pasar con advertencia).
     */
    public function notifyAbsence(int $userId, int $sessionId, string $note): array
    {
        $player = $this->playerModel
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->first();

        if (!$player) {
            return ['success' => false, 'error' => 'No estás asignado a esta sesión.'];
        }

        $session = $this->sessionModel->find($sessionId);
        if (!$session) {
            return ['success' => false, 'error' => 'Sesión no encontrada.'];
        }

        if ($session['status'] !== 'scheduled') {
            return ['success' => false, 'error' => 'No se puede notificar ausencia en una sesión que no está programada.'];
        }

        $hours      = self::ABSENCE_NOTICE_HOURS;
        $lateNotice = self::isLateAbsenceNotice($session, null, $hours);

        // Reenviar el formulario (doble clic, pestaña vieja) no debe volver a
        // avisar al equipo. Solo es "nuevo" el primer aviso, o el que añade
        // un motivo a uno anterior enviado sin él.
        $firstNotice = empty($player['student_noted_at'])
            || (empty($player['student_note']) && trim($note) !== '');

        // La hora del aviso es la del PRIMER envío: reenviar para añadir el
        // motivo no debe convertir un aviso a tiempo en tardío.
        $update = ['student_note' => $note ?: ($player['student_note'] ?? null)];
        if (empty($player['student_noted_at'])) {
            $update['student_noted_at'] = date('Y-m-d H:i:s');
        }
        $this->playerModel->update($player['id'], $update);
        $player = array_merge($player, $update);

        if ($firstNotice) {
            $this->notifyAbsenceToStaff($session, $player, $userId, $note, $lateNotice, $hours);
        }

        return [
            'success'    => true,
            'lateNotice' => $lateNotice,
            'deducted'   => false,
            'hours'      => $hours,
        ];
    }

    /** Máx. de caracteres del mensaje del alumno a su entrenador/administración. */
    public const STUDENT_MESSAGE_MAX = 500;

    /**
     * Mensaje libre del alumno sobre una clase (llegaré tarde, vengo con
     * molestias, una duda…). Lo ven el entrenador de la clase y los admin, en
     * la ficha de la sesión y por notificación. No cambia la asistencia.
     */
    public function sendStudentMessage(int $userId, int $sessionId, string $message): array
    {
        $message = trim(preg_replace('/\s+/u', ' ', $message) ?? '');
        if ($message === '') {
            return ['success' => false, 'error' => 'Escribe un mensaje antes de enviarlo.'];
        }
        if (mb_strlen($message) > self::STUDENT_MESSAGE_MAX) {
            return ['success' => false, 'error' => 'El mensaje es demasiado largo (máx. ' . self::STUDENT_MESSAGE_MAX . ' caracteres).'];
        }

        $player = $this->playerModel->where('session_id', $sessionId)->where('user_id', $userId)->first();
        if (!$player) {
            return ['success' => false, 'error' => 'No estás asignado a esta sesión.'];
        }
        $session = $this->sessionModel->find($sessionId);
        if (!$session || $session['status'] !== 'scheduled') {
            return ['success' => false, 'error' => 'Solo puedes escribir sobre una clase programada.'];
        }

        // Antirrebote: el mismo texto dos veces seguidas es un doble envío.
        if (($player['student_message'] ?? null) === $message) {
            return ['success' => true, 'duplicate' => true];
        }

        $this->playerModel->update($player['id'], [
            'student_message'    => $message,
            'student_message_at' => date('Y-m-d H:i:s'),
        ]);

        try {
            $student = (new UserModel())->select('name')->find($userId);
            $date    = date('d/m/Y', strtotime($session['session_date']));
            $this->notifyClassStaff($session, $player, $userId, [
                'title' => '💬 Mensaje de ' . ($student['name'] ?? 'un alumno') . ' sobre su clase',
                'body'  => sprintf('%s escribe sobre la clase "%s" del %s: "%s"', $student['name'] ?? 'Un alumno', $session['title'], $date, $message),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'sendStudentMessage: notificación falló: ' . $e->getMessage());
        }

        return ['success' => true];
    }

    /**
     * Título y cuerpo de la notificación que recibe el equipo cuando un
     * alumno avisa de que no puede asistir. Puro (sin BD) para poder testearlo.
     *
     * @return array{title: string, body: string}
     */
    public static function buildAbsenceNotification(array $session, string $studentName, string $note, bool $late, ?int $hours = null, bool $deducted = false): array
    {
        $date  = date('d/m/Y', strtotime($session['session_date']));
        $start = self::normalizeTime($session['start_time'] ?? null) ?? '';

        $body = sprintf(
            '%s avisa de que no podrá asistir a la clase "%s" del %s%s.',
            $studentName,
            $session['title'],
            $date,
            $start !== '' ? ' a las ' . $start : ''
        );

        $note = trim($note);
        $body .= $note !== '' ? ' Motivo: "' . $note . '".' : ' No ha indicado motivo.';

        if ($late) {
            $body .= sprintf(' Aviso tardío: se ha enviado con menos de %d horas de antelación.', $hours ?? self::ABSENCE_NOTICE_HOURS);
            if ($deducted) {
                $body .= ' Se le ha descontado una sesión del bono; puedes devolverla al pasar lista si decides lo contrario.';
            }
        }

        return [
            'title' => '🚫 Aviso de ausencia: ' . $studentName,
            'body'  => $body,
        ];
    }

    /**
     * Notifica el aviso de ausencia a: los entrenadores de la clase (los de
     * la sesión y el asignado al alumno) y todos los admin/superadmin activos.
     * Un fallo al notificar nunca debe impedir que el aviso quede registrado.
     */
    private function notifyAbsenceToStaff(array $session, array $player, int $studentId, string $note, bool $late, int $hours = self::ABSENCE_NOTICE_HOURS, bool $deducted = false): void
    {
        try {
            $student = (new UserModel())->select('name')->find($studentId);
            $msg     = self::buildAbsenceNotification($session, $student['name'] ?? 'Un alumno', $note, $late, $hours, $deducted);
            $this->notifyClassStaff($session, $player, $studentId, $msg);
        } catch (\Throwable $e) {
            log_message('error', 'notifyAbsenceToStaff falló: ' . $e->getMessage());
        }
    }

    /**
     * Notificación de un alumno a quien lleva su clase: entrenadores de la
     * sesión, el asignado al alumno y todos los admin/superadmin activos.
     *
     * @param array{title:string, body:string} $msg
     */
    private function notifyClassStaff(array $session, array $player, int $studentId, array $msg): void
    {
        $recipients = array_map(
            fn($c) => (int) $c['user_id'],
            $this->getCoachesForSession((int) $session['id'])
        );
        if (!empty($player['coach_id'])) {
            $recipients[] = (int) $player['coach_id'];
        }

        $admins = (new UserModel())
            ->select('id')
            ->whereIn('role', ['admin', 'superadmin'])
            ->where('status', 'active')
            ->findAll();
        foreach ($admins as $a) {
            $recipients[] = (int) $a['id'];
        }

        $recipients = array_values(array_unique(array_filter(
            $recipients,
            fn($r) => $r > 0 && $r !== $studentId
        )));
        if (empty($recipients)) {
            return;
        }

        (new NotificationModel())->createWithRecipients([
            'sender_id'   => $studentId,
            'type'        => 'individual',
            'title'       => $msg['title'],
            'body'        => $msg['body'],
            'created_at'  => date('Y-m-d H:i:s'),
            'source_type' => NotificationModel::SOURCE_CLASS,
            'source_id'   => (int) $session['id'],
        ], $recipients);
    }

    // ────────────────────────────────────────────────────────────────
    //  Observaciones
    // ────────────────────────────────────────────────────────────────

    public function saveObservations(int $sessionId, array $data): bool
    {
        // Observaciones globales
        $update = [];
        if (array_key_exists('pre_notes', $data))  $update['pre_notes']  = $data['pre_notes']  ?: null;
        if (array_key_exists('post_notes', $data)) $update['post_notes'] = $data['post_notes'] ?: null;
        if (!empty($update)) $this->sessionModel->update($sessionId, $update);

        // Observaciones por jugador
        foreach ((array)($data['player_obs'] ?? []) as $userId => $obs) {
            $player = $this->playerModel
                ->where('session_id', $sessionId)
                ->where('user_id', (int)$userId)
                ->first();

            if ($player) {
                $pu = [];
                if (array_key_exists('pre', $obs))  $pu['pre_obs']  = $obs['pre']  ?: null;
                if (array_key_exists('post', $obs)) $pu['post_obs'] = $obs['post'] ?: null;
                if (!empty($pu)) $this->playerModel->update($player['id'], $pu);
            }
        }

        return true;
    }

    // ────────────────────────────────────────────────────────────────
    //  Adjuntos de observaciones (fotos/vídeos/documentos)
    // ────────────────────────────────────────────────────────────────

    /**
     * Registra un adjunto ya subido a disco (ver ClasesController::handleFileUpload).
     * $playerUserId: si viene, se resuelve la fila de class_session_players
     * de ese alumno en esta sesión y el adjunto queda ligado a su observación
     * individual; si es null, queda como adjunto general de la sesión.
     */
    public function addAttachment(int $sessionId, ?int $playerUserId, int $uploadedBy, array $fileData): array
    {
        $playerId = null;
        if ($playerUserId !== null) {
            $player = $this->playerModel
                ->where('session_id', $sessionId)
                ->where('user_id', $playerUserId)
                ->first();
            if (!$player) {
                return ['success' => false, 'error' => 'El jugador no está asignado a esta sesión.'];
            }
            $playerId = (int) $player['id'];
        }

        $id = $this->attachmentModel->addAttachment($sessionId, $playerId, $uploadedBy, $fileData);

        return ['success' => $id > 0, 'id' => $id];
    }

    public function getAttachment(int $attachmentId): ?array
    {
        return $this->attachmentModel->find($attachmentId);
    }

    /**
     * Todos los adjuntos individuales de un alumno a lo largo de sus
     * sesiones, para mostrarlos en su ficha de jugador.
     */
    public function getAttachmentsForUser(int $userId): array
    {
        return $this->attachmentModel->getForUserAcrossSessions($userId);
    }

    public function deleteAttachment(int $attachmentId): bool
    {
        $attach = $this->attachmentModel->find($attachmentId);
        if (!$attach) {
            return false;
        }

        helper('upload');
        $fullPath = upload_resolve_stored($attach['file_path']);
        if ($fullPath !== null && is_file($fullPath)) {
            @unlink($fullPath);
        }

        return (bool) $this->attachmentModel->delete($attachmentId);
    }

    // ────────────────────────────────────────────────────────────────
    //  Control de asistencia (admin/coach marca presente/ausente)
    // ────────────────────────────────────────────────────────────────

    /**
     * Guarda asistencia y motivo de ausencia por jugador.
     * $attendanceMap: [userId => status]
     * $absenceReasons: [userId => reason]  (valor predefinido)
     * $absenceNotes: [userId => notes]     (texto libre adicional)
     *
     * Concilia el bono: si una fila tenía un bono descontado y el nuevo
     * estado ya no consume bono (absent / declined / pending), se devuelve
     * automáticamente. El descuento en sí sigue siendo manual.
     *
     * @return int  nº de bonos devueltos automáticamente por el cambio de estado
     */
    /** Sesiones descontadas automáticamente en el último updateAttendance() (Finanzas 2.0). */
    public int $lastAutoDeducted = 0;

    public function updateAttendance(int $sessionId, array $attendanceMap, array $absenceReasons = [], array $absenceNotes = []): int
    {
        $refunded = 0;
        $this->lastAutoDeducted = 0;
        [$autoOn, $hours] = $this->autoDeductSettings();
        $session = $this->sessionModel->find($sessionId) ?? [];
        $autoCandidates = [];

        // Todo el guardado de la lista es atómico: si falla a media lista, no
        // deja unos alumnos con la asistencia nueva y otros con la vieja.
        $this->db->transBegin();
        try {
            foreach ($attendanceMap as $userId => $status) {
                if (!in_array($status, self::ATTENDANCE_VALUES, true)) continue;

                $player = $this->playerModel
                    ->where('session_id', $sessionId)
                    ->where('user_id', (int)$userId)
                    ->first();

                if (!$player) continue;

                $update = ['attendance' => $status];
                if (self::attendanceIsAbsence($status)) {
                    // absent y unjustified admiten razón/nota (la vista deja
                    // editarlas en ambos; antes solo se guardaban para 'absent').
                    $update['absence_reason'] = ($absenceReasons[$userId] ?? '') ?: null;
                    $update['absence_notes']  = ($absenceNotes[$userId] ?? '') ?: null;
                } else {
                    $update['absence_reason'] = null;
                    $update['absence_notes']  = null;
                }
                $this->playerModel->update($player['id'], $update);

                // Finanzas 2.0: el aviso tardío también consume (si no, se devolvería solo al guardar).
                $newRow = array_merge($player, $update);
                if (!empty($player['bono_deducted_at'])
                    && !self::rowConsumesBono($newRow, $session, $hours)
                    && $this->doRefund($player)['refunded']) {
                    $refunded++;
                }
                if ($autoOn && empty($player['bono_deducted_at'])
                    && ($reason = self::autoDeductReason($newRow, $session, $hours)) !== null) {
                    $autoCandidates[] = [$newRow, $reason];
                }
            }
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        // Descuentos automáticos DESPUÉS de guardar la lista: cada uno es atómico
        // por sí mismo y un fallo (p. ej. sin saldo) no deshace la asistencia.
        foreach ($autoCandidates as [$row, $reason]) {
            if ($this->autoDeduct($sessionId, $row, $reason)) {
                $this->lastAutoDeducted++;
            }
        }

        return $refunded;
    }

    // ────────────────────────────────────────────────────────────────
    //  Estadísticas
    // ────────────────────────────────────────────────────────────────

    public function getStats(int $userId, string $role): array
    {
        $isPlayer  = in_array($role, ['alumno', 'player']);
        $weekStart = date('Y-m-d', strtotime('monday this week'));
        $weekEnd   = date('Y-m-d', strtotime('sunday this week'));
        $mStart    = date('Y-m-01');
        $mEnd      = date('Y-m-t');

        $isStaff = $role === 'staff';

        if ($isPlayer) {
            $weekCount = (int)$this->db->table('class_sessions cs')
                ->join('class_session_players csp', 'csp.session_id = cs.id')
                ->where('csp.user_id', $userId)
                ->where('cs.session_date >=', $weekStart)
                ->where('cs.session_date <=', $weekEnd)
                ->countAllResults();

            $monthCount = (int)$this->db->table('class_sessions cs')
                ->join('class_session_players csp', 'csp.session_id = cs.id')
                ->where('csp.user_id', $userId)
                ->where('cs.session_date >=', $mStart)
                ->where('cs.session_date <=', $mEnd)
                ->countAllResults();
        } elseif ($isStaff) {
            // Staff: solo sesiones donde está asignado como responsable
            $weekCount = (int)$this->db->table('class_sessions cs')
                ->join('class_session_coaches csc', 'csc.session_id = cs.id')
                ->where('csc.user_id', $userId)
                ->where('cs.session_date >=', $weekStart)
                ->where('cs.session_date <=', $weekEnd)
                ->where('cs.status !=', 'cancelled')
                ->countAllResults();

            $monthCount = (int)$this->db->table('class_sessions cs')
                ->join('class_session_coaches csc', 'csc.session_id = cs.id')
                ->where('csc.user_id', $userId)
                ->where('cs.session_date >=', $mStart)
                ->where('cs.session_date <=', $mEnd)
                ->where('cs.status !=', 'cancelled')
                ->countAllResults();
        } else {
            $weekCount = (int)$this->db->table('class_sessions')
                ->where('session_date >=', $weekStart)
                ->where('session_date <=', $weekEnd)
                ->where('status !=', 'cancelled')
                ->countAllResults();

            $monthCount = (int)$this->db->table('class_sessions')
                ->where('session_date >=', $mStart)
                ->where('session_date <=', $mEnd)
                ->where('status !=', 'cancelled')
                ->countAllResults();
        }

        // Jugadores únicos activos este mes (staff: solo de sus sesiones)
        $playersQuery = $this->db->table('class_session_players csp')
            ->select('csp.user_id')
            ->join('class_sessions cs', 'cs.id = csp.session_id')
            ->where('cs.session_date >=', $mStart)
            ->where('cs.session_date <=', $mEnd)
            ->where('cs.status !=', 'cancelled');
        if ($isStaff) {
            $playersQuery->join('class_session_coaches csc', 'csc.session_id = cs.id')
                         ->where('csc.user_id', $userId);
        }
        $activePlayers = (int)$playersQuery->groupBy('csp.user_id')->countAllResults();

        // Asistencia media últimas 4 semanas (staff: solo sus sesiones)
        $since = date('Y-m-d', strtotime('-4 weeks'));
        $presentQuery = $this->db->table('class_session_players csp')
            ->join('class_sessions cs', 'cs.id = csp.session_id')
            ->where('cs.status', 'completed')
            ->where('cs.session_date >=', $since)
            ->where('csp.attendance', 'present');
        $totalQuery = $this->db->table('class_session_players csp')
            ->join('class_sessions cs', 'cs.id = csp.session_id')
            ->where('cs.status', 'completed')
            ->where('cs.session_date >=', $since);
        if ($isStaff) {
            $presentQuery->join('class_session_coaches csc', 'csc.session_id = cs.id')
                         ->where('csc.user_id', $userId);
            $totalQuery->join('class_session_coaches csc', 'csc.session_id = cs.id')
                       ->where('csc.user_id', $userId);
        }
        $present = (int)$presentQuery->countAllResults();
        $total   = (int)$totalQuery->countAllResults();

        $avgAttendance = ($total > 0) ? round(($present / $total) * 100) : null;

        return [
            'this_week'      => $weekCount,
            'this_month'     => $monthCount,
            'active_players' => $activePlayers,
            'avg_attendance' => $avgAttendance,
        ];
    }

    // ────────────────────────────────────────────────────────────────
    //  Opciones para selectores
    // ────────────────────────────────────────────────────────────────

    public function getCoachOptions(): array
    {
        return $this->db->table('users')
            ->select('id, name, email, role')
            ->whereIn('role', self::RESPONSABLE_TECNICO_ROLES)
            ->where('status', 'active')
            ->orderBy('name')
            ->get()->getResultArray();
    }

    public function getPlayerOptions(): array
    {
        return $this->db->table('users')
            ->select('id, name, email')
            ->whereIn('role', ['alumno', 'player'])
            ->where('status', 'active')
            ->orderBy('name')
            ->get()->getResultArray();
    }

    public function getStaffOptions(): array
    {
        return $this->db->table('users')
            ->select('id, name, email, role')
            ->whereIn('role', self::RESPONSABLE_STAFF_ROLES)
            ->where('status', 'active')
            ->orderBy('name')
            ->get()->getResultArray();
    }

    public function getLocationOptions(): array
    {
        return $this->db->table('locations')
            ->select('id, name, type, address')
            ->where('active', 1)
            ->orderBy('name')
            ->get()->getResultArray();
    }

    public function getAllOptions(): array
    {
        return [
            'coaches'   => $this->getCoachOptions(),
            'staff'     => $this->getStaffOptions(),
            'players'   => $this->getPlayerOptions(),
            'locations' => $this->getLocationOptions(),
        ];
    }

    // ────────────────────────────────────────────────────────────────
    //  Helpers internos
    // ────────────────────────────────────────────────────────────────

    private function syncCoaches(int $sessionId, array $userIds): void
    {
        $this->db->table('class_session_coaches')->where('session_id', $sessionId)->delete();

        // Max 1 coach per session — take only the first valid ID
        $filtered = array_values(array_unique(array_filter(array_map('intval', (array)$userIds))));
        if (empty($filtered)) return;

        $uid = $filtered[0];
        $this->db->table('class_session_coaches')->insert([
            'session_id' => $sessionId,
            'user_id'    => $uid,
        ]);
        if ($this->db->affectedRows() === 0) {
            log_message('error', 'syncCoaches: insert failed for session=' . $sessionId . ' user=' . $uid . ' | ' . $this->db->error()['message']);
        }
    }

    public function checkLocationConflict(int $locationId, string $date, string $startTime, string $endTime, ?int $excludeSessionId = null): array
    {
        $builder = $this->db->table('class_sessions cs')
            ->select('cs.id, cs.title, cs.start_time, cs.end_time')
            ->where('cs.location_id', $locationId)
            ->where('cs.session_date', $date)
            ->where('cs.status !=', 'cancelled')
            ->where('cs.start_time <', $endTime)
            ->where('cs.end_time >', $startTime);

        if ($excludeSessionId) {
            $builder->where('cs.id !=', $excludeSessionId);
        }

        return $builder->get()->getResultArray();
    }

    /**
     * Sincroniza la lista de alumnos de una sesión SIN destruir el trabajo ya
     * hecho: conserva asistencia, observaciones y descuentos de bono de los
     * alumnos que siguen; solo inserta los nuevos y elimina los que se quitan
     * (devolviéndoles el bono si se les había descontado).
     */
    private function syncPlayers(int $sessionId, array $userIds, array $coachMap, bool $mark = true): void
    {
        $inserted = [];
        $wanted = array_values(array_unique(array_filter(array_map('intval', (array)$userIds))));

        $existing = $this->db->table('class_session_players')
            ->select('id, user_id')
            ->where('session_id', $sessionId)
            ->get()->getResultArray();

        $existingByUser = [];
        foreach ($existing as $r) {
            $existingByUser[(int)$r['user_id']] = (int)$r['id'];
        }

        // Quitar los que ya no están (v1.33.0: solo si su fila no es histórico;
        // si lo es, se queda y se avisa con takeKeptPlayers()).
        foreach ($existingByUser as $uid => $rowId) {
            if (!in_array($uid, $wanted, true)) {
                $r = $this->removePlayer($sessionId, $uid, $wanted !== []);
                if (!$r['success']) {
                    $this->keptPlayers[] = ['session_id' => $sessionId, 'user_id' => $uid, 'reason' => $r['error']];
                }
            }
        }

        $now = date('Y-m-d H:i:s');
        foreach ($wanted as $uid) {
            $coachId = isset($coachMap[$uid]) ? ((int)$coachMap[$uid] ?: null) : null;

            if (isset($existingByUser[$uid])) {
                // Ya estaba: solo se toca el responsable si el formulario lo envía. El formulario ya no
                // lo pide por alumno, y NO enviarlo no debe borrar lo que ya estaba asignado.
                if (isset($coachMap[$uid])) {
                    $this->db->table('class_session_players')
                        ->where('id', $existingByUser[$uid])
                        ->update(['coach_id' => $coachId, 'updated_at' => $now]);
                }
                continue;
            }

            $this->db->table('class_session_players')->insert([
                'id'         => $this->nextPlayerRowId(),
                'session_id' => $sessionId,
                'user_id'    => $uid,
                'coach_id'   => $coachId,
                'attendance' => 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($this->db->affectedRows() === 0) {
                log_message('error', 'syncPlayers: insert failed for session=' . $sessionId . ' user=' . $uid . ' | ' . $this->db->error()['message']);
            } else {
                $inserted[] = $uid;
            }
        }

        // TICKET-013: marca de cobertura de los alumnos recién añadidos (las
        // series ya la marcan ellas con su plan, por eso createRecurring pasa false).
        if ($mark && $inserted) {
            $this->markCoverage($sessionId, $inserted);
        }
    }

    /**
     * Marca `bono_coverage` de unos alumnos en una sesión concreta según su
     * saldo. Solo informativa: nunca bloquea ni falla la operación.
     *
     * @return array<int,string> estado por alumno (covered|at_risk|uncovered)
     */
    private function markCoverage(int $sessionId, array $userIds): array
    {
        $out = [];
        try {
            $s = $this->sessionModel->find($sessionId);
            if (!$s || ($s['status'] ?? '') !== 'scheduled') {
                return $out;
            }
            $cov = (new BonoCoverageService($this->db))->analyze($userIds, [$s['session_date']], [$sessionId]);
            foreach ($cov as $pid => $c) {
                $status = $c['allocation'][$s['session_date']]['status'] ?? BonoCoverageService::UNCOVERED;
                $this->db->table('class_session_players')
                    ->where('session_id', $sessionId)->where('user_id', $pid)
                    ->update(['bono_coverage' => $status]);
                $out[(int) $pid] = $status;
            }
        } catch (\Throwable $e) {
            log_message('error', 'markCoverage falló (sesión ' . $sessionId . '): ' . $e->getMessage());
        }
        return $out;
    }

    private function nextPlayerRowId(): int
    {
        $row = $this->db->query('SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM class_session_players')->getRowArray();
        return (int)($row['next_id'] ?? 1);
    }

    // ────────────────────────────────────────────────────────────────
    //  Nivel de alerta del calendario (azul / verde / naranja)
    //  Solo ASISTENCIA y estado de la clase. Los bonos se ven en la ficha de
    //  la clase y en la página de bonos, no aquí.
    // ────────────────────────────────────────────────────────────────

    public const ALERT_PENDING   = 'pending';
    public const ALERT_OK        = 'ok';
    public const ALERT_WARN      = 'warn';
    public const ALERT_CANCELLED = 'cancelled';

    public const ALERT_COLORS = [
        self::ALERT_PENDING   => '#3b82f6',
        self::ALERT_OK        => '#10b981',
        self::ALERT_WARN      => '#f59e0b',
        self::ALERT_CANCELLED => '#ef4444',
    ];

    /**
     * Calcula el nivel de alerta de una sesión (lógica pura, sin BD).
     *  - Naranja (aviso): el alumno avisó de que no asistirá, hay una ausencia
     *    registrada (justificada o no), la clase no tiene entrenador o está en
     *    un día/hora cerrado (festivo) y aún no se ha pasado lista.
     *  - Verde: lista pasada.
     *  - Azul: clase asignada y sin pasar lista (aunque ya haya terminado).
     *
     * @param array{status:string,date?:string,end_time?:?string,has_coach:bool,
     *              list_taken:bool,attendances?:string[],absence_notice?:bool,
     *              closed?:?string} $in
     * @return array{level:string,reason:string}
     */
    public static function alertLevel(array $in): array
    {
        $status = $in['status'] ?? '';

        // Cancelada: se queda en el calendario, en rojo. Nada más importa (no se imparte).
        if ($status === 'cancelled') {
            return ['level' => self::ALERT_CANCELLED, 'reason' => 'Clase cancelada'];
        }

        $listTaken = !empty($in['list_taken']) || $status === 'completed';
        $warn      = [];

        // Horario cerrado: si la clase ya se dio (lista pasada), no queda nada que decidir.
        if (!empty($in['closed']) && !$listTaken) {
            $warn[] = (string) $in['closed'];
        }

        // Aviso del alumno (formulario) o estado "Avisó ausencia" marcado por el
        // equipo: ambos cuentan igual, también antes de pasar lista.
        if (!empty($in['absence_notice']) || in_array('declined', $in['attendances'] ?? [], true)) {
            $warn[] = 'Un alumno ha avisado de que no asistirá';
        }
        // Las ausencias registradas solo cuentan una vez pasada la lista.
        if ($listTaken) {
            $attendances = $in['attendances'] ?? [];
            if (in_array('unjustified', $attendances, true)) {
                $warn[] = 'Ausencia no justificada de algún alumno';
            } elseif (in_array('absent', $attendances, true)) {
                $warn[] = 'Ausencia justificada de algún alumno';
            }
        }
        if (empty($in['has_coach'])) {
            $warn[] = 'Sin entrenador asignado';
        }

        if ($warn) {
            return ['level' => self::ALERT_WARN, 'reason' => implode('. ', $warn)];
        }
        if ($listTaken) {
            return ['level' => self::ALERT_OK, 'reason' => 'Lista pasada'];
        }
        return ['level' => self::ALERT_PENDING, 'reason' => 'Clase asignada, sin pasar lista'];
    }

    /**
     * Asistencia y avisos de ausencia por sesión para el calendario (1 consulta para todo el mes).
     *
     * @param int[] $ids
     * @return array<int,array{attendances?:string[],absence_notice?:bool}>
     */
    private function loadAlertData(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }
        $out  = [];
        $rows = $this->db->table('class_session_players')
            ->select('session_id, attendance, student_noted_at')
            ->whereIn('session_id', $ids)
            ->groupStart()
                ->where('attendance IS NOT NULL', null, false)
                ->orWhere('student_noted_at IS NOT NULL', null, false)
            ->groupEnd()
            ->get()->getResultArray();
        foreach ($rows as $r) {
            $sid = (int) $r['session_id'];
            if ($r['attendance'] !== null) {
                $out[$sid]['attendances'][] = $r['attendance'];
            }
            if (!empty($r['student_noted_at'])) {
                $out[$sid]['absence_notice'] = true;
            }
        }
        return $out;
    }

    private function statusColor(string $status): string
    {
        return [
            'scheduled' => '#3b82f6',
            'completed' => '#10b981',
            'cancelled' => self::ALERT_COLORS[self::ALERT_CANCELLED],
        ][$status] ?? '#3b82f6';
    }
}
