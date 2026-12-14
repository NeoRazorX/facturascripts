<?php
namespace FacturaScripts\Plugins\Facturalo\Lib;

use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Http;
use FacturaScripts\Core\Lib\Email\ButtonBlock;
use FacturaScripts\Core\Lib\Email\TextBlock;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\EmailSent;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Plugins\Facturalo\Controller\RecuperarClave;
use FacturaScripts\Plugins\Facturalo\Model\FacturaloCambioCorreo;

/**
 * Cambio de correo y de contraseña del administrador desde dentro del panel.
 * Correo: el MASTER (app.facturizate.com) es la fuente de verdad. Se exige la contraseña actual y se confirma desde un enlace enviado al correo NUEVO;
 * al confirmar, el panel pide el cambio al master (billete firmado) y SOLO si responde ok cambia el suyo. Si falla el master no cambia nada;
 * si falla el panel tras el master, el enlace sigue vigente y repetirlo es idempotente. Sin vínculo con un master (sso_emp vacío) solo se cambia el del panel.
 * Contraseña: es propia del panel (el master tiene la suya); exige la actual. Nunca se registra ninguna contraseña.
 */
final class CuentaAcceso
{
    const TTL = 3600;

    /** @var callable|null sustituye al envío al master (pruebas): fn(string $url, array $cuerpo): int estado HTTP (0 = sin respuesta) */
    public static $master = null;

    /** Error ('correo', 'ocupado', 'clave', 'demasiados', 'envio') o null si se envió el enlace al correo nuevo. */
    public static function solicitarCorreo(User $u, string $password, string $nuevo): ?string
    {
        $nuevo = mb_strtolower(trim($nuevo));
        if (false === $u->admin || false === filter_var($nuevo, FILTER_VALIDATE_EMAIL) || mb_strlen($nuevo) > 100) {
            return 'correo';
        }
        if (false === self::intento($u->nick)) {
            return 'demasiados';
        }
        if (false === $u->verifyPassword($password)) {
            return 'clave';
        }
        if (self::ocupado($nuevo, $u->nick)) {
            return 'ocupado';
        }
        $base = RecuperarClave::baseUrl();
        if ('' === $base) {
            return 'envio';
        }
        foreach (FacturaloCambioCorreo::all([Where::eq('nick', $u->nick)]) as $old) {
            $old->delete();
        }
        $token = bin2hex(random_bytes(32));
        $row = new FacturaloCambioCorreo();
        $row->tokenhash = RecuperarClave::hashToken($token);
        $row->nick = $u->nick;
        $row->nuevo = $nuevo;
        $row->expira = time() + self::TTL;
        $row->save();

        try {
            $sent = CorreoSistema::create()
                ->to($nuevo)
                ->subject('Confirma tu nuevo correo de acceso a Facturizate')
                ->addMainBlock(new TextBlock('Has pedido usar este correo para entrar en Facturizate. Pulsa el botón para confirmarlo. El enlace es de un solo uso y caduca en 1 hora.'))
                ->addMainBlock(new ButtonBlock('Confirmar correo', $base . '/ConfirmarCorreo?t=' . $token))
                ->addMainBlock(new TextBlock('Si no lo has pedido tú, ignora este correo: no se cambiará nada.'))
                ->send();
        } catch (\Throwable $e) {
            $sent = false;
        }
        if (false === $sent) {
            $row->delete();
            return 'envio';
        }
        // el registro de correos enviados guarda el HTML con el enlace: se borra el token en claro
        foreach (EmailSent::all([Where::like('html', '%' . $token . '%')]) as $registro) {
            $registro->delete();
        }
        Tools::log('audit')->notice('Cambio de correo: enlace enviado', ['nick' => $u->nick]);
        return null;
    }

    /** Fila vigente del enlace, o null. */
    public static function buscar(string $token): ?FacturaloCambioCorreo
    {
        foreach (FacturaloCambioCorreo::all([Where::lt('expira', time())]) as $old) {
            $old->delete();
        }
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = new FacturaloCambioCorreo();
        return $row->load(RecuperarClave::hashToken($token)) ? $row : null;
    }

    /** 'ok' | 'invalido' | 'ocupado' | 'rechazado' (el master no lo admite) | 'reintentar' (el master o el panel fallaron: el enlace sigue vigente). */
    public static function confirmarCorreo(string $token): string
    {
        $row = self::buscar($token);
        if (null === $row) {
            return 'invalido';
        }
        $u = new User();
        if (false === $u->load($row->nick) || false === $u->enabled || false === $u->admin) {
            $row->delete();
            return 'invalido';
        }
        if (self::ocupado($row->nuevo, $u->nick)) {
            $row->delete();
            return 'ocupado';
        }
        $secret = Sso::secret();
        $emp = Sso::tenantEmp();
        if (null !== $secret && '' !== $emp) {
            $origen = RecuperarClave::baseUrl();
            $estado = self::alMaster($secret, [
                'emp' => $emp, 'origen' => $origen, 'antiguo' => mb_strtolower(trim((string)$u->email)), 'nuevo' => $row->nuevo,
            ]);
            if (200 !== $estado) {
                // 4xx = el master lo rechaza (cuenta compartida, correo ya en uso...): no se reintenta; 0/5xx = caída, el enlace sigue
                if ($estado >= 400 && $estado < 500) {
                    $row->delete();
                    Tools::log('audit')->warning('Cambio de correo: rechazado por el master', ['nick' => $u->nick, 'estado' => $estado]);
                    return 'rechazado';
                }
                return 'reintentar';
            }
        }
        $u->email = $row->nuevo;
        if (false === $u->save()) {
            return 'reintentar';
        }
        $row->delete();
        Tools::log('audit')->notice('Cambio de correo: aplicado', ['nick' => $u->nick]);
        return 'ok';
    }

    /** Error ('clave', 'distintas', 'debil', 'demasiados') o null si se cambió. Tras guardar hay que renovar la cookie fsLogkey (setPassword rota la clave de sesión). */
    public static function cambiarClave(User $u, string $actual, string $nueva, string $nueva2): ?string
    {
        if (false === self::intento($u->nick)) {
            return 'demasiados';
        }
        if (false === $u->verifyPassword($actual)) {
            return 'clave';
        }
        if ($nueva !== $nueva2) {
            return 'distintas';
        }
        if (false === $u->setPassword($nueva) || false === $u->save()) {
            return 'debil';
        }
        Tools::log('audit')->notice('Cambio de contraseña desde el panel', ['nick' => $u->nick]);
        return null;
    }

    private static function ocupado(string $email, string $nick): bool
    {
        foreach (User::all([Where::eq('email', $email)], [], 0, 5) as $o) {
            if ($o->nick !== $nick) {
                return true;
            }
        }
        return false;
    }

    /** Máximo 5 comprobaciones de contraseña por usuario cada 15 minutos. */
    private static function intento(string $nick): bool
    {
        $key = 'cuenta-acceso-' . sha1($nick) . '-' . intdiv(time(), 900);
        $n = (int)Cache::get($key) + 1;
        Cache::set($key, $n);
        return $n <= 5;
    }

    private static function alMaster(string $secret, array $datos): int
    {
        $url = rtrim((string)(getenv('FACTURALO_MASTER_URL') ?: 'https://app.facturizate.com'), '/') . '/api/facturizate/cuenta/correo';
        $cuerpo = ['token' => Sso::firmar($secret, $datos)];
        if (is_callable(self::$master)) {
            return (int)(self::$master)($url, $cuerpo);
        }
        try {
            return Http::postJson($url, $cuerpo)->setTimeout(10)->status();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
