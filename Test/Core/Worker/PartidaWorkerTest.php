<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2026 Carlos Garcia Gomez <carlos@facturascripts.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace FacturaScripts\Test\Core\Worker;

use FacturaScripts\Core\Model\Asiento;
use FacturaScripts\Core\Model\Cuenta;
use FacturaScripts\Core\Model\Ejercicio;
use FacturaScripts\Core\Model\Partida;
use FacturaScripts\Core\Model\Subcuenta;
use FacturaScripts\Core\Model\WorkEvent;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Core\Worker\PartidaWorker;
use FacturaScripts\Core\WorkQueue;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

/**
 * Comprueba que PartidaWorker recalcula bien los saldos, que agrupa los eventos pendientes de una misma
 * subcuenta en un solo recálculo y que la lectura por bloques no se salta ni repite partidas.
 *
 * @covers \FacturaScripts\Core\Worker\PartidaWorker
 * @covers \FacturaScripts\Core\Worker\CuentaWorker
 * @covers \FacturaScripts\Core\Template\WorkerClass
 */
final class PartidaWorkerTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;

    /** @var string Código de la cuenta de pruebas. */
    const CODCUENTA = '9997';

    /** @var Asiento[] Asientos creados en cada test, para eliminarlos al terminar. */
    private $asientos = [];

    /** @var Cuenta|null Cuenta de pruebas. */
    private $cuenta;

    /** @var Ejercicio|null Ejercicio en el que se crean los asientos. */
    private $ejercicio;

    /** @var Subcuenta[] Subcuentas de pruebas. */
    private $subcuentas = [];

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
        self::installAccountingPlan();
    }

    public function testDoesNotMergeWhenOtherWorkerListens(): void
    {
        // otro worker escucha también el guardado de partidas
        WorkQueue::addWorker('TestWorker', 'Model.Partida.Save');

        $subcuenta = $this->subcuentas[0];
        $this->createEntry(0, [[$subcuenta, 10, 0]]);
        $this->createEntry(1, [[$subcuenta, 20, 0]]);
        $this->assertEquals(2, $this->countPending('Model.Partida.Save', $subcuenta->idsubcuenta));

        // al procesar el primer evento, el segundo sigue pendiente para que lo reciba el otro worker
        $this->assertTrue(WorkQueue::run(), 'cant-run-queue');
        $this->assertEquals(1, $this->countPending('Model.Partida.Save', $subcuenta->idsubcuenta));

        $this->runQueue();
        $this->assertBalances($subcuenta, [10.0, 30.0], 30.0, 0.0);
    }

    public function testMergesPendingEventsOfSameSubaccount(): void
    {
        $subcuenta = $this->subcuentas[0];
        $otra = $this->subcuentas[1];

        // creamos tres asientos en orden distinto al de sus fechas, cada uno con una partida en cada subcuenta
        $this->createEntry(2, [[$subcuenta, 30, 0], [$otra, 0, 30]]);
        $this->createEntry(0, [[$subcuenta, 10, 0], [$otra, 0, 10]]);
        $this->createEntry(1, [[$subcuenta, 0, 5], [$otra, 5, 0]]);

        // hay tres eventos pendientes por subcuenta
        $this->assertEquals(3, $this->countPending('Model.Partida.Save', $subcuenta->idsubcuenta));
        $this->assertEquals(3, $this->countPending('Model.Partida.Save', $otra->idsubcuenta));

        // al procesar el primer evento se marcan como realizados los demás de su subcuenta
        $this->assertTrue(WorkQueue::run(), 'cant-run-queue');
        $this->assertEquals(0, $this->countPending('Model.Partida.Save', $subcuenta->idsubcuenta));
        $this->assertEquals(3, $this->countPending('Model.Partida.Save', $otra->idsubcuenta));

        // los eventos agrupados figuran como hechos por PartidaWorker
        foreach ($this->getEvents('Model.Partida.Save', $subcuenta->idsubcuenta) as $event) {
            $this->assertTrue($event->done, 'event-not-done');
            $this->assertEquals('PartidaWorker', $event->worker_list);
        }

        // procesamos el resto de la cola: solo debe quedar un recálculo por subcuenta y otro por cuenta
        $runs = $this->runQueue();
        $this->assertLessThanOrEqual(3, $runs, 'too-many-queue-runs');

        // comprobamos los saldos de las partidas, en orden de fecha
        $this->assertBalances($subcuenta, [10.0, 5.0, 35.0], 40.0, 5.0);
        $this->assertBalances($otra, [-10.0, -5.0, -35.0], 5.0, 40.0);

        // y los totales de la cuenta
        $this->assertTrue($this->cuenta->load($this->cuenta->idcuenta));
        $this->assertEquals(45.0, $this->cuenta->debe, 'bad-account-debe');
        $this->assertEquals(45.0, $this->cuenta->haber, 'bad-account-haber');
        $this->assertEquals(0.0, $this->cuenta->saldo, 'bad-account-saldo');
    }

    public function testReadsAllEntriesInBlocks(): void
    {
        $subcuenta = $this->subcuentas[0];

        // varias partidas con la misma fecha, el mismo asiento y en distinto orden de creación
        $this->createEntry(1, [[$subcuenta, 1, 0], [$subcuenta, 2, 0]]);
        $this->createEntry(0, [[$subcuenta, 4, 0]]);
        $this->createEntry(1, [[$subcuenta, 8, 0], [$subcuenta, 0, 16]]);
        $this->createEntry(2, [[$subcuenta, 32, 0]]);

        // ejecutamos el worker con bloques de 2 partidas
        $event = new WorkEvent();
        $event->name = 'Model.Partida.Save';
        $event->setParams(['idsubcuenta' => $subcuenta->idsubcuenta]);
        $worker = new class () extends PartidaWorker {
            const LIMIT = 2;
        };
        $this->assertTrue($worker->run($event));

        // orden esperado: 4 (día 0), 1, 2 (día 1, primer asiento), 8, -16 (día 1, segundo asiento), 32 (día 2)
        $this->assertBalances($subcuenta, [4.0, 5.0, 7.0, 15.0, -1.0, 31.0], 47.0, 16.0);
    }

    /**
     * Comprueba los saldos acumulados de las partidas de la subcuenta (ordenadas por fecha, número e id)
     * y sus totales.
     */
    private function assertBalances(Subcuenta $subcuenta, array $saldos, float $debe, float $haber): void
    {
        $partidas = [];
        foreach ($this->asientos as $asiento) {
            foreach ($asiento->getLines() as $line) {
                if ($line->idsubcuenta == $subcuenta->idsubcuenta) {
                    $partidas[] = ['fecha' => strtotime($asiento->fecha), 'numero' => $asiento->numero, 'partida' => $line];
                }
            }
        }
        usort($partidas, function ($a, $b) {
            return [$a['fecha'], $a['numero'], $a['partida']->idpartida]
                <=> [$b['fecha'], $b['numero'], $b['partida']->idpartida];
        });

        $this->assertCount(count($saldos), $partidas, 'bad-partidas-count');
        foreach ($partidas as $num => $item) {
            $this->assertEquals($saldos[$num], $item['partida']->saldo, 'bad-partida-saldo-' . $num);
        }

        $this->assertTrue($subcuenta->load($subcuenta->idsubcuenta));
        $this->assertEquals($debe, $subcuenta->debe, 'bad-subaccount-debe');
        $this->assertEquals($haber, $subcuenta->haber, 'bad-subaccount-haber');
        $this->assertEquals($debe - $haber, $subcuenta->saldo, 'bad-subaccount-saldo');
    }

    /** Cuenta los eventos pendientes del nombre indicado para la subcuenta. */
    private function countPending(string $name, int $idsubcuenta): int
    {
        $count = 0;
        foreach ($this->getEvents($name, $idsubcuenta) as $event) {
            if (false === (bool)$event->done) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Crea un asiento con fecha igual al inicio del ejercicio más $day días y las partidas indicadas.
     *
     * @param int $day
     * @param array $lines lista de [subcuenta, debe, haber]
     */
    private function createEntry(int $day, array $lines): void
    {
        $asiento = new Asiento();
        $asiento->concepto = 'Test PartidaWorker';
        $asiento->fecha = date('d-m-Y', strtotime($this->ejercicio->fechainicio . ' +' . $day . ' days'));
        $this->assertTrue($asiento->save(), 'cant-save-asiento');
        $this->asientos[] = $asiento;

        foreach ($lines as [$subcuenta, $debe, $haber]) {
            $partida = new Partida();
            $partida->idasiento = $asiento->idasiento;
            $partida->codsubcuenta = $subcuenta->codsubcuenta;
            $partida->idsubcuenta = $subcuenta->idsubcuenta;
            $partida->concepto = 'Test PartidaWorker';
            $partida->debe = $debe;
            $partida->haber = $haber;
            $this->assertTrue($partida->save(), 'cant-save-partida');
        }
    }

    private function deleteAllEvents(): void
    {
        foreach (WorkEvent::all([], [], 0, 0) as $event) {
            $event->delete();
        }
    }

    /**
     * Devuelve los eventos del nombre indicado para la subcuenta.
     *
     * @return WorkEvent[]
     */
    private function getEvents(string $name, int $idsubcuenta): array
    {
        $list = [];
        foreach (WorkEvent::all([Where::eq('name', $name)], ['id' => 'ASC'], 0, 0) as $event) {
            if ($event->param('idsubcuenta') == $idsubcuenta) {
                $list[] = $event;
            }
        }

        return $list;
    }

    /** Registra los workers contables igual que el Kernel. */
    private function registerAccountingWorkers(): void
    {
        WorkQueue::clear();
        WorkQueue::addWorker('CuentaWorker', 'Model.Cuenta.Delete');
        WorkQueue::addWorker('CuentaWorker', 'Model.Cuenta.Update');
        WorkQueue::addWorker('CuentaWorker', 'Model.Subcuenta.Delete');
        WorkQueue::addWorker('CuentaWorker', 'Model.Subcuenta.Update');
        WorkQueue::addWorker('PartidaWorker', 'Model.Partida.Delete');
        WorkQueue::addWorker('PartidaWorker', 'Model.Partida.Save');
    }

    /** Procesa la cola hasta vaciarla y devuelve el número de eventos ejecutados. */
    private function runQueue(): int
    {
        $runs = 0;
        while (WorkQueue::run()) {
            $runs++;
            $this->assertLessThan(50, $runs, 'queue-never-ends');
        }

        return $runs;
    }

    protected function setUp(): void
    {
        $this->deleteAllEvents();
        $this->registerAccountingWorkers();

        // obtenemos (o creamos) el ejercicio abierto de la fecha actual
        $this->ejercicio = new Ejercicio();
        $this->ejercicio->idempresa = Tools::settings('default', 'idempresa');
        $this->assertTrue($this->ejercicio->loadFromDate(date('d-m-Y')), 'exercise-not-found');

        // creamos la cuenta y las subcuentas de pruebas
        $this->cuenta = new Cuenta();
        $this->cuenta->codcuenta = self::CODCUENTA;
        $this->cuenta->codejercicio = $this->ejercicio->codejercicio;
        $this->cuenta->descripcion = 'Test PartidaWorker';
        $this->assertTrue($this->cuenta->save(), 'cant-save-account');

        foreach (['.1', '.2'] as $suffix) {
            $subcuenta = new Subcuenta();
            $subcuenta->codcuenta = $this->cuenta->codcuenta;
            $subcuenta->codejercicio = $this->ejercicio->codejercicio;
            $subcuenta->codsubcuenta = $this->cuenta->codcuenta . $suffix;
            $subcuenta->descripcion = 'Test PartidaWorker ' . $suffix;
            $this->assertTrue($subcuenta->save(), 'cant-save-subaccount');
            $this->subcuentas[] = $subcuenta;
        }

        // descartamos los eventos de la creación de la cuenta y las subcuentas
        $this->deleteAllEvents();
    }

    protected function tearDown(): void
    {
        foreach ($this->asientos as $asiento) {
            $asiento->delete();
        }
        $this->asientos = [];

        foreach ($this->subcuentas as $subcuenta) {
            $subcuenta->delete();
        }
        $this->subcuentas = [];

        $this->cuenta->delete();

        $this->deleteAllEvents();
        WorkQueue::clear();
        $this->logErrors();
    }
}
