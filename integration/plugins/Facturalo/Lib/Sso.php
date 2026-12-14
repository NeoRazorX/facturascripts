<?php
namespace FacturaScripts\Plugins\Facturalo\Lib;

use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Plugins\Facturalo\Model\FacturaloSsoBillete;

/**
 * Receptor del acceso con un clic desde app.facturizate.com (billete v1 de Teleco: HMAC-SHA256, 60 s, un solo uso).
 * Contrato del emisor: teleco-viabilidad/src/facturalo/sso.js. Apagado salvo que FACTURALO_SSO_SECRET tenga >= 32 caracteres.
 */
final class Sso
{
    const AUD = 'facturalo';
    const TTL = 60;
    const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** Secreto compartido del pool (variable de entorno); null si la funcion esta apagada. */
    public static function secret(): ?string
    {
        $s = (string)getenv('FACTURALO_SSO_SECRET');
        return strlen($s) >= 32 ? $s : null;
    }

    /** Devuelve la carga del billete o null (firma, version, destinatario, forma o caducidad no validos: sin detalle hacia fuera). */
    public static function verify(string $secret, string $token, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $parts = explode('.', $token);
        if (strlen($token) > 2000 || 3 !== count($parts) || 'v1' !== $parts[0] || '' === $parts[1] || '' === $parts[2]) {
            return null;
        }
        $expected = hash_hmac('sha256', 'v1.' . $parts[1], $secret, true);
        $given = self::b64d($parts[2]);
        if (null === $given || !hash_equals($expected, $given)) {
            return null;
        }
        $json = self::b64d($parts[1]);
        $d = null === $json ? null : json_decode($json, true);
        if (!is_array($d)) {
            return null;
        }
        foreach (['aud', 'jti', 'sub', 'emp', 'email', 'nombre', 'empn', 'rol'] as $k) {
            if (!isset($d[$k]) || !is_string($d[$k])) {
                return null;
            }
        }
        if (self::AUD !== $d['aud'] || !is_int($d['exp'] ?? null) || !is_int($d['iat'] ?? null)
            || $d['exp'] < $now || $d['iat'] > $now + 5 || $d['exp'] - $d['iat'] > self::TTL
            || !preg_match(self::UUID, $d['jti']) || !preg_match(self::UUID, $d['sub']) || !preg_match(self::UUID, $d['emp'])
            || !in_array($d['rol'], ['admin', 'empleado'], true)) {
            return null;
        }
        return $d;
    }

    /** Marca el billete como usado; false si ya lo estaba (o no se pudo guardar: ante la duda, no entra). */
    public static function consume(string $jti, int $now): bool
    {
        foreach (FacturaloSsoBillete::all([Where::lt('expira', $now)]) as $old) {
            $old->delete();
        }
        $row = new FacturaloSsoBillete();
        if ($row->load($jti)) {
            return false;
        }
        $row->jti = $jti;
        $row->expira = $now + 300;
        return $row->save();
    }

    /** La empresa de la gestoria a la que pertenece este tenant (ajuste facturalo.sso_emp); vacia = nadie entra. */
    public static function tenantEmp(): string
    {
        return strtolower((string)\FacturaScripts\Core\Tools::settings('facturalo', 'sso_emp', ''));
    }

    /** Administrador activo cuyo correo coincide con el del billete; nunca se crea ni se enlaza otra cuenta. */
    public static function findAdmin(string $email): ?User
    {
        $email = strtolower(trim($email));
        if ('' === $email) {
            return null;
        }
        foreach ((new User())->all([Where::eq('enabled', true), Where::eq('admin', true)], [], 0, 0) as $u) {
            if (strtolower(trim((string)$u->email)) === $email) {
                return $u;
            }
        }
        return null;
    }

    /** Billete de orden de cuenta hacia el master (aud propio: no vale como billete de acceso). */
    public static function firmar(string $secret, array $datos, ?int $now = null): string
    {
        $now = $now ?? time();
        $b = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $r = bin2hex(random_bytes(16));
        $r[12] = '4';
        $r[16] = '89ab'[random_int(0, 3)];
        $jti = substr($r, 0, 8) . '-' . substr($r, 8, 4) . '-' . substr($r, 12, 4) . '-' . substr($r, 16, 4) . '-' . substr($r, 20);
        $p = $b(json_encode(['aud' => 'facturizate-cuenta', 'jti' => $jti, 'iat' => $now, 'exp' => $now + self::TTL] + $datos));
        return 'v1.' . $p . '.' . $b(hash_hmac('sha256', 'v1.' . $p, $secret, true));
    }

    private static function b64d(string $s): ?string
    {
        $r = base64_decode(strtr($s, '-_', '+/'), true);
        return false === $r ? null : $r;
    }
}
