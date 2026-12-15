<?php
namespace FacturaScripts\Plugins\Facturalo\Lib;

use FacturaScripts\Core\Lib\Email\NewMail;
use FacturaScripts\Core\Tools;use PHPMailer\PHPMailer\PHPMailer;

/**
 * Estado real del correo del tenant. Nunca devuelve ni registra la contraseña.
 * Límite: «aceptado por el servidor» no garantiza la bandeja de entrada (SPF/DKIM/DMARC y reputación deciden).
 */
final class EstadoCorreo
{
    /** Selectores DKIM habituales; no es concluyente si ninguno aparece (cada proveedor usa el suyo). */
    private const SELECTORES_DKIM = ['default', 'google', 'selector1', 'selector2', 'hostingermail-a', 'hostingermail-b', 'hostingermail-c', 'hostingermail1', 'k1', 's1'];

    /** @return array{nivel:string,mailer:string,host:string,port:string,enc:string,usuario:string,remitente:string,avisos:string[]} nivel: verde|ambar|rojo */
    public static function resumen(): array
    {
        $mailer = strtolower((string)Tools::settings('email', 'mailer', ''));
        $host = (string)Tools::settings('email', 'host', '');
        $remitente = (string)Tools::settings('email', 'email', '');
        $avisos = [];
        $nivel = 'verde';

        if ('smtp' !== $mailer) {
            $nivel = 'rojo';
            $avisos[] = '' !== $host
                ? 'Tienes un servidor SMTP rellenado (' . $host . '), pero el «Controlador de correo» está en «' . ($mailer ?: 'Mail') . '», así que los correos NO salen por ese SMTP: salen por mail() del servidor y casi seguro no llegan. Cámbialo a «SMTP» en Administrador → Email → Avanzado y guarda.'
                : 'El correo sale por la función mail() del servidor, no por un SMTP propio. Casi seguro acaba en spam o no llega. Configura el SMTP de tu proveedor.';
        } elseif ('' === $host) {
            $nivel = 'rojo';
            $avisos[] = 'Falta el servidor SMTP.';
        }
        if ('' === $remitente) {
            $nivel = 'rojo';
            $avisos[] = 'Falta el correo remitente.';
        }
        if ('smtp' === $mailer && '' === (string)Tools::settings('email', 'enc', '')) {
            $nivel = 'rojo' === $nivel ? $nivel : 'ambar';
            $avisos[] = 'La conexión SMTP no usa cifrado (TLS/SSL).';
        }
        if (false !== stripos($host, 'hostinger')) {
            $avisos[] = 'Con Hostinger, «aceptado por el servidor» no garantiza la bandeja de entrada: comprueba SPF, DKIM y DMARC del dominio del remitente.';
        }

        return [
            'nivel' => $nivel,
            'mailer' => $mailer ?: 'mail',
            'host' => $host,
            'port' => (string)Tools::settings('email', 'port', ''),
            'enc' => (string)Tools::settings('email', 'enc', ''),
            'usuario' => (string)(Tools::settings('email', 'user') ?: $remitente),
            'remitente' => $remitente,
            'avisos' => $avisos,
            'sistema' => CorreoSistema::configurado(),
        ];
    }

    /** Conexión y autenticación SMTP reales. @return array{ok:bool,mensaje:string} */
    public static function probarConexion(): array
    {
        if ('smtp' !== strtolower((string)Tools::settings('email', 'mailer', ''))) {
            return ['ok' => false, 'mensaje' => 'No hay SMTP configurado: no hay nada que probar.'];
        }
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = (string)Tools::settings('email', 'host', '');
        $m->Port = (int)Tools::settings('email', 'port', 25);
        $m->SMTPSecure = (string)Tools::settings('email', 'enc', '');
        $m->SMTPAuth = true;
        $m->Username = (string)(Tools::settings('email', 'user') ?: Tools::settings('email', 'email'));
        $m->Password = (string)Tools::settings('email', 'password', '');
        $m->Timeout = 15;
        $opciones = Tools::settings('email', 'lowsecure')
            ? ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]
            : [];
        try {
            $ok = $m->smtpConnect($opciones);
            $m->smtpClose();
            return $ok ? ['ok' => true, 'mensaje' => 'Conexión y autenticación correctas.'] : ['ok' => false, 'mensaje' => 'El servidor rechazó la conexión o las credenciales.'];
        } catch (\Throwable $e) {
            // PHPMailer solo pone en el mensaje el error del servidor, nunca las credenciales
            return ['ok' => false, 'mensaje' => $e->getMessage()];
        }
    }

    /** Correo de prueba real a una dirección. @return array{ok:bool,mensaje:string} */
    public static function enviarPrueba(string $destino, bool $sistema = false): array
    {
        if (false === filter_var($destino, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'mensaje' => 'Escribe una dirección de correo válida.'];
        }
        $antes = count(Tools::log()::read('', ['critical', 'error', 'warning']));
        // el correo del sistema (recuperar contraseña, invitaciones) sale por su propio buzón
        $mail = $sistema ? CorreoSistema::create() : NewMail::create();
        $mail->to($destino)->subject('Prueba de correo de Facturizate')->body('Si lees esto, el servidor de correo aceptó el mensaje. No garantiza la bandeja de entrada: revisa también la carpeta de spam.');
        $ok = $mail->send();
        if ($ok) {
            return ['ok' => true, 'mensaje' => 'El servidor aceptó el correo de prueba para ' . $destino . '.'];
        }
        $motivos = array_column(array_slice(Tools::log()::read('', ['critical', 'error', 'warning']), $antes), 'message');
        return ['ok' => false, 'mensaje' => trim(implode(' | ', array_unique($motivos))) ?: 'El servidor no aceptó el correo.'];
    }

    /** Registros SPF, DMARC y DKIM del dominio del remitente. @return array<string,array{ok:bool|null,texto:string}> */
    public static function comprobarDominio(string $dominio): array
    {
        $dominio = strtolower(trim($dominio));
        if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $dominio)) {
            return ['dominio' => ['ok' => false, 'texto' => 'Dominio no válido.']];
        }
        $txt = static fn(string $host): array => array_map(
            static fn($r) => (string)($r['txt'] ?? ''),
            @dns_get_record($host, DNS_TXT) ?: []
        );
        $spf = array_values(array_filter($txt($dominio), static fn($t) => str_starts_with(strtolower($t), 'v=spf1')));
        $dmarc = array_values(array_filter($txt('_dmarc.' . $dominio), static fn($t) => str_starts_with(strtolower($t), 'v=dmarc1')));
        $dkim = [];
        foreach (self::SELECTORES_DKIM as $s) {
            $host = $s . '._domainkey.' . $dominio;
            if (!empty(@dns_get_record($host, DNS_TXT)) || !empty(@dns_get_record($host, DNS_CNAME))) {
                $dkim[] = $s;
            }
        }
        return [
            'SPF' => ['ok' => !empty($spf), 'texto' => $spf ? $spf[0] : 'No hay registro SPF: los receptores pueden tratar el correo como sospechoso.'],
            'DMARC' => ['ok' => !empty($dmarc), 'texto' => $dmarc ? $dmarc[0] : 'No hay registro DMARC.'],
            'DKIM' => ['ok' => $dkim ? true : null, 'texto' => $dkim ? 'Encontrado (selector: ' . implode(', ', $dkim) . ').' : 'No se encontró en los selectores habituales. No es concluyente: tu proveedor puede usar otro; compruébalo en su panel.'],
        ];
    }
}
