<?php
namespace FacturaScripts\Test\Plugins;

use PHPUnit\Framework\TestCase;

final class PersonaContactoTest extends TestCase
{
    public function testLaVistaSoloPideLosDatosDeLaPersona(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 2) . '/XMLView/EditPersonaContacto.xml');
        $campos = [];
        foreach ($xml->xpath('//widget') as $w) {
            $campos[] = (string)$w['fieldname'];
        }
        $this->assertSame(['idcontacto', 'codcliente', 'nombre', 'apellidos', 'email', 'telefono1', 'cargo'], $campos);
    }
}
