<?php
namespace FacturaScripts\Plugins\Facturalo\Controller;

use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Contract\ControllerInterface;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\Facturalo\Lib\Sso;

/**
 * Entrada con un clic desde app.facturizate.com: POST /SsoCanjear con el campo «token» (billete v1 firmado por Teleco).
 * Pública (el billete es el secreto), solo POST, sin detalle de errores hacia fuera. Apagada sin FACTURALO_SSO_SECRET.
 */
class SsoCanjear implements ControllerInterface
{
    const MSG = 'El enlace no es válido o ha caducado. Vuelve a abrir Facturizate desde app.facturizate.com.';

    public function __construct(string $className, string $url = '')
    {
    }

    public function getPageData(): array
    {
        return [];
    }

    public function run(): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $request = Request::createFromGlobals();
        $secret = Sso::secret();
        if (null === $secret || 'POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            $this->fail(404, 'No encontrado');
        }
        if (!$this->allowed(Session::getClientIp())) {
            $this->fail(429, 'Demasiados intentos. Espera un minuto.');
        }

        $now = time();
        $d = Sso::verify($secret, (string)$request->input('token', ''), $now);
        $emp = Sso::tenantEmp();
        // la cuenta de este tenant: empresa del billete = la ligada al tenant y correo = el de un administrador activo
        $user = null !== $d && '' !== $emp && strtolower($d['emp']) === $emp ? Sso::findAdmin($d['email']) : null;
        if (null === $user || !Sso::consume($d['jti'], $now)) {
            Tools::log('master')->warning('sso-denegado');
            $this->fail(400, self::MSG);
        }

        Session::set('user', $user);
        $user->newLogkey(Session::getClientIp(), $request->userAgent());
        if (false === $user->save()) {
            $this->fail(400, self::MSG);
        }
        $options = [
            'expires' => time() + (int)Tools::config('cookies_expire', 31536000),
            'path' => Tools::config('route', '/'),
            'domain' => '',
            'secure' => $request->isSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        setcookie('fsNick', $user->nick, $options);
        setcookie('fsLogkey', $user->logkey, $options);
        setcookie('fsLang', $user->langcode, $options);
        Tools::log('master')->notice('sso-entrada', ['%nick%' => $user->nick]);
        http_response_code(303);
        header('Location: ' . $user->homepageUrl());
    }

    /** Maximo 20 intentos por IP y minuto. */
    private function allowed(string $ip): bool
    {
        $key = 'sso-canjear-' . sha1($ip) . '-' . intdiv(time(), 60);
        $n = (int)Cache::get($key) + 1;
        Cache::set($key, $n);
        return $n <= 20;
    }

    private function fail(int $code, string $text): void
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $text;
        exit;
    }
}
