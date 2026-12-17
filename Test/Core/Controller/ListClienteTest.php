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

use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Controller\ListCliente;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class ListClienteTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    private $originalRequestMethod;

    /** @var User */
    private $user;

    public function testDeleteDefaultContactIsBlocked(): void
    {
        // creamos un cliente: al guardar se crea su contacto predeterminado
        $customer = $this->getRandomCustomer('ListClienteTest');
        $this->assertTrue($customer->save());
        $contact = $customer->getDefaultAddress();
        $this->assertTrue($contact->exists());

        // creamos un proveedor, que también tiene su contacto predeterminado
        $supplier = $this->getRandomSupplier('ListClienteTest');
        $this->assertTrue($supplier->save());
        $supplierContact = $supplier->getDefaultAddress();
        $this->assertTrue($supplierContact->exists());

        // creamos dos contactos sin vincular
        $other1 = $this->getRandomContact('ListClienteTest');
        $this->assertTrue($other1->save());
        $other2 = $this->getRandomContact('ListClienteTest');
        $this->assertTrue($other2->save());

        try {
            // si la selección incluye el contacto predeterminado de un cliente, no se elimina ninguno
            $this->runDelete([$other1->idcontacto, $contact->idcontacto]);
            $this->assertTrue($contact->exists(), 'default-contact-deleted');
            $this->assertTrue($other1->exists(), 'contact-deleted');

            // lo mismo con el contacto predeterminado de un proveedor
            $this->runDelete([$other1->idcontacto, $supplierContact->idcontacto]);
            $this->assertTrue($supplierContact->exists(), 'default-contact-deleted');
            $this->assertTrue($other1->exists(), 'contact-deleted');

            // el resto de contactos sí se pueden eliminar
            $this->runDelete([$other1->idcontacto, $other2->idcontacto]);
            $this->assertFalse($other1->exists(), 'contact-not-deleted');
            $this->assertFalse($other2->exists(), 'contact-not-deleted');
        } finally {
            MiniLog::clear();
            $other1->delete();
            $other2->delete();
            $contact->delete();
            $customer->delete();
            $supplierContact->delete();
            $supplier->delete();
        }
    }

    protected function setUp(): void
    {
        MiniLog::clear();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = Request::METHOD_POST;

        $this->user = $this->getRandomUser();
        $this->user->admin = true;
        $this->assertTrue($this->user->save());
    }

    protected function tearDown(): void
    {
        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        $this->user->delete();
        $this->logErrors();
    }

    private function runDelete(array $codes): void
    {
        $controller = new ListCliente('ListCliente', '/ListCliente');
        $controller->multiRequestProtection->clearSeed();
        $controller->multiRequestProtection->addSeed($this->user->nick);
        $token = $controller->multiRequestProtection->newToken();
        $controller->multiRequestProtection->clearSeed();

        // la pestaña activa se lee en el constructor, así que la indicamos aquí
        $controller->active = 'ListContacto';
        $controller->request = new Request(['request' => [
            'action' => 'delete',
            'codes' => $codes,
            'multireqtoken' => $token,
        ]]);

        $permissions = new ControllerPermissions();
        $permissions->set(true, 99, true, true);

        $response = new Response();
        $controller->privateCore($response, $this->user, $permissions);
    }
}
