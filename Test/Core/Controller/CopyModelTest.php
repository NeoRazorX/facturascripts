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
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Controller\CopyModel;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Dinamic\Model\Agente;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\Page;
use FacturaScripts\Dinamic\Model\PresupuestoCliente;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

/**
 * Comprueba que CopyModel respeta "solo datos propios" con los clientes:
 * ni los sugiere en el autocompletar ni permite crear documentos para ellos.
 * También que copiar exige permiso de modificación.
 */
final class CopyModelTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var Agente */
    private $ownAgent;

    /** @var Cliente */
    private $ownCustomer;

    /** @var Agente */
    private $otherAgent;

    /** @var Cliente */
    private $otherCustomer;

    /** @var string */
    private $marker;

    public function testAutocompleteHidesCustomersOfOtherAgents(): void
    {
        // sin la restricción se ven los dos clientes
        $keys = array_column($this->autocomplete(false, ['source' => 'Cliente', 'term' => $this->marker]), 'key');
        $this->assertContains($this->ownCustomer->codcliente, $keys);
        $this->assertContains($this->otherCustomer->codcliente, $keys);

        // con la restricción, solo el del agente del usuario
        $keys = array_column($this->autocomplete(true, ['source' => 'Cliente', 'term' => $this->marker]), 'key');
        $this->assertContains($this->ownCustomer->codcliente, $keys);
        $this->assertNotContains($this->otherCustomer->codcliente, $keys);

        // un usuario restringido sin agente no ve ninguno
        $results = $this->autocomplete(true, ['source' => 'clientes', 'term' => $this->marker], null);
        $this->assertSame([], $results);
    }

    public function testAutocompleteIgnoresRequestedFields(): void
    {
        // la petición no puede elegir qué columna se devuelve
        $results = $this->autocomplete(false, [
            'source' => 'clientes',
            'fieldcode' => 'codcliente',
            'fieldtitle' => 'telefono1',
            'term' => $this->marker,
        ]);
        $this->assertNotEmpty($results);
        foreach ($results as $item) {
            $this->assertStringContainsString($this->marker, $item['value']);
            $this->assertStringNotContainsString('600111222', $item['value']);
        }
    }

    public function testAutocompleteRejectsOtherSources(): void
    {
        $this->assertSame([], $this->autocomplete(false, [
            'source' => 'users',
            'fieldcode' => 'nick',
            'fieldtitle' => 'email',
            'term' => '',
        ]));
        MiniLog::clear();
    }

    public function testCantCopySalesDocumentToCustomerOfOtherAgent(): void
    {
        // documento de origen, del cliente propio
        $source = new PresupuestoCliente();
        $source->setSubject($this->ownCustomer);
        $this->assertTrue($source->save());

        try {
            // con la restricción no se crea el documento para el cliente ajeno
            $this->copySalesDocument($source, $this->otherCustomer->codcliente, true);
            $this->assertCount(0, PresupuestoCliente::allWhereEq('codcliente', $this->otherCustomer->codcliente));
            MiniLog::clear();

            // para el cliente propio sí
            $this->copySalesDocument($source, $this->ownCustomer->codcliente, true);
            $this->assertCount(2, PresupuestoCliente::allWhereEq('codcliente', $this->ownCustomer->codcliente));

            // y sin la restricción, también para el otro cliente
            $this->copySalesDocument($source, $this->otherCustomer->codcliente, false);
            $this->assertCount(1, PresupuestoCliente::allWhereEq('codcliente', $this->otherCustomer->codcliente));
        } finally {
            foreach ([$this->ownCustomer, $this->otherCustomer] as $customer) {
                foreach (PresupuestoCliente::allWhereEq('codcliente', $customer->codcliente) as $doc) {
                    $doc->delete();
                }
            }
        }
    }

    public function testCopyNeedsUpdatePermission(): void
    {
        $product = $this->getRandomProduct();
        $this->assertTrue($product->save());
        $admin = new User();
        $this->assertTrue($admin->load('admin'));
        $employee = $this->getRandomUser();
        $this->assertTrue($employee->save());
        $this->removeUserRoles($employee);
        $pageCreated = $this->ensurePage('EditProducto');

        try {
            // con la página en solo lectura no se copia, ni siquiera un administrador
            $controller = $this->copyProduct($product, $admin, false, $this->marker . 'A');
            $this->assertFalse((new Producto())->loadWhereEq('referencia', $this->marker . 'A'));
            $this->assertSame($product->referencia, $controller->model->referencia);
            MiniLog::clear();

            // sin acceso a la página del producto, ni se copia ni se muestra el original
            $controller = $this->copyProduct($product, $employee, true, $this->marker . 'B');
            $this->assertFalse((new Producto())->loadWhereEq('referencia', $this->marker . 'B'));
            $this->assertEmpty($controller->model->referencia);
            MiniLog::clear();

            // con permiso de modificación en las dos páginas, se copia
            $this->copyProduct($product, $admin, true, $this->marker . 'C');
            $copy = new Producto();
            $this->assertTrue($copy->loadWhereEq('referencia', $this->marker . 'C'));
            $this->assertTrue($copy->delete());
        } finally {
            $product->delete();
            $employee->delete();
            if ($pageCreated) {
                $page = new Page();
                if ($page->load('EditProducto')) {
                    $page->delete();
                }
                Cache::clear();
            }
        }
    }

    protected function setUp(): void
    {
        MiniLog::clear();
        $this->marker = 'CopyModelTest' . mt_rand(1000, 9999);

        $this->ownAgent = $this->getRandomAgent();
        $this->assertTrue($this->ownAgent->save());
        $this->otherAgent = $this->getRandomAgent();
        $this->assertTrue($this->otherAgent->save());

        $this->ownCustomer = $this->getRandomCustomer('CopyModelTest');
        $this->ownCustomer->nombre = $this->marker . ' own';
        $this->ownCustomer->codagente = $this->ownAgent->codagente;
        $this->assertTrue($this->ownCustomer->save());

        $this->otherCustomer = $this->getRandomCustomer('CopyModelTest');
        $this->otherCustomer->nombre = $this->marker . ' other';
        $this->otherCustomer->codagente = $this->otherAgent->codagente;
        $this->otherCustomer->telefono1 = '600111222';
        $this->assertTrue($this->otherCustomer->save());
    }

    protected function tearDown(): void
    {
        foreach ([$this->ownCustomer, $this->otherCustomer] as $customer) {
            $customer->getDefaultAddress()->delete();
            $customer->delete();
        }
        $this->ownAgent->delete();
        $this->otherAgent->delete();

        $this->logErrors();
    }

    private function autocomplete(bool $onlyOwnerData, array $data, ?string $codagente = ''): array
    {
        $data['action'] = 'autocomplete';
        $controller = $this->controller($onlyOwnerData, $data, [], '' === $codagente ? $this->ownAgent->codagente : $codagente);
        $controller->runAction('autocompleteAction');
        return json_decode($controller->getResponse()->getContent(), true);
    }

    private function controller(bool $onlyOwnerData, array $data, array $query, ?string $codagente): TestableCopyModel
    {
        $controller = new TestableCopyModel('CopyModel', '/CopyModel');

        // el nick debe existir: los documentos lo guardan como autor. El agente no se guarda.
        $user = new User();
        $this->assertTrue($user->load('admin'));
        $user->codagente = $codagente;
        $controller->user = $user;

        $controller->permissions = new ControllerPermissions();
        $controller->permissions->set(true, 1, false, true, $onlyOwnerData);

        $controller->multiRequestProtection->clearSeed();
        $controller->multiRequestProtection->addSeed($user->nick);
        $data['multireqtoken'] = $controller->multiRequestProtection->newToken();

        $controller->request = new Request(['query' => $query, 'request' => $data]);

        $response = new Response();
        $response->disableSend(true);
        $controller->setResponse($response);
        return $controller;
    }

    /**
     * Las comprobaciones de permisos necesitan que la página exista. Devuelve true si la ha creado.
     */
    private function ensurePage(string $name): bool
    {
        if (Page::nameExists($name)) {
            return false;
        }

        $page = new Page();
        $page->name = $name;
        $page->title = $name;
        $page->menu = 'warehouse';
        $this->assertTrue($page->save());
        Cache::clear();
        return true;
    }

    private function copyProduct(Producto $product, User $user, bool $allowUpdate, string $reference): TestableCopyModel
    {
        $controller = new TestableCopyModel('CopyModel', '/CopyModel');
        $controller->multiRequestProtection->clearSeed();
        $controller->multiRequestProtection->addSeed($user->nick);
        $token = $controller->multiRequestProtection->newToken();
        $controller->multiRequestProtection->clearSeed();

        $controller->request = new Request(['request' => [
            'action' => 'save',
            'code' => $product->idproducto,
            'descripcion' => 'copy',
            'model' => 'Producto',
            'multireqtoken' => $token,
            'referencia' => $reference,
        ]]);

        $permissions = new ControllerPermissions();
        $permissions->set(true, 1, false, $allowUpdate);

        $response = new Response();
        $response->disableSend(true);
        $controller->privateCore($response, $user, $permissions);
        return $controller;
    }

    private function copySalesDocument(PresupuestoCliente $source, string $codcliente, bool $onlyOwnerData): void
    {
        $controller = $this->controller($onlyOwnerData, [
            'action' => 'save',
            'codalmacen' => $source->codalmacen,
            'codcliente' => $codcliente,
            'codpago' => $source->codpago,
            'codserie' => $source->codserie,
            'fecha' => $source->fecha,
            'hora' => $source->hora,
        ], [], $this->ownAgent->codagente);
        $controller->model = $source;
        $controller->modelClass = 'PresupuestoCliente';
        $controller->runAction('saveSalesDocument');
    }
}

final class TestableCopyModel extends CopyModel
{
    public function getResponse(): Response
    {
        return $this->response;
    }

    public function runAction(string $method): void
    {
        $this->{$method}();
    }

    public function setResponse(Response $response): void
    {
        $this->response = $response;
    }
}
