<?php

use CodeIgniter\Test\CIUnitTestCase;
use App\Services\ProfileMatchService;

/**
 * «Ya existe un perfil con estos datos»: reglas de coincidencia (sin BD).
 */
final class ProfileMatchServiceTest extends CIUnitTestCase
{
    public function testNamesIgnoreAccentsCaseAndExtraSurname(): void
    {
        $this->assertTrue(ProfileMatchService::nameMatches('José  Núñez', 'jose nunez'));
        $this->assertTrue(ProfileMatchService::nameMatches('Marc Puig', 'Marc Puig Soler'));
        $this->assertTrue(ProfileMatchService::nameMatches('Puig Marc', 'Marc Puig'));
        $this->assertFalse(ProfileMatchService::nameMatches('Marc', 'Marc Puig'), 'un nombre de pila suelto no basta');
        $this->assertFalse(ProfileMatchService::nameMatches('Marc Puig', 'Marc Soler'));
        $this->assertFalse(ProfileMatchService::nameMatches('', ''));
    }

    public function testParseAndSearchable(): void
    {
        $q = ProfileMatchService::parse([
            'first_name' => 'Leo', 'last_name' => 'Mas', 'email' => 'LEO@Example.com',
            'phone' => '+34 600 11 22 33', 'birth_date' => '2015-03-02',
        ]);
        $this->assertSame('Leo Mas', $q['name']);
        $this->assertSame('leo@example.com', $q['email']);
        $this->assertSame(['600112233'], $q['phones']);
        $this->assertSame('2015-03-02', $q['birth_date']);
        $this->assertTrue(ProfileMatchService::isSearchable($q));

        $this->assertFalse(ProfileMatchService::isSearchable(ProfileMatchService::parse(['name' => 'Leo'])));
        $this->assertFalse(ProfileMatchService::isSearchable(ProfileMatchService::parse(['email' => 'leo@', 'phone' => '600'])));
        // Valores que no son texto no rompen nada.
        $this->assertFalse(ProfileMatchService::isSearchable(ProfileMatchService::parse(['name' => ['x'], 'email' => 5])));
    }

    public function testMatchedFields(): void
    {
        $q = ProfileMatchService::parse(['name' => 'Marc Puig', 'email' => 'm@x.com', 'birth_date' => '2014-01-01', 'phone' => '600112233']);

        $this->assertSame(
            ['email', 'teléfono', 'nombre', 'fecha de nacimiento'],
            ProfileMatchService::matchedFields($q, ['name' => 'Marc Puig Soler', 'email' => 'M@X.com', 'phones' => ['600112233'], 'birth_date' => '2014-01-01'])
        );
        $this->assertSame([], ProfileMatchService::matchedFields($q, ['name' => 'Ana Vidal', 'email' => 'a@x.com']));
        // La fecha de nacimiento sola no es coincidencia.
        $this->assertSame([], ProfileMatchService::matchedFields($q, ['name' => 'Ana Vidal', 'birth_date' => '2014-01-01']));
    }

    public function testStrength(): void
    {
        $this->assertTrue(ProfileMatchService::isStrong('alumno', ['email']), 'el email de una cuenta es único');
        $this->assertFalse(ProfileMatchService::isStrong('externo', ['email']), 'los hermanos comparten email');
        $this->assertFalse(ProfileMatchService::isStrong('externo', ['teléfono']));
        $this->assertTrue(ProfileMatchService::isStrong('externo', ['teléfono', 'nombre']));
        $this->assertFalse(ProfileMatchService::isStrong('alumno', ['nombre']));
        $this->assertTrue(ProfileMatchService::isStrong('alumno', ['nombre', 'fecha de nacimiento']));
    }

    public function testProfileLinksFollowPermissions(): void
    {
        $this->assertSame('/alumnos/7', ProfileMatchService::profileUrl('alumno', 7, 'admin'));
        $this->assertSame('/alumnos/7', ProfileMatchService::profileUrl('alumno', 7, 'coach'));
        $this->assertNull(ProfileMatchService::profileUrl('alumno', 7, 'staff'));
        $this->assertSame('/externos/3', ProfileMatchService::profileUrl('externo', 3, 'superadmin'));
        $this->assertNull(ProfileMatchService::profileUrl('externo', 3, 'coach'));
        $this->assertNull(ProfileMatchService::profileUrl('equipo', 3, 'admin'));
    }
}
