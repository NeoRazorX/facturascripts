<?php
namespace FacturaScripts\Test\Plugins;

use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\Facturalo\Lib\EstadoCorreo;
use PHPUnit\Framework\TestCase;

/** Necesita base de datos (ajustes). */
final class EstadoCorreoTest extends TestCase
{
    public function testMailLocalEsRojoYNuncaExponeLaClave(): void
    {
        $antes = [Tools::settings('email', 'mailer'), Tools::settings('email', 'password')];
        Tools::settingsSet('email', 'mailer', 'mail');
        Tools::settingsSet('email', 'password', 'secreto-test');
        Tools::settingsSave();

        $r = EstadoCorreo::resumen();
        $this->assertSame('rojo', $r['nivel']);
        $this->assertNotEmpty($r['avisos']);
        $this->assertStringNotContainsString('secreto-test', json_encode($r));
        $this->assertFalse(EstadoCorreo::probarConexion()['ok'], 'sin SMTP no hay nada que probar');

        Tools::settingsSet('email', 'mailer', $antes[0]);
        Tools::settingsSet('email', 'password', $antes[1]);
        Tools::settingsSave();
    }

    public function testDominioInvalido(): void
    {
        $this->assertFalse(EstadoCorreo::comprobarDominio('no es un dominio')['dominio']['ok']);
    }

    public function testEnviarPruebaRechazaDireccionInvalida(): void
    {
        $this->assertFalse(EstadoCorreo::enviarPrueba('no-es-correo')['ok']);
    }
}
