<?php

use CodeIgniter\Test\CIUnitTestCase;
use App\Services\ClasesService;
use App\Services\ClosureService;

/**
 * Días y horarios cerrados: reglas puras (sin BD). Un cierre avisa, no bloquea.
 */
final class ClosureServiceTest extends CIUnitTestCase
{
    private function closure(?string $start, ?string $end, string $reason = '', string $date = '2026-12-24'): array
    {
        return ['id' => 1, 'closed_date' => $date, 'start_time' => $start, 'end_time' => $end, 'reason' => $reason];
    }

    public function testFullDayCoversAnyClass(): void
    {
        $day = $this->closure(null, null);
        $this->assertTrue(ClosureService::overlaps($day, '00:00', '01:00'));
        $this->assertTrue(ClosureService::overlaps($day, '18:00:00', '19:00:00'));
        $this->assertTrue(ClosureService::overlaps($day, '23:00', '00:00'));
    }

    public function testAfternoonClosure(): void
    {
        $t = ClosureService::timesForMode('afternoon');
        $c = $this->closure($t['start'], $t['end']);
        $this->assertFalse(ClosureService::overlaps($c, '10:00', '11:00'));
        $this->assertFalse(ClosureService::overlaps($c, '13:00', '14:00'), 'tocarse por el borde no cuenta');
        $this->assertTrue(ClosureService::overlaps($c, '13:30', '14:30'));
        $this->assertTrue(ClosureService::overlaps($c, '22:00', '23:00'));
        $this->assertSame('desde las 14:00', ClosureService::rangeLabel($t['start'], $t['end']));
    }

    public function testMorningClosure(): void
    {
        $t = ClosureService::timesForMode('morning');
        $c = $this->closure($t['start'], $t['end']);
        $this->assertTrue(ClosureService::overlaps($c, '09:00', '10:00'));
        $this->assertFalse(ClosureService::overlaps($c, '14:00', '15:00'));
        $this->assertSame('hasta las 14:00', ClosureService::rangeLabel($t['start'], $t['end']));
    }

    public function testClassWithoutEndLastsOneHour(): void
    {
        $c = $this->closure('10:00', '12:00');
        $this->assertTrue(ClosureService::overlaps($c, '09:30', null));
        $this->assertFalse(ClosureService::overlaps($c, '09:00', null));
    }

    public function testCustomHoursValidation(): void
    {
        $ok = ClosureService::timesForMode('custom', '16:00', '18:30');
        $this->assertNull($ok['error']);
        $this->assertSame('16:00–18:30', ClosureService::rangeLabel($ok['start'], $ok['end']));

        $this->assertNotNull(ClosureService::timesForMode('custom', '18:00', '16:00')['error']);
        $this->assertNotNull(ClosureService::timesForMode('custom', '16:00', '16:00')['error']);
        $this->assertNotNull(ClosureService::timesForMode('custom', '', '16:00')['error']);
        $this->assertNotNull(ClosureService::timesForMode('lo-que-sea')['error']);

        // 00:00–00:00 es el día entero.
        $all = ClosureService::timesForMode('custom', '00:00', '00:00');
        $this->assertNull($all['start']);
        $this->assertNull($all['end']);
    }

    public function testParseDates(): void
    {
        $r = ClosureService::parseDates(['2026-12-31', '2026-12-24', '2026-12-24', ''], '2026-11-30');
        $this->assertNull($r['error']);
        $this->assertSame(['2026-12-24', '2026-12-31'], $r['dates']);

        $this->assertNotNull(ClosureService::parseDates([], '2026-11-30')['error']);
        $this->assertNotNull(ClosureService::parseDates(['2026-02-30'], '2026-01-01')['error']);
        $this->assertNotNull(ClosureService::parseDates(['2026-11-29'], '2026-11-30')['error'], 'día pasado');
        $this->assertNull(ClosureService::parseDates(['2026-11-30'], '2026-11-30')['error'], 'hoy sí');

        $many = [];
        for ($i = 0; $i <= ClosureService::MAX_DATES; $i++) {
            $many[] = date('Y-m-d', strtotime("2027-01-01 +{$i} days"));
        }
        $this->assertNotNull(ClosureService::parseDates($many, '2026-11-30')['error']);
    }

    public function testCovers(): void
    {
        $day       = $this->closure(null, null);
        $afternoon = $this->closure('14:00', '00:00');
        $slot      = $this->closure('16:00', '18:00');

        $this->assertTrue(ClosureService::covers($day, $afternoon));
        $this->assertTrue(ClosureService::covers($afternoon, $slot));
        $this->assertFalse(ClosureService::covers($slot, $afternoon));
        $this->assertFalse(ClosureService::covers($afternoon, $day));
    }

    public function testConflictsOnlyOnTheSameDateAndHours(): void
    {
        $byDate = ['2026-12-24' => [$this->closure('14:00', '00:00', 'Nochebuena')]];

        $this->assertCount(1, ClosureService::conflictsFor($byDate, '2026-12-24', '17:00', '18:00'));
        $this->assertCount(0, ClosureService::conflictsFor($byDate, '2026-12-24', '10:00', '11:00'));
        $this->assertCount(0, ClosureService::conflictsFor($byDate, '2026-12-23', '17:00', '18:00'));
        $this->assertSame(
            'En horario cerrado (Nochebuena)',
            ClosureService::warnReason(ClosureService::conflictsFor($byDate, '2026-12-24', '17:00', '18:00'))
        );
        $this->assertNull(ClosureService::warnReason([]));
    }

    public function testPresentForTheBrowser(): void
    {
        $p = ClosureService::present($this->closure('14:00:00', '00:00:00', 'Fiesta'));
        $this->assertSame(['id' => 1, 'date' => '2026-12-24', 'start' => '14:00', 'end' => '00:00',
            'full' => false, 'label' => 'desde las 14:00', 'reason' => 'Fiesta'], $p);
        $this->assertTrue(ClosureService::present($this->closure(null, null))['full']);
    }

    public function testClassInClosedSlotIsOrangeUntilTheListIsTaken(): void
    {
        $in = ['status' => 'scheduled', 'has_coach' => true, 'list_taken' => false, 'closed' => 'En horario cerrado (Nochebuena)'];

        $alert = ClasesService::alertLevel($in);
        $this->assertSame('warn', $alert['level']);
        $this->assertStringContainsString('Nochebuena', $alert['reason']);

        $this->assertSame('ok', ClasesService::alertLevel(['list_taken' => true] + $in)['level']);
        $this->assertSame('cancelled', ClasesService::alertLevel(['status' => 'cancelled'] + $in)['level']);
        $this->assertSame('pending', ClasesService::alertLevel(['closed' => null] + $in)['level']);
    }
}
