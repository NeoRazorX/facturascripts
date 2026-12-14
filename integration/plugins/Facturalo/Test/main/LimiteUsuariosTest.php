<?php
namespace FacturaScripts\Test\Plugins;

use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Plugins\Facturalo\Lib\LimiteUsuarios;
use PHPUnit\Framework\TestCase;

/** Necesita base de datos (infraestructura de tests de plugins). */
final class LimiteUsuariosTest extends TestCase
{
    public function testEmailUnicoAlCrearYAlCambiar(): void
    {
        $a = new User();
        $a->nick = 'tlimite_a';
        $a->email = 'limite-a@example.test';
        $a->setPassword('Prueba-123456');
        $this->assertTrue($a->save());

        $b = new User();
        $b->nick = 'tlimite_b';
        $b->email = 'LIMITE-A@example.test';
        $b->setPassword('Prueba-123456');
        $this->assertFalse($b->save(), 'mismo email con otras mayúsculas: se rechaza');

        $b->email = 'limite-b@example.test';
        $this->assertTrue($b->save());
        $b->email = 'limite-a@example.test';
        $this->assertFalse($b->save(), 'cambiar a un email ya usado: se rechaza');

        $this->assertFalse(LimiteUsuarios::emailRepetido('tlimite_a', 'limite-a@example.test'), 'su propio email no cuenta');
        $this->assertTrue(LimiteUsuarios::emailRepetido('otro', 'limite-a@example.test'));
        $this->assertFalse(LimiteUsuarios::emailRepetido('otro', ''), 'sin email no hay conflicto');

        $a->delete();
        $b->delete();
    }

    public function testSinLimiteNoBloquea(): void
    {
        if (!defined('FS_USER_LIMIT')) {
            $this->assertSame(0, LimiteUsuarios::limite());
            $this->assertFalse(LimiteUsuarios::alcanzado());
        } else {
            $this->markTestSkipped('user_limit definido en este entorno');
        }
    }
}
