<?php

namespace App\Services;

/**
 * Días y horarios CERRADOS de la academia (festivos, vacaciones…). Valen para toda la academia.
 *
 * Un cierre NO bloquea ni cancela nada: es un aviso. Las clases programadas que caigan en un
 * tramo cerrado se marcan en naranja en el calendario (equipo) y al crear o mover una clase a un
 * tramo cerrado se avisa, pero se puede continuar.
 *
 * Fila de `closed_periods`: start_time/end_time NULL = todo el día; end_time '00:00' = medianoche.
 * Reabrir no borra (reopened_at). Sin la tabla (BD sin migrar) todo se comporta como «sin cierres».
 */
class ClosureService
{
    /** Corte entre «Mañana» y «Tarde». */
    public const AFTERNOON_START = '14:00';
    public const MODES = ['day', 'morning', 'afternoon', 'custom'];
    /** Máximo de días que se pueden cerrar de una vez. */
    public const MAX_DATES = 62;

    private $db;
    private ?bool $tableOk = null;

    public function __construct($db = null)
    {
        $this->db = $db;
    }

    private function db()
    {
        return $this->db ??= \Config\Database::connect();
    }

    // ───────────────────────── Puras (testeables sin BD) ─────────────────────────

    /** Minutos [inicio, fin) de un tramo. Sin horas = día entero. Fin '00:00' = medianoche. */
    public static function interval(?string $start, ?string $end): array
    {
        $s = ClasesService::normalizeTime($start);
        $e = ClasesService::normalizeTime($end);
        $min = static fn(string $t): int => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);

        $from = $s === null ? 0 : $min($s);
        $to   = $e === null || $e === '00:00' ? 1440 : $min($e);
        return [$from, $to];
    }

    /** Minutos de una CLASE: sin hora de fin (o incoherente) dura una hora. Sin hora de inicio, null. */
    public static function classInterval(?string $start, ?string $end): ?array
    {
        $s = ClasesService::normalizeTime($start);
        if ($s === null) {
            return null;
        }
        [$from, $to] = self::interval($s, $end);
        if (ClasesService::normalizeTime($end) === null || $to <= $from) {
            $to = min(1440, $from + 60);
        }
        return [$from, $to];
    }

    /** ¿La clase (start–end) pisa el cierre? Tocarse por el borde no cuenta. Sin hora = día entero. */
    public static function overlaps(array $closure, ?string $start, ?string $end): bool
    {
        [$cs, $ce] = self::interval($closure['start_time'] ?? null, $closure['end_time'] ?? null);
        [$s, $e]   = self::classInterval($start, $end) ?? [0, 1440];
        return $s < $ce && $cs < $e;
    }

    /** ¿El tramo $outer contiene por completo al tramo $inner? */
    public static function covers(array $outer, array $inner): bool
    {
        [$os, $oe] = self::interval($outer['start_time'] ?? null, $outer['end_time'] ?? null);
        [$is, $ie] = self::interval($inner['start_time'] ?? null, $inner['end_time'] ?? null);
        return $os <= $is && $oe >= $ie;
    }

    /** «todo el día», «desde las 14:00», «hasta las 14:00» o «10:00–12:00». */
    public static function rangeLabel(?string $start, ?string $end): string
    {
        [$s, $e] = self::interval($start, $end);
        if ($s === 0 && $e === 1440) {
            return 'todo el día';
        }
        $fmt = static fn(int $m): string => sprintf('%02d:%02d', intdiv($m, 60) % 24, $m % 60);
        if ($e === 1440) {
            return 'desde las ' . $fmt($s);
        }
        if ($s === 0) {
            return 'hasta las ' . $fmt($e);
        }
        return $fmt($s) . '–' . $fmt($e);
    }

    /**
     * Horas que corresponden a lo elegido en pantalla.
     *
     * @return array{start:?string,end:?string,error:?string}
     */
    public static function timesForMode(string $mode, ?string $from = null, ?string $to = null): array
    {
        $out = static fn(?string $s, ?string $e, ?string $err = null) => ['start' => $s, 'end' => $e, 'error' => $err];

        switch ($mode) {
            case 'day':
                return $out(null, null);
            case 'morning':
                return $out('00:00', self::AFTERNOON_START);
            case 'afternoon':
                return $out(self::AFTERNOON_START, '00:00');
            case 'custom':
                $s = ClasesService::normalizeTime($from);
                $e = ClasesService::normalizeTime($to);
                if ($s === null || $e === null) {
                    return $out(null, null, 'Indica desde qué hora y hasta qué hora se cierra.');
                }
                if ($e !== '00:00' && $e <= $s) {
                    return $out(null, null, 'La hora «hasta» tiene que ser posterior a la hora «desde».');
                }
                return $s === '00:00' && $e === '00:00' ? $out(null, null) : $out($s, $e);
        }
        return $out(null, null, 'Elige qué quieres cerrar.');
    }

    /**
     * Limpia las fechas elegidas: válidas, sin repetir, ordenadas y no pasadas.
     *
     * @return array{dates:string[],error:?string}
     */
    public static function parseDates(array $raw, string $today): array
    {
        $dates = [];
        foreach ($raw as $d) {
            $d = is_string($d) ? trim($d) : '';
            if ($d === '') {
                continue;
            }
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
            if (!$dt || $dt->format('Y-m-d') !== $d) {
                return ['dates' => [], 'error' => 'Hay una fecha no válida.'];
            }
            if ($d < $today) {
                return ['dates' => [], 'error' => 'No se pueden cerrar días que ya han pasado.'];
            }
            $dates[$d] = true;
        }
        $dates = array_keys($dates);
        sort($dates);
        if (!$dates) {
            return ['dates' => [], 'error' => 'Elige al menos un día en el calendario.'];
        }
        if (count($dates) > self::MAX_DATES) {
            return ['dates' => [], 'error' => 'Como máximo ' . self::MAX_DATES . ' días de una vez.'];
        }
        return ['dates' => $dates, 'error' => null];
    }

    /**
     * Cierres que pisa una clase.
     *
     * @param array<string,array<int,array>> $byDate cierres agrupados por fecha
     */
    public static function conflictsFor(array $byDate, string $date, ?string $start, ?string $end): array
    {
        return array_values(array_filter(
            $byDate[$date] ?? [],
            static fn(array $c) => self::overlaps($c, $start, $end)
        ));
    }

    /** Texto corto del aviso de una clase en horario cerrado. */
    public static function warnReason(array $conflicts): ?string
    {
        if (!$conflicts) {
            return null;
        }
        $reasons = array_values(array_unique(array_filter(array_map(
            static fn(array $c) => trim((string) ($c['reason'] ?? '')),
            $conflicts
        ))));
        return 'En horario cerrado' . ($reasons ? ' (' . implode(', ', $reasons) . ')' : '');
    }

    /** Forma que viaja al navegador. */
    public static function present(array $row): array
    {
        $s = ClasesService::normalizeTime($row['start_time'] ?? null);
        $e = ClasesService::normalizeTime($row['end_time'] ?? null);
        [$from, $to] = self::interval($s, $e);
        return [
            'id'     => (int) ($row['id'] ?? 0),
            'date'   => (string) $row['closed_date'],
            'start'  => $s,
            'end'    => $e,
            'full'   => $from === 0 && $to === 1440,
            'label'  => self::rangeLabel($s, $e),
            'reason' => (string) ($row['reason'] ?? ''),
        ];
    }

    // ───────────────────────── Con BD ─────────────────────────

    public function available(): bool
    {
        if ($this->tableOk === null) {
            try {
                $this->tableOk = $this->db()->tableExists('closed_periods');
            } catch (\Throwable $e) {
                $this->tableOk = false;
            }
        }
        return $this->tableOk;
    }

    /** Cierres vigentes entre dos fechas (incluidas), ordenados por día y hora. */
    public function between(string $from, string $to): array
    {
        if (!$this->available()) {
            return [];
        }
        return $this->db()->table('closed_periods')
            ->where('reopened_at', null)
            ->where('closed_date >=', $from)
            ->where('closed_date <=', $to)
            ->orderBy('closed_date', 'ASC')
            ->orderBy('start_time', 'ASC')
            ->get()->getResultArray();
    }

    /** @return array<string,array<int,array>> cierres vigentes agrupados por fecha */
    public function byDate(string $from, string $to): array
    {
        $out = [];
        foreach ($this->between($from, $to) as $r) {
            $out[$r['closed_date']][] = $r;
        }
        return $out;
    }

    /** Cierres vigentes de hoy en adelante (para la lista del panel). */
    public function upcoming(?string $today = null, int $limit = 300): array
    {
        if (!$this->available()) {
            return [];
        }
        return $this->db()->table('closed_periods')
            ->where('reopened_at', null)
            ->where('closed_date >=', $today ?: date('Y-m-d'))
            ->orderBy('closed_date', 'ASC')
            ->orderBy('start_time', 'ASC')
            ->limit($limit)
            ->get()->getResultArray();
    }

    /**
     * Clases programadas (sin pasar lista) que pisan el tramo en alguno de esos días.
     *
     * @param string[] $dates
     */
    public function sessionsInRange(array $dates, ?string $start, ?string $end): array
    {
        if (!$dates) {
            return [];
        }
        $rows = $this->db()->table('class_sessions')
            ->select('id, title, session_date, start_time, end_time')
            ->whereIn('session_date', $dates)
            ->where('status', 'scheduled')
            ->where('lista_pasada_at', null)
            ->orderBy('session_date', 'ASC')
            ->orderBy('start_time', 'ASC')
            ->get()->getResultArray();

        $closure = ['start_time' => $start, 'end_time' => $end];
        return array_values(array_filter(
            $rows,
            static fn(array $r) => self::overlaps($closure, $r['start_time'], $r['end_time'])
        ));
    }

    /**
     * Cierres que pisan alguna de las clases que se quieren crear o mover.
     *
     * @param array<int,array{date:string,start:?string,end:?string}> $slots
     * @return array<int,array{date:string,label:string,reason:string}>
     */
    public function warningsFor(array $slots): array
    {
        if (!$slots || !$this->available()) {
            return [];
        }
        $dates  = array_column($slots, 'date');
        $byDate = $this->byDate(min($dates), max($dates));

        $out = [];
        foreach ($slots as $slot) {
            // Sin hora todavía: cualquier cierre de ese día merece aviso.
            foreach (self::conflictsFor($byDate, $slot['date'], $slot['start'] ?? null, $slot['end'] ?? null) as $c) {
                $out[$slot['date'] . '#' . $c['id']] = [
                    'date'   => $slot['date'],
                    'label'  => self::rangeLabel($c['start_time'], $c['end_time']),
                    'reason' => (string) ($c['reason'] ?? ''),
                ];
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** Cuántas clases futuras de una serie caen en horario cerrado. */
    public function countSeriesInClosedSlots(int $classId, ?string $today = null): int
    {
        if (!$this->available() || $classId <= 0) {
            return 0;
        }
        $rows = $this->db()->table('class_sessions')
            ->select('session_date, start_time, end_time')
            ->where('class_id', $classId)
            ->where('status', 'scheduled')
            ->where('session_date >=', $today ?: date('Y-m-d'))
            ->get()->getResultArray();
        if (!$rows) {
            return 0;
        }
        $dates  = array_column($rows, 'session_date');
        $byDate = $this->byDate(min($dates), max($dates));

        return count(array_filter(
            $rows,
            static fn(array $r) => self::conflictsFor($byDate, $r['session_date'], $r['start_time'], $r['end_time']) !== []
        ));
    }

    /**
     * Cierra el tramo en cada fecha. Un tramo ya cubierto se salta; los tramos que el nuevo
     * cubre por completo quedan sustituidos (reabiertos), así no se acumulan duplicados.
     *
     * @param string[] $dates ya validadas con parseDates()
     * @return array{created:int,skipped:string[]}
     * @throws \DomainException
     */
    public function close(array $dates, ?string $start, ?string $end, ?string $reason, ?int $actorId): array
    {
        if (!$this->available()) {
            throw new \DomainException('Falta aplicar la migración de días cerrados en esta base de datos.');
        }
        $reason = mb_substr(trim((string) $reason), 0, 150) ?: null;
        $new    = ['start_time' => $start, 'end_time' => $end];
        $byDate = $this->byDate(min($dates), max($dates));
        $now    = date('Y-m-d H:i:s');

        $created = 0;
        $skipped = [];

        $this->db()->transStart();
        foreach ($dates as $date) {
            $existing = $byDate[$date] ?? [];
            foreach ($existing as $c) {
                if (self::covers($c, $new)) {
                    $skipped[] = $date;
                    continue 2;
                }
            }
            foreach ($existing as $c) {
                if (self::covers($new, $c)) {
                    $this->db()->table('closed_periods')->where('id', $c['id'])
                        ->update(['reopened_at' => $now, 'reopened_by' => $actorId]);
                }
            }
            $row = [
                'closed_date' => $date,
                'start_time'  => $start,
                'end_time'    => $end,
                'reason'      => $reason,
                'created_by'  => $actorId,
                'created_at'  => $now,
            ];
            $this->db()->table('closed_periods')->insert($row);
            AuditService::record('closed_period', (int) $this->db()->insertID(), AuditService::CREATE, null, $row, $reason, $actorId);
            $created++;
        }
        $this->db()->transComplete();

        if (!$this->db()->transStatus()) {
            throw new \RuntimeException('No se pudo guardar el cierre.');
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    /** Reabre un tramo (no se borra). @throws \DomainException */
    public function reopen(int $id, ?int $actorId): void
    {
        if (!$this->available()) {
            throw new \DomainException('Falta aplicar la migración de días cerrados en esta base de datos.');
        }
        $row = $this->db()->table('closed_periods')->where('id', $id)->get()->getRowArray();
        if (!$row || !empty($row['reopened_at'])) {
            throw new \DomainException('Ese cierre ya no está activo.');
        }
        $this->db()->table('closed_periods')->where('id', $id)
            ->update(['reopened_at' => date('Y-m-d H:i:s'), 'reopened_by' => $actorId]);
        AuditService::record('closed_period', $id, AuditService::RESTORE, $row, null, 'Reabierto', $actorId);
    }
}
