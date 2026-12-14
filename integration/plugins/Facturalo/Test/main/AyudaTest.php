<?php
namespace FacturaScripts\Test\Plugins;

use FacturaScripts\Plugins\Facturalo\Lib\Ayuda;
use PHPUnit\Framework\TestCase;

final class AyudaTest extends TestCase
{
    private const SECRETO = 'secreto-de-prueba-de-al-menos-32-caracteres';
    private const TENANT = '11111111-1111-4111-8111-111111111111';

    public function testFirmaCoincideConElVector(): void
    {
        $clave = hash('sha256', 'ayuda-v1|' . self::SECRETO, true);
        $cuerpo = '{"pregunta":"¿Cómo creo una factura?"}';
        $this->assertSame('ffef7bcc8e9058c0c83d1e0809c1547963b021651c34e231f6ae30da0b73ae73', hash('sha256', $cuerpo));
        $this->assertSame('08ee4a150aa7f4fcd237b7dde08687344acb3703ecf93f02c9626e697f36d5b4',
            Ayuda::firma($clave, 1800000000, self::TENANT, 'ana', 'admin', 'preguntar', $cuerpo));
    }

    /** Vector publicado por Teleco en docs/ayuda/API-TENANTS.md (PR #496): el mismo calculo debe dar la misma firma. */
    public function testFirmaCoincideConElVectorDeTeleco(): void
    {
        $clave = hash('sha256', 'ayuda-v1|secreto-ficticio-de-prueba-0123456789abcdef', true);
        $this->assertSame('c0fbbede92192f2c436c3d81d6205d5ac2170b9099407f9ad28d8b7c975f8bc3', bin2hex($clave));
        $cuerpo = Ayuda::cuerpo('preguntar', ['pregunta' => '¿Cómo anulo una factura?']);
        $this->assertSame('22e191146effc0777214018c12e9c17c01c5a2acd1c77e3a716ff5744ff43ea8', hash('sha256', (string)$cuerpo));
        $this->assertSame('f22d2074ff290c5c59992ebbadd373de71d3025eff5a64917df774e5f3e4b4c2',
            Ayuda::firma($clave, 1796385600, '3f1c2b4a-9d8e-4f10-8a2b-6c5d4e3f2a1b', 'maria.lopez', 'admin', 'preguntar', (string)$cuerpo));
    }

    public function testElNickSigueElAlfabetoDeTeleco(): void
    {
        putenv('FACTURALO_SSO_SECRET=' . self::SECRETO);
        // con un nick invalido no se llama a nadie (devuelve null antes de la red)
        foreach (['', 'con espacio', 'ñandú', str_repeat('a', 51), "a\nb"] as $nick) {
            $this->assertNull(Ayuda::llamar('indice', '{}', $nick, 'admin'));
        }
        putenv('FACTURALO_SSO_SECRET');
    }

    public function testLaFirmaCambiaConCadaCampo(): void
    {
        $clave = hash('sha256', 'ayuda-v1|' . self::SECRETO, true);
        $base = Ayuda::firma($clave, 1800000000, self::TENANT, 'ana', 'admin', 'preguntar', '{}');
        foreach ([
            Ayuda::firma($clave, 1800000001, self::TENANT, 'ana', 'admin', 'preguntar', '{}'),
            Ayuda::firma($clave, 1800000000, '22222222-2222-4222-8222-222222222222', 'ana', 'admin', 'preguntar', '{}'),
            Ayuda::firma($clave, 1800000000, self::TENANT, 'luis', 'admin', 'preguntar', '{}'),
            Ayuda::firma($clave, 1800000000, self::TENANT, 'ana', 'usuario', 'preguntar', '{}'),
            Ayuda::firma($clave, 1800000000, self::TENANT, 'ana', 'admin', 'buscar', '{}'),
            Ayuda::firma($clave, 1800000000, self::TENANT, 'ana', 'admin', 'preguntar', '{"x":1}'),
            Ayuda::firma(hash('sha256', 'otra', true), 1800000000, self::TENANT, 'ana', 'admin', 'preguntar', '{}'),
        ] as $otra) {
            $this->assertNotSame($base, $otra);
        }
    }

    public function testCuerpoValidaCadaAccion(): void
    {
        $this->assertSame('{}', Ayuda::cuerpo('indice', []));
        $this->assertSame('{"ancla":"crear-una-factura"}', Ayuda::cuerpo('seccion', ['ancla' => 'crear-una-factura']));
        $this->assertSame('{"q":"iva"}', Ayuda::cuerpo('buscar', ['q' => ' iva ']));
        $this->assertSame('{"pregunta":"¿Cómo creo una factura?"}', Ayuda::cuerpo('preguntar', ['pregunta' => '¿Cómo creo una factura?']));
    }

    public function testCuerpoRechazaLoInvalido(): void
    {
        $this->assertNull(Ayuda::cuerpo('desconocida', []));
        $this->assertNull(Ayuda::cuerpo('seccion', ['ancla' => 'Con Mayúsculas']));
        $this->assertNull(Ayuda::cuerpo('seccion', ['ancla' => '../etc']));
        $this->assertNull(Ayuda::cuerpo('buscar', ['q' => '']));
        $this->assertNull(Ayuda::cuerpo('preguntar', ['pregunta' => str_repeat('a', 301)]));
        $this->assertNull(Ayuda::cuerpo('preguntar', ['pregunta' => ['x']]));
        $this->assertSame('{"pregunta":"a b"}', Ayuda::cuerpo('preguntar', ['pregunta' => "a\r\nb"]), 'los saltos de linea se aplanan');
    }

    public function testSinSecretoLaAyudaEstaApagada(): void
    {
        putenv('FACTURALO_SSO_SECRET');
        $this->assertNull(Ayuda::clave());
        $this->assertNull(Ayuda::llamar('indice', '{}', 'ana', 'admin'));
        putenv('FACTURALO_SSO_SECRET=' . self::SECRETO);
        $this->assertNotNull(Ayuda::clave());
        putenv('FACTURALO_SSO_SECRET');
    }

    public function testLaBaseNoAceptaUrlsInseguras(): void
    {
        putenv('FACTURALO_AYUDA_URL=http://ajeno.example/x');
        $this->assertSame(Ayuda::DEFECTO, Ayuda::base());
        putenv('FACTURALO_AYUDA_URL=http://127.0.0.1:3000/api/tenant/ayuda');
        $this->assertSame('http://127.0.0.1:3000/api/tenant/ayuda', Ayuda::base());
        putenv('FACTURALO_AYUDA_URL');
        $this->assertSame(Ayuda::DEFECTO, Ayuda::base());
    }
}
