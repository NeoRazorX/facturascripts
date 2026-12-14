<?php
namespace FacturaScripts\Test\Plugins;

use FacturaScripts\Plugins\Facturalo\Lib\Sso;
use FacturaScripts\Plugins\Facturalo\Model\FacturaloSsoBillete;
use PHPUnit\Framework\TestCase;

final class SsoTest extends TestCase
{
    private const SECRET = 'secreto-de-prueba-de-al-menos-32-caracteres';
    private const UUID1 = '11111111-1111-4111-8111-111111111111';
    private const UUID2 = '22222222-2222-4222-8222-222222222222';
    private const UUID3 = '33333333-3333-4333-8333-333333333333';

    private function ticket(array $over = [], string $secret = self::SECRET, int $now = 1800000000): string
    {
        $d = array_merge(['aud' => 'facturalo', 'jti' => self::UUID1, 'iat' => $now, 'exp' => $now + 60, 'sub' => self::UUID2,
            'emp' => self::UUID3, 'email' => 'admin@cliente.test', 'nombre' => 'Ana', 'empn' => 'Cliente SL', 'rol' => 'admin'], $over);
        $p = rtrim(strtr(base64_encode(json_encode($d)), '+/', '-_'), '=');
        $m = rtrim(strtr(base64_encode(hash_hmac('sha256', "v1.$p", $secret, true)), '+/', '-_'), '=');
        return "v1.$p.$m";
    }

    public function testBilleteValido(): void
    {
        $d = Sso::verify(self::SECRET, $this->ticket(), 1800000010);
        $this->assertSame('admin@cliente.test', $d['email']);
    }

    public function testRechazaFirmaMalaCaducadoYDestinatarioAjeno(): void
    {
        $now = 1800000010;
        $this->assertNull(Sso::verify(self::SECRET, $this->ticket([], 'otro-secreto-distinto-de-32-caracteres!!'), $now));
        $this->assertNull(Sso::verify(self::SECRET, $this->ticket(), $now + 120), 'caducado');
        $this->assertNull(Sso::verify(self::SECRET, $this->ticket(['aud' => 'otro']), $now));
        $this->assertNull(Sso::verify(self::SECRET, $this->ticket(['exp' => 1800000000 + 3600]), $now), 'vida mayor de 60 s');
        $this->assertNull(Sso::verify(self::SECRET, $this->ticket(['rol' => 'root']), $now));
        $this->assertNull(Sso::verify(self::SECRET, $this->ticket(['jti' => 'no-uuid']), $now));
        $this->assertNull(Sso::verify(self::SECRET, 'basura', $now));
        $this->assertNull(Sso::verify(self::SECRET, str_replace('v1.', 'v2.', $this->ticket()), $now));
        $this->assertNull(Sso::verify(self::SECRET, $this->ticket() . '.x', $now));
    }

    public function testUnSoloUso(): void
    {
        $jti = '44444444-4444-4444-8444-' . substr(md5((string)microtime(true)), 0, 12);
        $this->assertTrue(Sso::consume($jti, time()));
        $this->assertFalse(Sso::consume($jti, time()));
        $row = new FacturaloSsoBillete();
        if ($row->load($jti)) {
            $row->delete();
        }
    }

    public function testSinSecretoLargoEstaApagado(): void
    {
        putenv('FACTURALO_SSO_SECRET=corto');
        $this->assertNull(Sso::secret());
        putenv('FACTURALO_SSO_SECRET=' . self::SECRET);
        $this->assertSame(self::SECRET, Sso::secret());
        putenv('FACTURALO_SSO_SECRET');
    }

    public function testCorreoVacioNoEncuentraAdministrador(): void
    {
        $this->assertNull(Sso::findAdmin(''));
        $this->assertNull(Sso::findAdmin('nadie-' . uniqid() . '@no-existe.test'));
    }
}
