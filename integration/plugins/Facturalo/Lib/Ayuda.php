<?php
namespace FacturaScripts\Plugins\Facturalo\Lib;

/**
 * Cliente del manual y del asistente de consultas de Facturizate (servicio central en Teleco).
 * El navegador solo habla con este servidor (AyudaApi); este servidor habla con Teleco con una firma HMAC.
 * Contrato: teleco-viabilidad/docs/ayuda/API-TENANTS.md. Apagado si falta FACTURALO_SSO_SECRET (>= 32 caracteres) o la empresa en Teleco.
 */
final class Ayuda
{
    const DEFECTO = 'https://app.facturizate.com/api/tenant/ayuda';
    const ACCIONES = ['indice', 'seccion', 'buscar', 'preguntar'];
    const TIEMPO_S = 30;    // el modelo local puede tardar; el asistente cae al manual si Teleco agota su propio plazo

    /** URL base (variable de entorno solo para pruebas; siempre https salvo localhost). */
    public static function base(): string
    {
        $b = rtrim((string)getenv('FACTURALO_AYUDA_URL'), '/');
        if ('' === $b) {
            return self::DEFECTO;
        }
        return 1 === preg_match('~^(https://|http://(127\.0\.0\.1|localhost)[:/])~', $b) ? $b : self::DEFECTO;
    }

    /** Clave de firma derivada del secreto compartido con Teleco; null si la funcion esta apagada. */
    public static function clave(): ?string
    {
        $s = Sso::secret();
        return null === $s ? null : hash('sha256', 'ayuda-v1|' . $s, true);
    }

    /** hex(HMAC-SHA256(clave, "ayuda-v1\n"+ts+"\n"+tenant+"\n"+usuario+"\n"+rol+"\n"+accion+"\n"+sha256hex(cuerpo))) */
    public static function firma(string $clave, int $ts, string $tenant, string $usuario, string $rol, string $accion, string $cuerpo): string
    {
        $datos = "ayuda-v1\n{$ts}\n{$tenant}\n{$usuario}\n{$rol}\n{$accion}\n" . hash('sha256', $cuerpo);
        return hash_hmac('sha256', $datos, $clave);
    }

    /** Valida y normaliza el cuerpo segun la accion; null si no es valido. */
    public static function cuerpo(string $accion, array $in): ?string
    {
        $cuerpo = match ($accion) {
            'indice' => [],
            'seccion' => ['ancla' => self::texto($in['ancla'] ?? '', 200, '/^[a-z0-9-]+$/')],
            'buscar' => ['q' => self::texto($in['q'] ?? '', 200)],
            'preguntar' => ['pregunta' => self::texto($in['pregunta'] ?? '', 300)],
            default => null,
        };
        if (null === $cuerpo || in_array(null, $cuerpo, true) || in_array('', $cuerpo, true)) {
            return null;
        }
        return [] === $cuerpo ? '{}' : json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Llama a Teleco. Devuelve ['status' => int, 'data' => array] o null si no se puede (apagado, red, respuesta rara).
     * Nunca se devuelve al navegador nada del error de red o del proveedor.
     */
    public static function llamar(string $accion, string $cuerpo, string $nick, string $rol, ?int $ts = null): ?array
    {
        $clave = self::clave();
        $tenant = Sso::tenantEmp();
        if (null === $clave || '' === $tenant || !in_array($accion, self::ACCIONES, true) || 1 !== preg_match('/^[A-Za-z0-9_@+.-]{1,50}$/', $nick)) {
            return null;
        }
        $ts = $ts ?? time();
        $cab = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Fz-Tenant: ' . $tenant,
            'X-Fz-Usuario: ' . $nick,
            'X-Fz-Rol: ' . $rol,
            'X-Fz-Ts: ' . $ts,
            'X-Fz-Firma: ' . self::firma($clave, $ts, $tenant, $nick, $rol, $accion, $cuerpo),
        ];
        $ch = curl_init(self::base() . '/' . $accion);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $cuerpo, CURLOPT_HTTPHEADER => $cab,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => self::TIEMPO_S, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $r = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (false === $r || strlen((string)$r) > 200000) {
            return null;
        }
        $data = json_decode((string)$r, true);
        return is_array($data) ? ['status' => $status, 'data' => $data] : null;
    }

    private static function texto(mixed $v, int $max, ?string $patron = null): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $v = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? '');
        $largo = function_exists('mb_strlen') ? mb_strlen($v) : strlen($v);
        if ('' === $v || $largo > $max || (null !== $patron && 1 !== preg_match($patron, $v))) {
            return null;
        }
        return $v;
    }
}
