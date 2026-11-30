<?php

namespace App\Controllers;

use App\Services\ProfileMatchService;

/**
 * POST /personas/coincidencias — aviso en vivo «ya existe un perfil con estos datos».
 * POST (y no GET) para que emails y teléfonos no queden en los registros de acceso.
 */
class ProfileMatchController extends BaseController
{
    public function check()
    {
        return $this->guard('personas.coincidencias', function () {
            return $this->response->setJSON([
                'matches' => (new ProfileMatchService())->find((array) $this->request->getPost(), (string) $this->currentRole()),
                'csrf'    => csrf_hash(),
            ]);
        });
    }
}
