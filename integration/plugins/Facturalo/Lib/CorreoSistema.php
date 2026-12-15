<?php
namespace FacturaScripts\Plugins\Facturalo\Lib;

use FacturaScripts\Core\Lib\Email\NewMail;
use FacturaScripts\Core\Tools;

/**
 * Correo de sistema de la plataforma (recuperar contraseña): sale por el buzón noreply de Facturizate,
 * no por el correo del tenant (cada tenant configura el suyo para sus facturas). Las credenciales van en el
 * pool PHP-FPM (FACTURALO_SMTP_*, las pone set-smtp-sistema.sh). Sin ellas NO se envía: nunca se mezcla con el correo del tenant.
 */
class CorreoSistema extends NewMail
{
    /** La clave va en base64 en el pool (así admite cualquier carácter, p. ej. $ o comillas). */
    protected static function clave(): string
    {
        $b = base64_decode((string)getenv('FACTURALO_SMTP_PASS_B64'), true);
        return false === $b ? '' : $b;
    }

    public static function configurado(): bool
    {
        return '' !== (string)getenv('FACTURALO_SMTP_USER') && '' !== static::clave();
    }

    public function __construct()
    {
        parent::__construct();
        if (false === static::configurado()) {
            return;
        }
        $user = (string)getenv('FACTURALO_SMTP_USER');
        $this->fromEmail = $user;
        $this->fromName = 'Facturizate';
        $this->mail->Mailer = 'smtp';
        $this->mail->Host = (string)(getenv('FACTURALO_SMTP_HOST') ?: 'smtp.hostinger.com');
        $this->mail->Port = (int)(getenv('FACTURALO_SMTP_PORT') ?: 465);
        $this->mail->SMTPSecure = 'ssl';
        $this->mail->SMTPAuth = true;
        $this->mail->AuthType = '';
        $this->mail->Username = $user;
        $this->mail->Password = static::clave();
        $this->lowsecure = false;
        $this->mail->clearCCs();
        $this->mail->clearBCCs();
        $this->signature = '';
    }

    /** send() vuelve a leer del tenant las copias (CC/CCO): en un correo con un enlace de acceso no pueden salir a nadie más. */
    public function send(): bool
    {
        // el correo de la plataforma nunca sale por el correo comercial del tenant (ni cae a mail() local)
        if (false === static::configurado()) {
            Tools::log()->error('Correo del sistema no configurado en este espacio: no se envía (no se usa el correo del cliente)');
            return false;
        }
        $cc = Tools::settings('email', 'emailcc', '');
        $bcc = Tools::settings('email', 'emailbcc', '');
        Tools::settingsSet('email', 'emailcc', '');
        Tools::settingsSet('email', 'emailbcc', '');
        try {
            return parent::send();
        } finally {
            Tools::settingsSet('email', 'emailcc', $cc);
            Tools::settingsSet('email', 'emailbcc', $bcc);
        }
    }
}
