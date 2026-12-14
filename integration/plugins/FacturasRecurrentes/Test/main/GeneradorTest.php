<?php
namespace FacturaScripts\Test\Plugins;

use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\FacturaCliente;
use FacturaScripts\Dinamic\Model\Retencion;
use FacturaScripts\Plugins\FacturasRecurrentes\Lib\Generador;
use FacturaScripts\Plugins\FacturasRecurrentes\Model\Recurrente;
use FacturaScripts\Plugins\FacturasRecurrentes\Model\RecurrenteHistorial;
use FacturaScripts\Plugins\FacturasRecurrentes\Model\RecurrenteLinea;
use PHPUnit\Framework\TestCase;

/** Necesita base de datos (infraestructura de tests de plugins). */
final class GeneradorTest extends TestCase
{
    public function testIdempotenteYAvanzaLaFecha(): void
    {
        $c = new Cliente();
        $c->nombre = $c->razonsocial = 'Cliente recurrente test';
        $this->assertTrue($c->save());

        $r = new Recurrente();
        $r->nombre = 'test';
        $r->codcliente = $c->codcliente;
        $r->unidad = 'meses';
        $r->fecha_inicio = date('d-m-Y', strtotime('-1 day'));
        $this->assertTrue($r->save());

        $l = new RecurrenteLinea();
        $l->idrecurrente = $r->idrecurrente;
        $l->descripcion = 'Cuota';
        $l->pvpunitario = 100;
        $this->assertTrue($l->save());

        $hoy = date('Y-m-d');
        $this->assertSame(1, Generador::procesar($hoy));
        $this->assertSame(0, Generador::procesar($hoy), 'segunda pasada: no duplica');
        $this->assertSame(1, FacturaCliente::count([Where::eq('codcliente', $c->codcliente)]));
        $this->assertSame(1, RecurrenteHistorial::count([Where::eq('idrecurrente', $r->idrecurrente), Where::eq('estado', 'ok')]));

        $r->loadFromCode($r->idrecurrente);
        $this->assertGreaterThan($hoy, date('Y-m-d', strtotime($r->proxima)));

        foreach (FacturaCliente::all([Where::eq('codcliente', $c->codcliente)]) as $f) {
            $f->delete();
        }
        RecurrenteLinea::deleteWhere([Where::eq('idrecurrente', $r->idrecurrente)]);
        RecurrenteHistorial::deleteWhere([Where::eq('idrecurrente', $r->idrecurrente)]);
        $r->delete();
        $c->delete();
    }

    /** @dataProvider retencionProvider */
    public function testAplicaLaRetencion(?float $porcentaje, float $irpfEsperado): void
    {
        $codret = null;
        if (null !== $porcentaje) {
            $ret = new Retencion();
            $ret->codretencion = 'RT' . (int)$porcentaje;
            $ret->descripcion = 'Retención test ' . $porcentaje;
            $ret->porcentaje = $porcentaje;
            $this->assertTrue($ret->save());
            $codret = $ret->codretencion;
        }

        $c = new Cliente();
        $c->nombre = $c->razonsocial = 'Cliente retención test';
        $this->assertTrue($c->save());

        $r = new Recurrente();
        $r->nombre = 'test irpf';
        $r->codcliente = $c->codcliente;
        $r->codretencion = $codret;
        $r->fecha_inicio = date('d-m-Y', strtotime('-1 day'));
        $this->assertTrue($r->save());

        $l = new RecurrenteLinea();
        $l->idrecurrente = $r->idrecurrente;
        $l->descripcion = 'Honorarios';
        $l->pvpunitario = 1000;
        $this->assertTrue($l->save());

        $this->assertSame(1, Generador::procesar(date('Y-m-d')));

        $f = FacturaCliente::all([Where::eq('codcliente', $c->codcliente)])[0];
        $this->assertEquals($irpfEsperado, $f->irpf);
        $this->assertEquals(round(1000 * $irpfEsperado / 100, 2), $f->totalirpf);
        // total = neto + IVA - IRPF, igual que una factura manual
        $this->assertEquals(round($f->neto + $f->totaliva - $f->totalirpf, 2), $f->total);
        foreach ($f->getLines() as $linea) {
            $this->assertEquals($irpfEsperado, $linea->irpf);
            $this->assertSame($codret, $linea->codretencion ?: null);
        }

        $f->delete();
        RecurrenteLinea::deleteWhere([Where::eq('idrecurrente', $r->idrecurrente)]);
        RecurrenteHistorial::deleteWhere([Where::eq('idrecurrente', $r->idrecurrente)]);
        $r->delete();
        $c->delete();
        if ($codret) {
            $ret->delete();
        }
    }

    public static function retencionProvider(): array
    {
        return ['15 por ciento' => [15.0, 15.0], '7 por ciento' => [7.0, 7.0], 'sin retención' => [null, 0.0]];
    }
}
