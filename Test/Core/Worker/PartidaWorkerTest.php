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

use FacturaScripts\Core\Base\DataBase;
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
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class PartidaWorkerTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var Cuenta */
    private $account;

    /** @var Asiento[] */
    private $entries = [];

    /** @var Ejercicio */
    private $exercise;

    /** @var Subcuenta */
    private $counterpart;

    /** @var Subcuenta */
    private $subaccount;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
        self::installAccountingPlan();
        self::removeTaxRegularization();
    }

    public function testRecalculateFromEntryDate(): void
    {
        // creamos un asiento el primer día del ejercicio y otro el último
        $first = $this->createEntry($this->exercise->fechainicio, [100]);
        $last = $this->createEntry($this->exercise->fechafin, [50, 25]);

        // procesamos el evento de la primera partida: se calculan todos los saldos
        $worker = new PartidaWorker();
        $this->assertTrue($worker->run($this->getEvent('Model.Partida.Save', $first[0])));
        $this->assertSaldos([100, 150, 175], array_merge($first, $last));

        // la subcuenta tiene los totales
        $this->assertTrue($this->subaccount->reload());
        $this->assertEquals(175, $this->subaccount->debe);
        $this->assertEquals(0, $this->subaccount->haber);
        $this->assertEquals(175, $this->subaccount->saldo);

        // alteramos los saldos y procesamos el evento de una partida del último asiento: se recalcula
        // desde su fecha a partir de la suma de las anteriores, sin tocar las partidas previas
        $this->setSaldo($first[0], 999);
        $this->setSaldo($last[1], 888);
        $this->assertTrue($worker->run($this->getEvent('Model.Partida.Save', $last[0])));
        $this->assertSaldos([999, 150, 175], array_merge($first, $last));

        // al procesar el evento de la primera partida se corrige su saldo
        $this->assertTrue($worker->run($this->getEvent('Model.Partida.Save', $first[0])));
        $this->assertSaldos([100, 150, 175], array_merge($first, $last));
    }

    public function testRecalculateAllWithoutEntry(): void
    {
        $first = $this->createEntry($this->exercise->fechainicio, [100]);
        $last = $this->createEntry($this->exercise->fechafin, [50]);

        // si el asiento del evento ya no existe, no hay fecha y se recalcula la subcuenta completa
        $this->setSaldo($first[0], 999);
        $event = $this->getEvent('Model.Partida.Delete', $last[0]);
        $event->setParams(['idasiento' => 0, 'idsubcuenta' => $this->subaccount->idsubcuenta]);
        $worker = new PartidaWorker();
        $this->assertTrue($worker->run($event));
        $this->assertSaldos([100, 150], array_merge($first, $last));
    }

    public function testRecalculateAfterDelete(): void
    {
        $first = $this->createEntry($this->exercise->fechainicio, [100, 30]);
        $last = $this->createEntry($this->exercise->fechafin, [50]);
        $worker = new PartidaWorker();
        $this->assertTrue($worker->run($this->getEvent('Model.Partida.Save', $first[0])));
        $this->assertSaldos([100, 130, 180], array_merge($first, $last));

        // eliminamos una partida del primer asiento y procesamos su evento
        $event = $this->getEvent('Model.Partida.Delete', $first[0]);
        $this->assertTrue($first[0]->delete(), 'cant-delete-line');
        $this->assertTrue($worker->run($event));
        $this->assertSaldos([30, 80], [$first[1], $last[0]]);

        $this->assertTrue($this->subaccount->reload());
        $this->assertEquals(80, $this->subaccount->debe);
        $this->assertEquals(80, $this->subaccount->saldo);
    }

    public function testReadByBlocks(): void
    {
        // creamos varias partidas en el mismo asiento y la misma fecha, y leemos de 2 en 2
        $first = $this->createEntry($this->exercise->fechainicio, [1, 2, 3, 4, 5]);
        $same = $this->createEntry($this->exercise->fechainicio, [6, 7]);
        $last = $this->createEntry($this->exercise->fechafin, [8]);

        $worker = new class extends PartidaWorker {
            const PAGE_SIZE = 2;
        };
        $this->assertTrue($worker->run($this->getEvent('Model.Partida.Save', $first[0])));
        $this->assertSaldos([1, 3, 6, 10, 15, 21, 28, 36], array_merge($first, $same, $last));
    }

    public function testRecalculateEventWithDate(): void
    {
        $first = $this->createEntry($this->exercise->fechainicio, [100]);
        $last = $this->createEntry($this->exercise->fechafin, [50]);
        $this->setSaldo($first[0], 999);

        // el evento de recálculo con fecha solo recalcula desde esa fecha
        $event = new WorkEvent();
        $event->name = Asiento::RECALCULATE_EVENT;
        $event->value = (string)$this->subaccount->idsubcuenta;
        $event->setParams(['fecha' => $this->exercise->fechafin, 'idsubcuenta' => $this->subaccount->idsubcuenta]);
        $worker = new PartidaWorker();
        $this->assertTrue($worker->run($event));
        $this->assertSaldos([999, 150], array_merge($first, $last));

        // con la fecha del primer asiento, lo recalcula todo
        $event->setParams(['fecha' => $this->exercise->fechainicio, 'idsubcuenta' => $this->subaccount->idsubcuenta]);
        $this->assertTrue($worker->run($event));
        $this->assertSaldos([100, 150], array_merge($first, $last));
    }

    public function testEntryDateChangeSendsRecalculate(): void
    {
        $this->registerWorker();

        // el primer asiento creado es el último día y el segundo, el primero
        $late = $this->createEntry($this->exercise->fechafin, [100]);
        $early = $this->createEntry($this->exercise->fechainicio, [50]);
        $worker = new PartidaWorker();
        $this->assertTrue($worker->run($this->getEvent('Model.Partida.Save', $early[0])));
        $this->assertSaldos([50, 150], array_merge($early, $late));
        $this->assertEmpty($this->getRecalculateEvents(), 'unexpected-recalculate-events');

        // pasamos el segundo asiento al último día: ahora va detrás del primero, por número
        $entry = $this->entries[1];
        $entry->fecha = $this->exercise->fechafin;
        $this->assertTrue($entry->save(), 'cant-change-entry-date');

        // se ha enviado el recálculo de las dos subcuentas desde la fecha más antigua
        $events = $this->getRecalculateEvents();
        $this->assertCount(1, $events, 'recalculate-event-not-sent');
        $this->assertEquals(
            strtotime($this->exercise->fechainicio),
            strtotime($events[0]->param('fecha')),
            'bad-recalculate-date'
        );
        $this->assertCount(1, $this->getRecalculateEvents($this->counterpart), 'counterpart-event-not-sent');

        // al procesarlo, los saldos siguen el nuevo orden
        $this->assertTrue($worker->run($events[0]));
        $this->assertSaldos([100, 150], array_merge($late, $early));
    }

    public function testRenumberSendsRecalculate(): void
    {
        $this->registerWorker();

        // creamos dos asientos el mismo día y ponemos al primero un número mayor que el del segundo
        $first = $this->createEntry($this->exercise->fechafin, [100]);
        $second = $this->createEntry($this->exercise->fechafin, [50]);
        $db = new DataBase();
        $sql = 'UPDATE ' . Asiento::tableName() . ' SET numero = 99999999'
            . ' WHERE idasiento = ' . $db->var2str($this->entries[0]->idasiento);
        $this->assertTrue($db->exec($sql), 'cant-update-number');

        $worker = new PartidaWorker();
        $this->assertTrue($worker->run($this->getEvent('Model.Partida.Save', $first[0])));
        $this->assertSaldos([50, 150], array_merge($second, $first));
        $this->assertEmpty($this->getRecalculateEvents(), 'unexpected-recalculate-events');

        // al renumerar, el primer asiento vuelve a ir delante y se envía el recálculo de la subcuenta
        $entry = new Asiento();
        $this->assertTrue($entry->renumber($this->exercise->codejercicio), 'cant-renumber');
        $events = $this->getRecalculateEvents();
        $this->assertCount(1, $events, 'recalculate-event-not-sent');

        // al procesarlo, los saldos siguen el nuevo orden
        $this->assertTrue($worker->run($events[0]));
        $this->assertSaldos([100, 150], array_merge($first, $second));

        // si se renumera de nuevo no cambia ningún número, y no se envía nada
        foreach ($events as $event) {
            $event->done = true;
            $this->assertTrue($event->save());
        }
        $this->assertTrue($entry->renumber($this->exercise->codejercicio), 'cant-renumber-2');
        $this->assertEmpty($this->getRecalculateEvents(), 'recalculate-sent-without-changes');
    }

    protected function setUp(): void
    {
        // usamos una cuenta y dos subcuentas propias en el ejercicio actual
        $this->exercise = new Ejercicio();
        $this->exercise->idempresa = Tools::settings('default', 'idempresa');
        $this->assertTrue($this->exercise->loadFromDate(Tools::date()), 'exercise-not-found');

        $this->account = $this->getRandomAccount($this->exercise->codejercicio);
        $this->assertTrue($this->account->save(), 'cant-save-account');

        $this->subaccount = $this->createSubaccount('.1');
        $this->counterpart = $this->createSubaccount('.2');
        $this->entries = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->entries as $entry) {
            $this->assertTrue($entry->delete(), 'cant-delete-entry');
        }
        $this->assertTrue($this->subaccount->delete(), 'cant-delete-subaccount');
        $this->assertTrue($this->counterpart->delete(), 'cant-delete-counterpart');
        $this->assertTrue($this->account->delete(), 'cant-delete-account');

        $this->logErrors();
    }

    /**
     * @param float[] $expected
     * @param Partida[] $lines
     */
    private function assertSaldos(array $expected, array $lines): void
    {
        $this->assertCount(count($expected), $lines);
        foreach ($lines as $num => $line) {
            $this->assertTrue($line->reload(), 'cant-reload-line-' . $num);
            $this->assertEquals($expected[$num], $line->saldo, 'bad-saldo-' . $num);
        }
    }

    /**
     * Crea un asiento con una partida al debe de la subcuenta por cada importe, y la contrapartida.
     *
     * @return Partida[] las partidas de la subcuenta
     */
    private function createEntry(string $date, array $amounts): array
    {
        $entry = new Asiento();
        $entry->concepto = 'Test';
        $entry->fecha = $date;
        $this->assertTrue($entry->save(), 'cant-save-entry');
        $this->entries[] = $entry;

        $lines = [];
        foreach ($amounts as $amount) {
            $line = $entry->getNewLine();
            $line->setAccount($this->subaccount);
            $line->concepto = 'Test';
            $line->debe = $amount;
            $this->assertTrue($line->save(), 'cant-save-line');
            $lines[] = $line;
        }

        $line = $entry->getNewLine();
        $line->setAccount($this->counterpart);
        $line->concepto = 'Test';
        $line->haber = array_sum($amounts);
        $this->assertTrue($line->save(), 'cant-save-counterpart-line');

        return $lines;
    }

    private function createSubaccount(string $suffix): Subcuenta
    {
        $subaccount = new Subcuenta();
        $subaccount->codcuenta = $this->account->codcuenta;
        $subaccount->codejercicio = $this->exercise->codejercicio;
        $subaccount->codsubcuenta = $this->account->codcuenta . $suffix;
        $subaccount->descripcion = 'Test';
        $this->assertTrue($subaccount->save(), 'cant-save-subaccount');
        return $subaccount;
    }

    private function getEvent(string $name, Partida $line): WorkEvent
    {
        $event = new WorkEvent();
        $event->name = $name;
        $event->value = (string)$line->idpartida;
        $event->setParams($line->toArray());
        return $event;
    }

    /**
     * Devuelve los eventos de recálculo pendientes de la subcuenta.
     *
     * @return WorkEvent[]
     */
    private function getRecalculateEvents(?Subcuenta $subaccount = null): array
    {
        $where = [
            Where::eq('name', Asiento::RECALCULATE_EVENT),
            Where::eq('value', (string)($subaccount ?? $this->subaccount)->idsubcuenta),
            Where::eq('done', false)
        ];
        return WorkEvent::all($where, ['id' => 'ASC'], 0, 0);
    }

    /** Otros tests vacían la lista de workers: nos aseguramos de que este esté registrado. */
    private function registerWorker(): void
    {
        foreach (WorkQueue::getWorkersList() as $info) {
            if ($info['name'] === 'PartidaWorker' && $info['event'] === Asiento::RECALCULATE_EVENT) {
                return;
            }
        }

        WorkQueue::addWorker('PartidaWorker', Asiento::RECALCULATE_EVENT);
    }

    private function setSaldo(Partida $line, float $saldo): void
    {
        $db = new DataBase();
        $sql = 'UPDATE ' . Partida::tableName() . ' SET saldo = ' . $db->var2str($saldo)
            . ' WHERE idpartida = ' . $db->var2str($line->idpartida);
        $this->assertTrue($db->exec($sql), 'cant-update-saldo');
    }
}
