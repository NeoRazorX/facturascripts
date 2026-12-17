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

use FacturaScripts\Core\Model\AttachedFile;
use FacturaScripts\Core\Model\AttachedFileRelation;
use FacturaScripts\Core\Model\WorkEvent;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Worker\AttachedFileRelationWorker;
use FacturaScripts\Core\WorkQueue;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class AttachedFileRelationWorkerTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    const MODELS = [
        'AlbaranCliente', 'AlbaranProveedor', 'Cliente', 'Contacto', 'FacturaCliente', 'FacturaProveedor',
        'PedidoCliente', 'PedidoProveedor', 'PresupuestoCliente', 'PresupuestoProveedor', 'Producto', 'Proveedor'
    ];

    public function testWorkerIsRegistered(): void
    {
        $events = [];
        foreach (WorkQueue::getWorkersList() as $info) {
            if ($info['name'] === 'AttachedFileRelationWorker') {
                $events[] = $info['event'];
            }
        }
        if (empty($events)) {
            $this->markTestSkipped('workers-cleared-by-another-test');
        }

        foreach (self::MODELS as $model) {
            $this->assertContains('Model.' . $model . '.Delete', $events, 'worker-not-registered-' . $model);
        }
    }

    public function testDeleteRelationsWithNumericId(): void
    {
        $file = $this->getTestFile();

        // creamos una relación con un producto, otra con otro producto y otra con otro modelo con el mismo id
        $relation = $this->getTestRelation($file, 'Producto', '99991');
        $otherId = $this->getTestRelation($file, 'Producto', '99992');
        $otherModel = $this->getTestRelation($file, 'Contacto', '99991');

        // ejecutamos el worker con la eliminación del producto
        $worker = new AttachedFileRelationWorker();
        $this->assertTrue($worker->run($this->getDeleteEvent('Producto', '99991')));

        // solo se ha eliminado la relación del producto eliminado, y el archivo se conserva
        $this->assertFalse($relation->exists(), 'relation-not-deleted');
        $this->assertTrue($otherId->exists(), 'other-id-relation-deleted');
        $this->assertTrue($otherModel->exists(), 'other-model-relation-deleted');
        $this->assertTrue($file->exists(), 'file-deleted');

        // eliminamos
        $this->assertTrue($otherId->delete());
        $this->assertTrue($otherModel->delete());
        $this->assertTrue($file->delete());
    }

    public function testDeleteRelationsWithCode(): void
    {
        $file = $this->getTestFile();

        // creamos una relación con un cliente de código no numérico y otra con otro cliente
        $relation = $this->getTestRelation($file, 'Cliente', 'TESTW1');
        $other = $this->getTestRelation($file, 'Cliente', 'TESTW2');

        // ejecutamos el worker con la eliminación del cliente
        $worker = new AttachedFileRelationWorker();
        $this->assertTrue($worker->run($this->getDeleteEvent('Cliente', 'TESTW1')));
        $this->assertFalse($relation->exists(), 'relation-not-deleted');
        $this->assertTrue($other->exists(), 'other-relation-deleted');

        // eliminamos
        $this->assertTrue($other->delete());
        $this->assertTrue($file->delete());
    }

    public function testKeepRelationsCreatedAfterDelete(): void
    {
        $file = $this->getTestFile();

        // creamos una relación anterior a la eliminación y otra posterior, de un cliente nuevo con el mismo código
        $old = $this->getTestRelation($file, 'Cliente', 'TESTW3', '-2 hours');
        $new = $this->getTestRelation($file, 'Cliente', 'TESTW3');

        // ejecutamos el worker con una eliminación de hace una hora
        $worker = new AttachedFileRelationWorker();
        $this->assertTrue($worker->run($this->getDeleteEvent('Cliente', 'TESTW3', '-1 hour')));
        $this->assertFalse($old->exists(), 'old-relation-not-deleted');
        $this->assertTrue($new->exists(), 'new-relation-deleted');

        // eliminamos
        $this->assertTrue($new->delete());
        $this->assertTrue($file->delete());
    }

    public function testIgnoreOtherEvents(): void
    {
        $file = $this->getTestFile();
        $relation = $this->getTestRelation($file, 'Producto', '99993');

        // un evento que no es de eliminación no elimina nada
        $event = $this->getDeleteEvent('Producto', '99993');
        $event->name = 'Model.Producto.Update';
        $worker = new AttachedFileRelationWorker();
        $this->assertTrue($worker->run($event));
        $this->assertTrue($relation->exists(), 'relation-deleted');

        // eliminamos
        $this->assertTrue($relation->delete());
        $this->assertTrue($file->delete());
    }

    public function testDeleteCustomerSendsEvent(): void
    {
        // otros tests vacían la lista de workers: nos aseguramos de que este esté registrado
        $registered = false;
        foreach (WorkQueue::getWorkersList() as $info) {
            if ($info['name'] === 'AttachedFileRelationWorker' && $info['event'] === 'Model.Cliente.Delete') {
                $registered = true;
                break;
            }
        }
        if (false === $registered) {
            WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.Cliente.Delete');
        }

        // vaciamos la cola de trabajos
        while (WorkQueue::run()) {
        }

        // creamos un cliente y le adjuntamos un archivo
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'cant-create-customer');
        $file = $this->getTestFile();
        $relation = $this->getTestRelation($file, 'Cliente', $customer->codcliente, '-1 minute');

        // eliminamos el cliente y procesamos la cola de trabajos
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'cant-delete-customer');
        while (WorkQueue::run()) {
        }

        // la relación se ha eliminado
        $this->assertFalse($relation->exists(), 'relation-not-deleted');
        $this->assertTrue($file->delete());
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }

    private function getDeleteEvent(string $model, string $code, string $when = '+1 minute'): WorkEvent
    {
        $event = new WorkEvent();
        $event->creation_date = Tools::dateTime($when);
        $event->name = 'Model.' . $model . '.Delete';
        $event->value = $code;
        return $event;
    }

    private function getTestFile(): AttachedFile
    {
        $name = 'worker_' . mt_rand(1, 999999) . '.jpeg';
        $source = FS_FOLDER . '/Test/__files/xss_img_src_onerror_alert(123).jpeg';
        $this->assertTrue(copy($source, FS_FOLDER . '/MyFiles/' . $name), 'file-not-copied');

        $file = new AttachedFile();
        $file->path = $name;
        $this->assertTrue($file->save(), 'file-cant-save');
        return $file;
    }

    private function getTestRelation(AttachedFile $file, string $model, string $code, string $when = ''): AttachedFileRelation
    {
        $relation = new AttachedFileRelation();
        $relation->idfile = $file->idfile;
        $relation->model = $model;
        $relation->modelcode = $code;
        $relation->modelid = (int)$code;
        if ($when) {
            $relation->creationdate = Tools::dateTime($when);
        }
        $this->assertTrue($relation->save(), 'relation-cant-save');
        return $relation;
    }
}
