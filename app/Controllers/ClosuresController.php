<?php

namespace App\Controllers;

use App\Services\ClasesService;
use App\Services\ClosureService;

/**
 * Días y horarios cerrados. Consultar: cualquier usuario con sesión. Cerrar y reabrir:
 * admin y superadmin (filtro de ruta).
 */
class ClosuresController extends BaseController
{
    private function service(): ClosureService
    {
        return new ClosureService();
    }

    /** GET /clases/api/cierres?from=Y-m-d&to=Y-m-d — para pintar los calendarios. */
    public function index()
    {
        $from = $this->dateParam('from', date('Y-m-01'));
        $to   = $this->dateParam('to', date('Y-m-t', strtotime($from)));

        return $this->response->setJSON(array_map(
            [ClosureService::class, 'present'],
            $this->service()->between($from, $to)
        ));
    }

    /** GET /clases/api/cierres/proximos — lista del panel de administración. */
    public function upcoming()
    {
        $svc = $this->service();

        return $this->response->setJSON([
            'available' => $svc->available(),
            'items'     => array_map([ClosureService::class, 'present'], $svc->upcoming()),
        ]);
    }

    /** GET /clases/cierres/afectadas — clases que quedarían dentro de lo que se va a cerrar. */
    public function affected()
    {
        $dates = ClosureService::parseDates((array) $this->request->getGet('dates'), date('Y-m-d'));
        $times = ClosureService::timesForMode(
            (string) $this->request->getGet('mode'),
            $this->request->getGet('from'),
            $this->request->getGet('to')
        );
        if ($dates['error'] || $times['error']) {
            return $this->response->setJSON(['sessions' => []]);
        }

        $sessions = $this->service()->sessionsInRange($dates['dates'], $times['start'], $times['end']);

        return $this->response->setJSON([
            'sessions' => array_map(static fn(array $s) => [
                'id'    => (int) $s['id'],
                'title' => $s['title'],
                'date'  => $s['session_date'],
                'start' => substr((string) $s['start_time'], 0, 5),
            ], $sessions),
        ]);
    }

    /**
     * GET /clases/api/cierres/comprobar — ¿las clases que se van a crear o mover caen en cerrado?
     * Mismos campos que el formulario de clase; las fechas de una serie se calculan igual que al crearla.
     */
    public function check()
    {
        $in    = (array) $this->request->getGet();
        $start = ClasesService::normalizeTime($in['start_time'] ?? null);
        $end   = ClasesService::normalizeTime($in['end_time'] ?? null);
        $slots = [];

        if (($in['type'] ?? 'single') === 'recurring') {
            $series = ClasesService::resolveSeriesDates($in);
            if ($series['ok']) {
                if ($series['schedule']) {
                    foreach ($series['schedule'] as $it) {
                        $slots[] = ['date' => $it['date'], 'start' => $it['start'], 'end' => $it['end']];
                    }
                } else {
                    foreach ($series['dates'] as $d) {
                        $slots[] = ['date' => $d, 'start' => $start, 'end' => $end];
                    }
                }
            }
        } else {
            $date = $this->dateParam('session_date', '');
            if ($date !== '') {
                $slots[] = ['date' => $date, 'start' => $start, 'end' => $end];
            }
        }

        return $this->response->setJSON([
            'warnings' => $this->service()->warningsFor(array_slice($slots, 0, 120)),
        ]);
    }

    /** POST /clases/cierres — cierra los días elegidos. */
    public function store()
    {
        return $this->guard('cierres.store', function () {
            $dates = ClosureService::parseDates((array) $this->request->getPost('dates'), date('Y-m-d'));
            if ($dates['error']) {
                throw new \DomainException($dates['error']);
            }
            $times = ClosureService::timesForMode(
                (string) $this->request->getPost('mode'),
                $this->request->getPost('from'),
                $this->request->getPost('to')
            );
            if ($times['error']) {
                throw new \DomainException($times['error']);
            }

            $result = $this->service()->close(
                $dates['dates'],
                $times['start'],
                $times['end'],
                (string) $this->request->getPost('reason'),
                $this->currentUserId()
            );

            return $this->response->setJSON([
                'success' => true,
                'created' => $result['created'],
                'skipped' => $result['skipped'],
                'csrf'    => csrf_hash(),
            ]);
        });
    }

    /** POST /clases/cierres/:id/reabrir */
    public function reopen(int $id)
    {
        return $this->guard('cierres.reopen', function () use ($id) {
            $this->service()->reopen($id, $this->currentUserId());

            return $this->response->setJSON(['success' => true, 'csrf' => csrf_hash()]);
        });
    }

    private function dateParam(string $name, string $default): string
    {
        $v  = (string) $this->request->getGet($name);
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $dt && $dt->format('Y-m-d') === $v ? $v : $default;
    }
}
