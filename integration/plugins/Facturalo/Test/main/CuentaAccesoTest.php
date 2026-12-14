<?php
namespace FacturaScripts\Test\Plugins;

use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Plugins\Facturalo\Controller\RecuperarClave;
use FacturaScripts\Plugins\Facturalo\Lib\CuentaAcceso;
use FacturaScripts\Plugins\Facturalo\Lib\Sso;
use FacturaScripts\Plugins\Facturalo\Model\FacturaloCambioCorreo;
use PHPUnit\Framework\TestCase;

final class CuentaAccesoTest extends TestCase
{
    private const SECRET = 'secreto-de-prueba-de-al-menos-32-caracteres';
    private const EMP = '33333333-3333-4333-8333-333333333333';

    private ?string $siteUrl = null;

    protected function setUp(): void
    {
        putenv('FACTURALO_SSO_SECRET=' . self::SECRET);
        $this->siteUrl = (string)Tools::settings('default', 'site_url', '');
        Tools::settingsSet('default', 'site_url', 'https://acme.facturizate.com');
        Tools::settingsSet('facturalo', 'sso_emp', self::EMP);
    }

    protected function tearDown(): void
    {
        putenv('FACTURALO_SSO_SECRET');
        CuentaAcceso::$master = null;
        Tools::settingsSet('default', 'site_url', $this->siteUrl);
        Tools::settingsSet('facturalo', 'sso_emp', '');
    }

    private function usuario(string $nick, string $email, bool $admin = true): User
    {
        $u = new User();
        $u->nick = $nick;
        $u->email = $email;
        $u->admin = $admin;
        $this->assertTrue($u->setPassword('Prueba123'));
        $this->assertTrue($u->save());
        return $u;
    }

    private function pendiente(string $nick, string $nuevo): string
    {
        $token = bin2hex(random_bytes(32));
        $row = new FacturaloCambioCorreo();
        $row->tokenhash = RecuperarClave::hashToken($token);
        $row->nick = $nick;
        $row->nuevo = $nuevo;
        $row->expira = time() + 3600;
        $this->assertTrue($row->save());
        return $token;
    }

    public function testElBilleteHaciaElMasterNoValeComoBilleteDeAcceso(): void
    {
        $t = Sso::firmar(self::SECRET, ['emp' => self::EMP, 'antiguo' => 'a@x.test', 'nuevo' => 'b@x.test'], 1800000000);
        [$v, $p, $m] = explode('.', $t);
        $this->assertSame('v1', $v);
        $esperado = rtrim(strtr(base64_encode(hash_hmac('sha256', "v1.$p", self::SECRET, true)), '+/', '-_'), '=');
        $this->assertSame($esperado, $m);
        $d = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
        $this->assertSame('facturizate-cuenta', $d['aud']);
        $this->assertSame(1800000060, $d['exp']);
        $this->assertNull(Sso::verify(self::SECRET, $t, 1800000010));
    }

    public function testMasterOkCambiaElCorreoDelPanelYGastaElEnlace(): void
    {
        $u = $this->usuario('ca-ok', 'ca-ok@example.com');
        $token = $this->pendiente('ca-ok', 'ca-ok-nuevo@example.com');
        $visto = null;
        CuentaAcceso::$master = function (string $url, array $cuerpo) use (&$visto): int {
            $visto = [$url, $cuerpo];
            return 200;
        };
        $this->assertSame('ok', CuentaAcceso::confirmarCorreo($token));
        $this->assertStringEndsWith('/api/facturizate/cuenta/correo', $visto[0]);
        $this->assertStringStartsWith('v1.', $visto[1]['token']);
        $this->assertTrue($u->load('ca-ok'));
        $this->assertSame('ca-ok-nuevo@example.com', $u->email);
        $this->assertSame('invalido', CuentaAcceso::confirmarCorreo($token), 'un solo uso');
        $u->delete();
    }

    public function testSiFallaElMasterNoSeCambiaNadaYElEnlaceSigueVigente(): void
    {
        $u = $this->usuario('ca-caido', 'ca-caido@example.com');
        $token = $this->pendiente('ca-caido', 'ca-caido-nuevo@example.com');
        CuentaAcceso::$master = fn() => 0;
        $this->assertSame('reintentar', CuentaAcceso::confirmarCorreo($token));
        CuentaAcceso::$master = fn() => 503;
        $this->assertSame('reintentar', CuentaAcceso::confirmarCorreo($token));
        $this->assertTrue($u->load('ca-caido'));
        $this->assertSame('ca-caido@example.com', $u->email, 'el acceso por SSO sigue funcionando: panel y master coinciden');
        CuentaAcceso::$master = fn() => 200;
        $this->assertSame('ok', CuentaAcceso::confirmarCorreo($token), 'reintento con el mismo enlace');
        $u->delete();
    }

    public function testRechazoDelMasterDescartaElCambio(): void
    {
        $u = $this->usuario('ca-rech', 'ca-rech@example.com');
        $token = $this->pendiente('ca-rech', 'ca-rech-nuevo@example.com');
        CuentaAcceso::$master = fn() => 409;
        $this->assertSame('rechazado', CuentaAcceso::confirmarCorreo($token));
        $this->assertNull(CuentaAcceso::buscar($token));
        $this->assertTrue($u->load('ca-rech'));
        $this->assertSame('ca-rech@example.com', $u->email);
        $u->delete();
    }

    public function testCorreoYaUsadoYNoAdminNoPasan(): void
    {
        $a = $this->usuario('ca-a', 'ca-a@example.com');
        $b = $this->usuario('ca-b', 'ca-b@example.com', false);
        $llamado = false;
        CuentaAcceso::$master = function () use (&$llamado): int {
            $llamado = true;
            return 200;
        };
        $this->assertSame('ocupado', CuentaAcceso::confirmarCorreo($this->pendiente('ca-a', 'ca-b@example.com')));
        $this->assertSame('invalido', CuentaAcceso::confirmarCorreo($this->pendiente('ca-b', 'ca-b2@example.com')));
        $this->assertSame('correo', CuentaAcceso::solicitarCorreo($b, 'Prueba123', 'ca-b2@example.com'));
        $this->assertFalse($llamado, 'sin pasar los filtros locales no se molesta al master');
        $a->delete();
        $b->delete();
    }

    public function testCambiarClaveExigeLaActualYUnaNuevaValida(): void
    {
        $u = $this->usuario('ca-clave', 'ca-clave@example.com');
        $this->assertSame('clave', CuentaAcceso::cambiarClave($u, 'mala', 'Nueva12345', 'Nueva12345'));
        $this->assertSame('distintas', CuentaAcceso::cambiarClave($u, 'Prueba123', 'Nueva12345', 'Otra12345'));
        $this->assertSame('debil', CuentaAcceso::cambiarClave($u, 'Prueba123', 'corta', 'corta'));
        $this->assertNull(CuentaAcceso::cambiarClave($u, 'Prueba123', 'Nueva12345', 'Nueva12345'));
        $this->assertTrue($u->load('ca-clave'));
        $this->assertTrue($u->verifyPassword('Nueva12345'));
        $u->delete();
    }
}
