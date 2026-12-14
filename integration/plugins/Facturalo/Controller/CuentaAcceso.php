<?php
namespace FacturaScripts\Plugins\Facturalo\Controller;

use FacturaScripts\Core\Base\Controller;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\Facturalo\Lib\CuentaAcceso as Cuenta;

/** «Mi acceso»: el administrador cambia su correo de acceso (coordinado con el master) y su contraseña, verificando la contraseña actual. */
class CuentaAcceso extends Controller
{
    const ERRORES = [
        'correo' => 'Escribe un correo válido (solo los administradores pueden cambiarlo).',
        'ocupado' => 'Ese correo ya lo usa otro usuario.',
        'clave' => 'La contraseña actual no es correcta.',
        'demasiados' => 'Demasiados intentos. Espera unos minutos.',
        'envio' => 'No se pudo enviar el correo de confirmación. Inténtalo de nuevo.',
        'distintas' => 'Las contraseñas nuevas no coinciden.',
        'debil' => 'La contraseña nueva debe tener al menos 8 caracteres, con letras y números.',
    ];

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'admin';
        $data['title'] = 'Mi acceso';
        $data['icon'] = 'fa-solid fa-key';
        return $data;
    }

    public function privateCore(&$response, $user, $permissions)
    {
        parent::privateCore($response, $user, $permissions);
        $action = $this->request->input('action', '');
        if ('' === $action || false === $this->validateFormToken()) {
            return;
        }
        // las contraseñas solo se leen del POST y no se registran en ningún sitio
        if ('correo' === $action) {
            $err = Cuenta::solicitarCorreo($user, (string)$this->request->input('actual', ''), (string)$this->request->input('nuevo', ''));
            null === $err ? Tools::log()->notice('Te hemos enviado un enlace al correo nuevo. Pulsa en él para confirmar el cambio.') : Tools::log()->warning(self::ERRORES[$err]);
        } elseif ('clave' === $action) {
            $err = Cuenta::cambiarClave($user, (string)$this->request->input('actual', ''), (string)$this->request->input('nueva', ''), (string)$this->request->input('nueva2', ''));
            if (null !== $err) {
                Tools::log()->warning(self::ERRORES[$err]);
                return;
            }
            // setPassword rota la clave de sesión: se renueva la cookie para no echar al usuario que acaba de cambiarla
            setcookie('fsLogkey', $user->logkey, [
                'expires' => time() + (int)Tools::config('cookies_expire', 31536000),
                'path' => Tools::config('route', '/'),
                'secure' => $this->request->isSecure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            Tools::log()->notice('Contraseña cambiada.');
        }
    }
}
