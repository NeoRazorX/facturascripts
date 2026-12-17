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

namespace FacturaScripts\Test\Core\Controller;

use FacturaScripts\Core\Controller\Cron;
use FacturaScripts\Core\Model\AttachedFile;
use FacturaScripts\Core\Model\AttachedFileRelation;
use FacturaScripts\Core\Model\FacturaCliente;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class CronTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    public function testRemoveOrphanAttachedRelations(): void
    {
        // creamos un cliente y un producto
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'cant-create-customer');
        $product = $this->getRandomProduct();
        $this->assertTrue($product->save(), 'cant-create-product');

        // creamos un archivo adjunto
        $name = 'cron_' . mt_rand(1, 999999) . '.jpeg';
        $source = FS_FOLDER . '/Test/__files/xss_img_src_onerror_alert(123).jpeg';
        $this->assertTrue(copy($source, FS_FOLDER . '/MyFiles/' . $name), 'file-not-copied');
        $file = new AttachedFile();
        $file->path = $name;
        $this->assertTrue($file->save(), 'file-cant-save');

        // relaciones con registros que existen
        $customerRel = $this->getTestRelation($file, 'Cliente', $customer->codcliente);
        $productRel = $this->getTestRelation($file, 'Producto', (string)$product->idproducto);

        // relaciones con registros que no existen
        $orphanCode = $this->getTestRelation($file, 'Cliente', 'NOEXISTE99');
        $orphanId = $this->getTestRelation($file, 'Producto', '99999999');

        // relaciones de clave numérica cuyo modelcode no es el id, como las de los documentos convertidos
        $productCodeRel = $this->getTestRelation($file, 'Producto', 'REF-1', $product->idproducto);
        $orphanCodeRel = $this->getTestRelation($file, 'Producto', 'REF-2', 99999998);

        // relaciones que no se pueden comprobar: modelo desconocido y código no numérico para una clave numérica
        $unknownModel = $this->getTestRelation($file, 'ModeloDePluginInexistente', '1');
        $badCode = $this->getTestRelation($file, 'Producto', 'ABC');

        // ejecutamos la limpieza
        $cron = new class ('Cron') extends Cron {
            public function runRemoveOrphanAttachedRelations(): void
            {
                $this->removeOrphanAttachedRelations();
            }
        };
        $cron->runRemoveOrphanAttachedRelations();

        // solo se han eliminado las relaciones huérfanas, y el archivo se conserva
        $this->assertTrue($customerRel->exists(), 'customer-relation-deleted');
        $this->assertTrue($productRel->exists(), 'product-relation-deleted');
        $this->assertFalse($orphanCode->exists(), 'orphan-code-relation-not-deleted');
        $this->assertFalse($orphanId->exists(), 'orphan-id-relation-not-deleted');
        $this->assertTrue($productCodeRel->exists(), 'product-code-relation-deleted');
        $this->assertFalse($orphanCodeRel->exists(), 'orphan-code-relation-not-deleted-by-id');
        $this->assertTrue($unknownModel->exists(), 'unknown-model-relation-deleted');
        $this->assertTrue($badCode->exists(), 'bad-code-relation-deleted');
        $this->assertTrue($file->exists(), 'file-deleted');

        // eliminamos
        $this->assertTrue($file->delete(), 'file-cant-delete');
        $this->assertFalse($customerRel->exists(), 'relation-not-deleted-with-file');
        $this->assertTrue($product->delete(), 'cant-delete-product');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'cant-delete-customer');
    }

    public function testUpdateAttachedRelationsKeepsProgress(): void
    {
        // creamos un cliente y tres facturas con un archivo adjunto cada una, sin actualizar su contador
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'cant-create-customer');

        $name = 'cron_' . mt_rand(1, 999999) . '.jpeg';
        $source = FS_FOLDER . '/Test/__files/xss_img_src_onerror_alert(123).jpeg';
        $this->assertTrue(copy($source, FS_FOLDER . '/MyFiles/' . $name), 'file-not-copied');
        $file = new AttachedFile();
        $file->path = $name;
        $this->assertTrue($file->save(), 'file-cant-save');

        $invoices = [];
        for ($i = 0; $i < 3; $i++) {
            $invoice = new FacturaCliente();
            $invoice->setSubject($customer);
            $this->assertTrue($invoice->save(), 'cant-create-invoice');
            $this->getTestRelation($file, 'FacturaCliente', (string)$invoice->idfactura);
            $invoices[] = $invoice;
        }

        // colocamos el progreso justo antes de la primera factura
        $filePath = Tools::folder('MyFiles', 'Tmp', Cron::ATTACHED_RELATIONS_PROGRESS_FILE);
        Tools::folderCheckOrCreate(Tools::folder('MyFiles', 'Tmp'));
        file_put_contents($filePath, json_encode([
            'model' => 'FacturaCliente',
            'lastId' => $invoices[0]->idfactura - 1
        ]));

        // ejecutamos el cron con un límite de 2 documentos: los lee de 100 en 100,
        // así que revisa las tres facturas y se detiene al terminar ese bloque
        $cron = new class ('Cron') extends Cron {
            const ATTACHED_RELATIONS_MAX_DOCS = 2;

            public function runUpdateAttachedRelations(): void
            {
                // descartamos el texto que el cron escribe en la salida
                ob_start(function () {
                    return '';
                });
                $this->updateAttachedRelations();
                ob_end_clean();
            }
        };
        $cron->runUpdateAttachedRelations();

        // las facturas tienen el contador actualizado
        foreach ($invoices as $invoice) {
            $this->assertTrue($invoice->reload(), 'cant-reload-invoice');
            $this->assertEquals(1, $invoice->numdocs, 'bad-numdocs');
        }

        // el progreso se ha guardado en la última factura revisada
        $progress = json_decode(file_get_contents($filePath), true);
        $this->assertEquals('FacturaCliente', $progress['model'], 'bad-progress-model');
        $this->assertEquals($invoices[2]->idfactura, $progress['lastId'], 'bad-progress-id');

        // añadimos otro adjunto a la primera factura: como ya se ha revisado, la siguiente
        // ejecución continúa desde el progreso y no la actualiza
        $this->getTestRelation($file, 'FacturaCliente', (string)$invoices[0]->idfactura);
        $cron->runUpdateAttachedRelations();
        $this->assertTrue($invoices[0]->reload(), 'cant-reload-invoice');
        $this->assertEquals(1, $invoices[0]->numdocs, 'invoice-checked-again');

        // eliminamos
        unlink($filePath);
        foreach ($invoices as $invoice) {
            $this->assertTrue($invoice->delete(), 'cant-delete-invoice');
        }
        $this->assertTrue($file->delete(), 'file-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'cant-delete-customer');
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }

    private function getTestRelation(AttachedFile $file, string $model, string $code, ?int $id = null): AttachedFileRelation
    {
        $relation = new AttachedFileRelation();
        $relation->idfile = $file->idfile;
        $relation->model = $model;
        $relation->modelcode = $code;
        $relation->modelid = $id ?? (int)$code;
        $this->assertTrue($relation->save(), 'relation-cant-save');
        return $relation;
    }
}
