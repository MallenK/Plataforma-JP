<?php

namespace App\Services;

/**
 * «¿Ya hay un perfil guardado con estos datos?» — aviso en vivo al dar de alta un alumno o una
 * persona externa. Solo consulta; nunca crea ni cambia nada.
 *
 * Devuelve nombre, tipo, estado y QUÉ coincide. Nunca devuelve los datos de contacto guardados.
 *
 * Los alumnos no tienen teléfono: se reconocen por email, nombre (y fecha de nacimiento).
 */
class ProfileMatchService
{
    private const MAX_RESULTS = 5;

    // ───────────────────────── Puras (testeables sin BD) ─────────────────────────

    /** Minúsculas, sin acentos ni signos, espacios colapsados. */
    public static function normalizeName(?string $name): string
    {
        $s = mb_strtolower(trim((string) $name), 'UTF-8');
        $s = strtr($s, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c', '·' => '',
        ]);
        $s = preg_replace('/[^a-z0-9]+/u', ' ', $s) ?? '';
        return trim($s);
    }

    /**
     * Mismo nombre: iguales, o todas las palabras de uno están en el otro con al menos dos
     * («Marc Puig» ≈ «Marc Puig Soler»). Un nombre de pila suelto no basta.
     */
    public static function nameMatches(?string $a, ?string $b): bool
    {
        $a = self::normalizeName($a);
        $b = self::normalizeName($b);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $wa = explode(' ', $a);
        $wb = explode(' ', $b);
        [$short, $long] = count($wa) <= count($wb) ? [$wa, $wb] : [$wb, $wa];

        return count($short) >= 2 && array_diff($short, $long) === [];
    }

    /**
     * Lo escrito en el formulario, limpio.
     *
     * @return array{name:string,email:?string,phones:string[],birth_date:?string}
     */
    public static function parse(array $in): array
    {
        $t = static fn(string $k): string => is_string($in[$k] ?? null) ? mb_substr(trim($in[$k]), 0, 160) : '';

        $name  = $t('name') ?: trim($t('first_name') . ' ' . $t('last_name'));
        $email = mb_strtolower($t('email'));
        $birth = $t('birth_date');

        $phones = [];
        foreach (['phone', 'guardian_phone'] as $k) {
            $key = ExternosService::phoneKey($t($k));
            if ($key !== null && strlen($key) >= 9) {
                $phones[$key] = true;
            }
        }

        return [
            'name'       => $name,
            'email'      => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'phones'     => array_map('strval', array_keys($phones)),
            'birth_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $birth) ? $birth : null,
        ];
    }

    /** ¿Hay suficiente escrito para buscar sin llenar la pantalla de ruido? */
    public static function isSearchable(array $q): bool
    {
        return $q['email'] !== null || $q['phones'] !== [] || strlen(self::normalizeName($q['name'])) >= 5;
    }

    /**
     * Qué coincide entre lo escrito y una persona guardada.
     *
     * @param array{name?:string,email?:?string,phones?:string[],birth_date?:?string} $person
     * @return string[] subconjunto de «email», «teléfono», «nombre», «fecha de nacimiento»
     */
    public static function matchedFields(array $q, array $person): array
    {
        $out = [];
        if ($q['email'] !== null && $q['email'] === mb_strtolower(trim((string) ($person['email'] ?? '')))) {
            $out[] = 'email';
        }
        if ($q['phones'] && array_intersect($q['phones'], array_map('strval', $person['phones'] ?? []))) {
            $out[] = 'teléfono';
        }
        if (self::nameMatches($q['name'], $person['name'] ?? '')) {
            $out[] = 'nombre';
            if ($q['birth_date'] !== null && $q['birth_date'] === ($person['birth_date'] ?? null)) {
                $out[] = 'fecha de nacimiento';
            }
        }
        return $out;
    }

    /**
     * ¿Es casi seguro la misma persona? El email de una cuenta es único; en externos, email y
     * teléfono los comparten los hermanos, así que además tiene que coincidir el nombre.
     */
    public static function isStrong(string $kind, array $matched): bool
    {
        if ($kind !== 'externo' && in_array('email', $matched, true)) {
            return true;
        }
        return in_array('nombre', $matched, true) && count($matched) > 1;
    }

    /** Fichas a las que puede entrar quien está mirando. */
    public static function profileUrl(string $kind, int $id, string $viewerRole): ?string
    {
        $admin = in_array($viewerRole, ['superadmin', 'admin'], true);
        if ($kind === 'alumno') {
            return $admin || $viewerRole === 'coach' ? '/alumnos/' . $id : null;
        }
        return $kind === 'externo' && $admin ? '/externos/' . $id : null;
    }

    // ───────────────────────── Con BD ─────────────────────────

    /**
     * @return array<int,array{kind:string,name:string,status:?string,matched:string[],strong:bool,
     *                          reuse:bool,url:?string,reactivate_url:?string}>
     */
    public function find(array $input, string $viewerRole): array
    {
        $q = self::parse($input);
        if (!self::isSearchable($q)) {
            return [];
        }

        $found = array_merge($this->users($q, $viewerRole), $this->guests($q, $input, $viewerRole));

        // Primero lo seguro, luego lo que se va a reutilizar, y alumnos antes que externos.
        $rank = static fn(array $m): array => [$m['strong'] ? 0 : 1, $m['reuse'] ? 0 : 1, $m['kind'] === 'externo' ? 1 : 0, -count($m['matched']), $m['name']];
        usort($found, static fn($a, $b) => $rank($a) <=> $rank($b));

        return array_slice($found, 0, self::MAX_RESULTS);
    }

    /** Cuentas: alumnos (por cualquier dato) y equipo (solo si usan ese email, que es único). */
    private function users(array $q, string $viewerRole): array
    {
        $db   = \Config\Database::connect();
        $rows = $db->table('users u')
            ->select('u.id, u.name, u.email, u.role, u.status, p.birth_date')
            ->join('player_profiles p', 'p.player_id = u.id', 'left')
            ->groupStart()
                ->where('u.role', 'player')
                ->orWhere('u.email', $q['email'] ?? '')
            ->groupEnd()
            ->get()->getResultArray();

        $out = [];
        foreach ($rows as $r) {
            $kind    = $r['role'] === 'player' ? 'alumno' : 'equipo';
            $matched = self::matchedFields($q, $r);
            if (!$matched || ($kind === 'equipo' && !in_array('email', $matched, true))) {
                continue;
            }
            $status = $r['status'] ?: 'active';
            $out[]  = [
                'kind'           => $kind,
                'name'           => $r['name'],
                'status'         => $status,
                'matched'        => $matched,
                'strong'         => self::isStrong($kind, $matched),
                'reuse'          => false,
                'url'            => self::profileUrl($kind, (int) $r['id'], $viewerRole),
                'reactivate_url' => $kind === 'alumno' && $status !== 'active' && in_array($viewerRole, ['superadmin', 'admin'], true)
                    ? '/alumnos/inactivos' : null,
            ];
        }
        return $out;
    }

    /** Personas externas que aún no son alumnas (las convertidas ya salen como alumno). */
    private function guests(array $q, array $input, string $viewerRole): array
    {
        $svc = new ExternosService();
        if (!$svc->available()) {
            return [];
        }
        $rows = \Config\Database::connect()->table('class_guests')
            ->select('id, first_name, last_name, email, phone, guardian_phone, birth_date')
            ->where('archived_at', null)
            ->where('converted_user_id', null)
            ->get()->getResultArray();

        $reusable = $svc->reusableGuestId($input);

        $out = [];
        foreach ($rows as $r) {
            $name    = ExternosPersonasService::displayName($r);
            $matched = self::matchedFields($q, [
                'name'       => $name,
                'email'      => $r['email'],
                'phones'     => array_filter([ExternosService::phoneKey($r['phone']), ExternosService::phoneKey($r['guardian_phone'])]),
                'birth_date' => $r['birth_date'],
            ]);
            $reuse = $reusable === (int) $r['id'];
            if (!$matched && !$reuse) {
                continue;
            }
            $out[] = [
                'kind'           => 'externo',
                'name'           => $name,
                'status'         => null,
                'matched'        => $matched,
                'strong'         => $reuse || self::isStrong('externo', $matched),
                'reuse'          => $reuse,
                'url'            => self::profileUrl('externo', (int) $r['id'], $viewerRole),
                'reactivate_url' => null,
            ];
        }
        return $out;
    }
}
