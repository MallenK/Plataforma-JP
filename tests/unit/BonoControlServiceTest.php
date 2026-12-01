<?php

use CodeIgniter\Test\CIUnitTestCase;
use App\Services\BonoControlService as Ctl;
use App\Services\BonoLedgerService as Ledger;
use App\Models\NotificationModel;

/**
 * TICKET-013 — Ampliación de caducidad (15 / 30 / 60 días / fecha personalizada)
 * y etiquetas del libro de movimientos. Parte pura, sin BD.
 */
final class BonoControlServiceTest extends CIUnitTestCase
{
    private const TODAY = '2026-10-02';

    public function testPresetsSumanDiasSobreLaCaducidadVigente(): void
    {
        $this->assertSame('2026-10-25', Ctl::computeExtension('2026-10-10', 15, null, self::TODAY)['date']);
        $this->assertSame('2026-11-09', Ctl::computeExtension('2026-10-10', 30, null, self::TODAY)['date']);
        $this->assertSame('2026-12-09', Ctl::computeExtension('2026-10-10', 60, null, self::TODAY)['date']);
    }

    public function testBonoYaCaducadoAmpliaDesdeHoyNoDesdeElPasado(): void
    {
        // Caducó el 25/09: +15 cuenta desde hoy (02/10), no desde el 25/09.
        $this->assertSame('2026-10-17', Ctl::computeExtension('2026-09-25', 15, null, self::TODAY)['date']);
    }

    public function testPresetNoValidoSeRechaza(): void
    {
        $r = Ctl::computeExtension('2026-10-10', 45, null, self::TODAY);
        $this->assertFalse($r['ok']);
    }

    public function testBonoSinCaducidadNoSeAmplia(): void
    {
        $r = Ctl::computeExtension(null, 30, null, self::TODAY);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('no tiene fecha de caducidad', $r['error']);
    }

    public function testFechaPersonalizadaValida(): void
    {
        $r = Ctl::computeExtension('2026-10-10', 'custom', '2026-12-31', self::TODAY);
        $this->assertTrue($r['ok']);
        $this->assertSame('2026-12-31', $r['date']);
    }

    public function testFechaPersonalizadaDebeSerPosteriorALaActual(): void
    {
        $this->assertFalse(Ctl::computeExtension('2026-10-10', 'custom', '2026-10-10', self::TODAY)['ok']);
        $this->assertFalse(Ctl::computeExtension('2026-10-10', 'custom', '2026-10-05', self::TODAY)['ok']);
    }

    public function testFechaPersonalizadaVaciaOBasuraSeRechaza(): void
    {
        $this->assertFalse(Ctl::computeExtension('2026-10-10', 'custom', null, self::TODAY)['ok']);
        $this->assertFalse(Ctl::computeExtension('2026-10-10', 'custom', 'no-es-fecha', self::TODAY)['ok']);
    }

    public function testFechaPersonalizadaNoPuedePasarDeDosAnios(): void
    {
        $this->assertFalse(Ctl::computeExtension('2026-10-10', 'custom', '2029-01-01', self::TODAY)['ok']);
    }

    public function testBonoCaducadoNoPermiteFechaPersonalizadaEnElPasado(): void
    {
        // Caducó el 25/09; 28/09 es posterior a la caducidad pero ya pasó: se rechaza.
        $this->assertFalse(Ctl::computeExtension('2026-09-25', 'custom', '2026-09-28', self::TODAY)['ok']);
    }

    public function testLibroEtiquetaTodosLosTiposYTolerarDesconocidos(): void
    {
        foreach ([Ledger::GRANTED, Ledger::DEDUCTED, Ledger::REFUNDED, Ledger::DEBT_SETTLED, Ledger::DEBT_RESOLVED,
                  Ledger::EXTENDED, Ledger::ADJUSTED, Ledger::EXPIRY_ALERT, Ledger::ASSIGNED] as $t) {
            [$label, $icon, $tone] = Ledger::label($t);
            $this->assertNotSame($t, $label, "Falta etiqueta para $t");
            $this->assertStringStartsWith('bi-', $icon);
        }
        $this->assertSame('algo_raro', Ledger::label('algo_raro')[0]);
    }

    public function testNotificacionDeBonoEnlazaAlDetalleDelBono(): void
    {
        $notif = ['source_type' => NotificationModel::SOURCE_BONO, 'source_id' => 7];
        foreach (['superadmin', 'admin'] as $role) {
            $this->assertSame('bonos/7', NotificationModel::sourceLink($notif, $role)['path']);
        }
        $kept = NotificationModel::prepareSource(['source_type' => 'bono', 'source_id' => 7], true);
        $this->assertSame('bono', $kept['source_type']);
    }

    /** La ficha del bono es solo admin: el alumno (o un rol desconocido) no puede acabar en un 403. */
    public function testNotificacionDeBonoLlevaAlAlumnoAMisBonos(): void
    {
        $notif = ['source_type' => NotificationModel::SOURCE_BONO, 'source_id' => 7];
        foreach (['player', 'coach', 'staff', null] as $role) {
            $link = NotificationModel::sourceLink($notif, $role);
            $this->assertSame('perfil#mis-bonos', $link['path']);
            $this->assertSame('Ver mis bonos', $link['label']);
        }
        // El destino existe: ancla en el perfil y ruta abierta a cualquier usuario con sesión.
        $this->assertStringContainsString('id="mis-bonos"', file_get_contents(APPPATH . 'Views/perfil/index.php'));
        $this->assertStringContainsString('perfil#mis-bonos', base_url('perfil#mis-bonos'));
        // El salto desde el aviso del móvil usa el rol de quien lo abre.
        $this->assertStringContainsString(
            'sourceLink($notif, $this->currentRole())',
            file_get_contents(APPPATH . 'Controllers/NotificacionesController.php')
        );
    }

    /** La lista semanal es solo admin: al resto la miga de «Pasar lista» le devuelve a la clase. */
    public function testMigaDePasarListaSoloEnlazaLaListaSemanalParaAdmin(): void
    {
        $view = file_get_contents(APPPATH . 'Views/clases/pasar_lista.php');

        $this->assertMatchesRegularExpression(
            '~in_array\(session\(\'role\'\), \[\'superadmin\', \'admin\'\], true\)\): \?>\s*<a href="/pasar-lista" class="pl-crumb">~',
            $view
        );
        $this->assertStringContainsString('<a href="/clases/<?= (int) $session[\'id\'] ?>" class="pl-crumb">', $view);
        $this->assertMatchesRegularExpression(
            '~\$routes->get\(\'pasar-lista\', \'ClasesController::pasarListaIndex\', \[\s*\'filter\' => \[\'auth\', \'role:superadmin,admin\'\],~',
            file_get_contents(APPPATH . 'Config/Routes.php')
        );
    }
}
