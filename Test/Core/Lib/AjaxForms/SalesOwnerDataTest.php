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

namespace FacturaScripts\Test\Core\Lib\AjaxForms;

use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Controller\EditPresupuestoCliente;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Dinamic\Model\Agente;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\PresupuestoCliente;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

/**
 * Comprueba que los formularios de venta respetan "solo datos propios" con el cliente
 * y las direcciones que llegan en los datos del formulario.
 */
final class SalesOwnerDataTest extends TestCase
{
    use DefaultSettingsTrait;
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

    /** @var User */
    private $user;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
    }

    public function testCantSaveDocumentForCustomerOfOtherAgent(): void
    {
        // con la restricción no se guarda para el cliente ajeno
        $result = $this->post(true, 'save-doc', ['codcliente' => $this->otherCustomer->codcliente, 'lines' => []]);
        $this->assertFalse($result['ok']);
        $this->assertCount(0, PresupuestoCliente::allWhereEq('codcliente', $this->otherCustomer->codcliente));
        MiniLog::clear();

        // para el cliente propio sí
        $result = $this->post(true, 'save-doc', ['codcliente' => $this->ownCustomer->codcliente, 'lines' => []]);
        $this->assertTrue($result['ok']);
        $this->assertCount(1, PresupuestoCliente::allWhereEq('codcliente', $this->ownCustomer->codcliente));

        // y sin la restricción, también para el otro
        $result = $this->post(false, 'save-doc', ['codcliente' => $this->otherCustomer->codcliente, 'lines' => []]);
        $this->assertTrue($result['ok']);
        $this->assertCount(1, PresupuestoCliente::allWhereEq('codcliente', $this->otherCustomer->codcliente));
    }

    public function testCantSelectContactOfOtherAgent(): void
    {
        // la dirección de un cliente ajeno no se puede elegir por su id
        $idcontacto = $this->otherCustomer->idcontactofact;
        $this->assertNotEmpty($idcontacto);

        $result = $this->post(true, 'recalculate', ['idcontactofact' => $idcontacto]);
        $this->assertFalse($result['ok'] ?? null);
        $this->assertStringNotContainsString($this->otherCustomer->cifnif, json_encode($result));
        MiniLog::clear();

        // la del cliente propio sí
        $result = $this->post(true, 'recalculate', ['idcontactofact' => $this->ownCustomer->idcontactofact]);
        $this->assertStringContainsString($this->ownCustomer->cifnif, $result['header']);
    }

    public function testCantSelectCustomerOfOtherAgent(): void
    {
        // con la restricción no se devuelve la cabecera con los datos del cliente ajeno
        $result = $this->post(true, 'set-customer', ['codcliente' => $this->otherCustomer->codcliente]);
        $this->assertFalse($result['ok'] ?? null);
        $this->assertStringNotContainsString($this->otherCustomer->cifnif, json_encode($result));
        MiniLog::clear();

        // el cliente propio sí
        $result = $this->post(true, 'set-customer', ['codcliente' => $this->ownCustomer->codcliente]);
        $this->assertStringContainsString($this->ownCustomer->cifnif, $result['header']);

        // sin la restricción, cualquiera
        $result = $this->post(false, 'set-customer', ['codcliente' => $this->otherCustomer->codcliente]);
        $this->assertStringContainsString($this->otherCustomer->cifnif, $result['header']);
    }

    public function testNewDocumentIgnoresCustomerOfOtherAgentInUrl(): void
    {
        // un enlace con el cliente ajeno no inicia el documento con sus datos
        $controller = $this->runController(true, ['codcliente' => $this->otherCustomer->codcliente], []);
        $this->assertEmpty($controller->getModel()->codcliente);
        MiniLog::clear();

        // con el cliente propio sí
        $controller = $this->runController(true, ['codcliente' => $this->ownCustomer->codcliente], []);
        $this->assertSame($this->ownCustomer->codcliente, $controller->getModel()->codcliente);
    }

    public function testOwnDocumentKeepsItsCustomer(): void
    {
        // un documento del usuario cuyo cliente es de otro agente se puede seguir guardando
        $doc = new PresupuestoCliente();
        $doc->setSubject($this->otherCustomer);
        $doc->codagente = $this->ownAgent->codagente;
        $doc->nick = $this->user->nick;
        $this->assertTrue($doc->save());

        $result = $this->post(
            true,
            'save-doc',
            ['codcliente' => $this->otherCustomer->codcliente, 'observaciones' => 'test', 'lines' => []],
            ['code' => $doc->id()]
        );
        $this->assertTrue($result['ok']);
        $this->assertTrue($doc->reload());
        $this->assertSame('test', $doc->observaciones);
    }

    protected function setUp(): void
    {
        MiniLog::clear();

        $this->ownAgent = $this->getRandomAgent();
        $this->assertTrue($this->ownAgent->save());
        $this->otherAgent = $this->getRandomAgent();
        $this->assertTrue($this->otherAgent->save());

        $this->ownCustomer = $this->getRandomCustomer('SalesOwnerDataTest');
        $this->ownCustomer->codagente = $this->ownAgent->codagente;
        $this->assertTrue($this->ownCustomer->save());

        $this->otherCustomer = $this->getRandomCustomer('SalesOwnerDataTest');
        $this->otherCustomer->codagente = $this->otherAgent->codagente;
        $this->assertTrue($this->otherCustomer->save());

        // usuario sin roles, con el agente propio
        $this->user = $this->getRandomUser();
        $this->user->codagente = $this->ownAgent->codagente;
        $this->assertTrue($this->user->save());
        $this->removeUserRoles($this->user);
    }

    protected function tearDown(): void
    {
        foreach ([$this->ownCustomer, $this->otherCustomer] as $customer) {
            foreach (PresupuestoCliente::allWhereEq('codcliente', $customer->codcliente) as $doc) {
                $doc->delete();
            }
            $customer->getDefaultAddress()->delete();
            $customer->delete();
        }
        $this->user->delete();
        $this->ownAgent->delete();
        $this->otherAgent->delete();

        $this->logErrors();
    }

    private function post(bool $onlyOwnerData, string $action, array $formData, array $query = []): array
    {
        $formData['action'] = $action;
        $controller = $this->runController($onlyOwnerData, $query, ['action' => $action, 'data' => json_encode($formData)]);
        return json_decode($controller->response()->getContent(), true) ?? [];
    }

    private function runController(bool $onlyOwnerData, array $query, array $request): TestableEditPresupuestoCliente
    {
        $controller = new TestableEditPresupuestoCliente('EditPresupuestoCliente', '/EditPresupuestoCliente');
        if ($request) {
            $controller->multiRequestProtection->clearSeed();
            $controller->multiRequestProtection->addSeed($this->user->nick);
            $request['multireqtoken'] = $controller->multiRequestProtection->newToken();
            $controller->multiRequestProtection->clearSeed();
        }
        $controller->request = new Request(['query' => $query, 'request' => $request]);

        $permissions = new ControllerPermissions();
        $permissions->set(true, 1, false, true, $onlyOwnerData);

        $response = new Response();
        $response->disableSend(true);
        $controller->privateCore($response, $this->user, $permissions);
        return $controller;
    }
}

final class TestableEditPresupuestoCliente extends EditPresupuestoCliente
{
    public function response(): Response
    {
        return $this->response;
    }
}
