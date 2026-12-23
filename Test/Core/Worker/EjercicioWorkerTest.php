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

use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\DataSrc\Paises;
use FacturaScripts\Core\Lib\Accounting\AccountingPlanCopy;
use FacturaScripts\Core\Lib\Accounting\AccountingPlanImport;
use FacturaScripts\Core\Model\Almacen;
use FacturaScripts\Core\Model\Cuenta;
use FacturaScripts\Core\Model\Ejercicio;
use FacturaScripts\Core\Model\Empresa;
use FacturaScripts\Core\Model\FacturaCliente;
use FacturaScripts\Core\Model\Subcuenta;
use FacturaScripts\Core\Model\WorkEvent;
use FacturaScripts\Core\Where;
use FacturaScripts\Core\Worker\EjercicioWorker;
use FacturaScripts\Core\WorkQueue;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class EjercicioWorkerTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var Empresa */
    private $company;

    /** @var Ejercicio */
    private $previous;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
        self::installAccountingPlan();
        self::removeTaxRegularization();
    }

    public function testCopyIsRevertedOnError(): void
    {
        $this->addSmallPlan();
        $exercise = $this->createNextExercise();

        // una subcuenta sin descripción no se puede guardar, así que la copia falla a medias
        Subcuenta::table()
            ->whereEq('codejercicio', $this->previous->codejercicio)
            ->whereEq('codsubcuenta', '1000000002')
            ->update(['descripcion' => '']);

        $this->assertFalse((new AccountingPlanCopy())->copy($this->previous, $exercise));
        $this->assertEquals(0, $this->countAccounts($exercise));
        $this->assertEquals(0, $this->countSubaccounts($exercise));
        MiniLog::clear();
    }

    public function testCopyPlan(): void
    {
        $this->addSmallPlan();
        $exercise = $this->createNextExercise();
        $this->assertTrue((new EjercicioWorker())->run($this->getEvent($exercise)));

        // se han copiado las cuentas, con su jerarquía, y las subcuentas, con su cuenta especial
        $this->assertEquals(2, $this->countAccounts($exercise));
        $this->assertEquals(2, $this->countSubaccounts($exercise));

        $parent = new Cuenta();
        $this->assertTrue($parent->loadWhere([
            Where::eq('codejercicio', $exercise->codejercicio),
            Where::eq('codcuenta', '1'),
        ]));
        $account = new Cuenta();
        $this->assertTrue($account->loadWhere([
            Where::eq('codejercicio', $exercise->codejercicio),
            Where::eq('codcuenta', '100'),
        ]));
        $this->assertEquals($parent->idcuenta, $account->parent_idcuenta);

        $subaccount = new Subcuenta();
        $this->assertTrue($subaccount->loadWhere([
            Where::eq('codejercicio', $exercise->codejercicio),
            Where::eq('codsubcuenta', '1000000001'),
        ]));
        $this->assertEquals($account->idcuenta, $subaccount->idcuenta);
        $this->assertEquals('CAJA', $subaccount->codcuentaesp);

        // si se repite el evento, no se duplica nada
        $this->assertTrue((new EjercicioWorker())->run($this->getEvent($exercise)));
        $this->assertEquals(2, $this->countAccounts($exercise));
        $this->assertEquals(2, $this->countSubaccounts($exercise));
    }

    public function testDontCopyFromClosedExercise(): void
    {
        $this->addSmallPlan();
        $this->previous->estado = Ejercicio::EXERCISE_STATUS_CLOSED;
        $this->assertTrue($this->previous->save());

        $exercise = $this->createNextExercise();
        $this->assertTrue((new EjercicioWorker())->run($this->getEvent($exercise)));
        $this->assertEquals(0, $this->countAccounts($exercise));
    }

    public function testDontCopyFromNonConsecutiveExercise(): void
    {
        $this->addSmallPlan();

        // entre los dos ejercicios falta un año
        $exercise = $this->createNextExercise('2082-01-15');
        $this->assertTrue((new EjercicioWorker())->run($this->getEvent($exercise)));
        $this->assertEquals(0, $this->countAccounts($exercise));
    }

    public function testEventOnlyWhenAutoCreated(): void
    {
        $found = false;
        foreach (WorkQueue::getWorkersList() as $info) {
            $found = $found || $info['event'] === Ejercicio::AUTO_CREATED_EVENT;
        }
        if (false === $found) {
            WorkQueue::addWorker('EjercicioWorker', Ejercicio::AUTO_CREATED_EVENT);
        }

        // el ejercicio creado a mano no lanza el evento
        $this->assertEquals(0, $this->countEvents($this->previous));

        // el creado por loadFromDate() sí, y solo la primera vez. Usamos un año distinto al de los demás
        // tests porque la cola descarta los eventos idénticos enviados en la misma petición
        $exercise = $this->createNextExercise('2085-01-15');
        $this->assertEquals(1, $this->countEvents($exercise));
        $this->createNextExercise('2085-01-15');
        $this->assertEquals(1, $this->countEvents($exercise));
    }

    public function testGeneratePendingEntries(): void
    {
        // importamos el plan completo en el ejercicio anterior
        $filePath = FS_FOLDER . '/Core/Data/Codpais/' . Paises::default()->codpais . '/defaultPlan.csv';
        $this->assertTrue((new AccountingPlanImport())->importCSV($filePath, $this->previous->codejercicio));

        // la primera factura del año crea el ejercicio y se queda sin asiento
        $warehouse = new Almacen();
        $this->assertTrue($warehouse->loadWhereEq('idempresa', $this->company->idempresa));
        $invoice = $this->getRandomCustomerInvoice('2081-01-02', $warehouse->codalmacen);
        $this->assertEmpty($invoice->idasiento);
        MiniLog::clear();

        // al procesar el evento se copia el plan y se genera el asiento
        $exercise = $invoice->getExercise();
        $this->assertEquals('2081', $exercise->year());
        $this->assertTrue((new EjercicioWorker())->run($this->getEvent($exercise)));
        $this->assertEquals($this->countAccounts($this->previous), $this->countAccounts($exercise));
        $this->assertGreaterThanOrEqual($this->countSubaccounts($this->previous), $this->countSubaccounts($exercise));

        $saved = new FacturaCliente();
        $this->assertTrue($saved->load($invoice->idfactura));
        $this->assertNotEmpty($saved->idasiento);
        $entry = $saved->getAccountingEntry();
        $this->assertEquals($exercise->codejercicio, $entry->codejercicio);
        $this->assertEquals($saved->total, $entry->importe);

        // eliminamos
        $customer = $saved->getSubject();
        $this->assertTrue($saved->delete());
        $this->assertTrue($customer->getDefaultAddress()->delete());
        $this->assertTrue($customer->delete());
    }

    protected function setUp(): void
    {
        $this->company = $this->getRandomCompany();
        $this->assertTrue($this->company->save());

        $this->previous = new Ejercicio();
        $this->previous->codejercicio = $this->previous->newCode();
        $this->previous->fechainicio = '2080-01-01';
        $this->previous->fechafin = '2080-12-31';
        $this->previous->idempresa = $this->company->idempresa;
        $this->previous->nombre = '2080';
        $this->assertTrue($this->previous->save());
    }

    protected function tearDown(): void
    {
        foreach (Ejercicio::allWhereEq('idempresa', $this->company->idempresa) as $exercise) {
            WorkEvent::table()
                ->whereEq('name', Ejercicio::AUTO_CREATED_EVENT)
                ->whereEq('value', $exercise->codejercicio)
                ->delete();
            $this->assertTrue($exercise->delete());
        }
        $this->assertTrue($this->company->delete());

        $this->logErrors();
    }

    private function addSmallPlan(): void
    {
        foreach (['1' => null, '100' => '1'] as $code => $parent) {
            $account = new Cuenta();
            $account->codcuenta = (string)$code;
            $account->codejercicio = $this->previous->codejercicio;
            $account->descripcion = 'Cuenta ' . $code;
            $account->parent_codcuenta = $parent;
            $this->assertTrue($account->save());
        }

        foreach (['1000000001' => 'CAJA', '1000000002' => null] as $code => $special) {
            $subaccount = new Subcuenta();
            $subaccount->codcuenta = '100';
            $subaccount->codcuentaesp = $special;
            $subaccount->codejercicio = $this->previous->codejercicio;
            $subaccount->codsubcuenta = (string)$code;
            $subaccount->descripcion = 'Subcuenta ' . $code;
            $this->assertTrue($subaccount->save());
        }
    }

    private function countAccounts(Ejercicio $exercise): int
    {
        return Cuenta::count([Where::eq('codejercicio', $exercise->codejercicio)]);
    }

    private function countEvents(Ejercicio $exercise): int
    {
        return WorkEvent::count([
            Where::eq('name', Ejercicio::AUTO_CREATED_EVENT),
            Where::eq('value', $exercise->codejercicio),
        ]);
    }

    private function countSubaccounts(Ejercicio $exercise): int
    {
        return Subcuenta::count([Where::eq('codejercicio', $exercise->codejercicio)]);
    }

    private function createNextExercise(string $date = '2081-01-15'): Ejercicio
    {
        $exercise = new Ejercicio();
        $exercise->idempresa = $this->company->idempresa;
        $this->assertTrue($exercise->loadFromDate($date));
        return $exercise;
    }

    private function getEvent(Ejercicio $exercise): WorkEvent
    {
        $event = new WorkEvent();
        $event->name = Ejercicio::AUTO_CREATED_EVENT;
        $event->value = $exercise->codejercicio;
        $event->setParams(['idempresa' => $exercise->idempresa]);
        return $event;
    }
}
