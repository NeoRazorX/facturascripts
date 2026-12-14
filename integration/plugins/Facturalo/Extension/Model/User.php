<?php
namespace FacturaScripts\Plugins\Facturalo\Extension\Model;

use Closure;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\Facturalo\Lib\LimiteUsuarios;

/** Usuarios del tenant: email único (el login por email lo necesita) y límite del plan al crear. */
class User
{
    public function saveBefore(): Closure
    {
        return function () {
            $nuevo = false === $this->exists();
            // solo al crear o cambiar el email: el login guarda el usuario y no debe romperse con duplicados antiguos
            if (($nuevo || $this->hasChanged('email')) && LimiteUsuarios::emailRepetido($this->nick, (string)$this->email)) {
                Tools::log()->error('facturalo-email-usuario-repetido', ['%email%' => $this->email]);
                return false;
            }
            if ($nuevo && LimiteUsuarios::alcanzado()) {
                Tools::log()->error('facturalo-limite-usuarios', ['%limit%' => LimiteUsuarios::limite(), '%url%' => LimiteUsuarios::URL_PLAN]);
                return false;
            }
            return true;
        };
    }
}
