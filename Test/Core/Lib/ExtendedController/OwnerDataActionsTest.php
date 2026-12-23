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

namespace FacturaScripts\Test\Core\Lib\ExtendedController;

use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\KernelException;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Dinamic\Controller\EditCliente;
use FacturaScripts\Dinamic\Controller\EditContacto;
use FacturaScripts\Dinamic\Controller\EditEmailSent;
use FacturaScripts\Dinamic\Controller\EditFacturaCliente;
use FacturaScripts\Dinamic\Controller\EditFacturaProveedor;
use FacturaScripts\Dinamic\Controller\EditGrupoClientes;
use FacturaScripts\Dinamic\Controller\EditTarifa;
use FacturaScripts\Dinamic\Controller\EditUser;
use FacturaScripts\Dinamic\Lib\ReceiptGenerator;
use FacturaScripts\Dinamic\Model\Agente;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\Contacto;
use FacturaScripts\Dinamic\Model\CuentaBancoCliente;
use FacturaScripts\Dinamic\Model\EmailSent;
use FacturaScripts\Dinamic\Model\GrupoClientes;
use FacturaScripts\Dinamic\Model\Tarifa;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

/**
 * Con onlyOwnerData, un registro ajeno no se puede obtener desde las fichas de edición
 * ni con acciones previas a loadData() ni con acciones posteriores como export.
 */
final class OwnerDataActionsTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var Agente */
    private $agent;

    /** @var object */
    private $controller;

    /** @var Cliente */
    private $customer;

    /** @var Agente */
    private $otherAgent;

    /** @var Cliente */
    private $otherCustomer;

    /** @var User */
    private $otherUser;

    /** @var User */
    private $user;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
    }

    public function testMissingDocumentIsNotExported(): void
    {
        foreach ([EditFacturaCliente::class, EditFacturaProveedor::class] as $controllerClass) {
            foreach (['XLS', 'PDF'] as $option) {
                foreach ([['code' => '999999999'], []] as $code) {
                    $label = $controllerClass . ' ' . $option . ' ' . json_encode($code);
                    MiniLog::clear();
                    $response = $this->runController($controllerClass, $code + ['action' => 'export', 'option' => $option], [], false);
                    $this->assertSame('', $response->getContent(), $label);
                    $this->assertContains('record-not-found', array_column(MiniLog::read('', ['warning']), 'original'), $label);
                    MiniLog::clear();
                }
            }
        }
    }

    public function testCustomerOfAnotherAgentIsDenied(): void
    {
        $code = $this->otherCustomer->codcliente;
        $requests = [
            'view' => [[], []],
            'export' => [['action' => 'export', 'option' => 'CSV'], []],
            'check-vies' => [[], ['action' => 'check-vies', 'code' => $code]],
        ];
        foreach ($requests as $label => [$query, $input]) {
            $this->assertAccessDenied(EditCliente::class, ['code' => $code] + $query, $input, $label);
        }

        // la pestaña activa secundaria no evita la comprobación del registro principal
        $this->assertAccessDenied(EditCliente::class, [], [
            'action' => 'check-vies',
            'activetab' => 'EditDireccionContacto',
            'code' => $code,
        ], 'check-vies secondary tab');
    }

    public function testBankAccountsOfAnotherAgentCustomerAreDenied(): void
    {
        $account = new CuentaBancoCliente();
        $account->codcliente = $this->otherCustomer->codcliente;
        $account->descripcion = 'Other account';
        $this->assertTrue($account->save());

        try {
            $tab = ['activetab' => 'EditCuentaBancoCliente'];

            // modificar la cuenta de un cliente ajeno, sin code en la url
            $this->assertAccessDenied(EditCliente::class, [], $tab + [
                'action' => 'edit',
                'code' => $account->codcuenta,
                'codcuenta' => $account->codcuenta,
                'codcliente' => $this->otherCustomer->codcliente,
                'descripcion' => 'Changed',
            ], 'edit bank account');

            // tampoco desde la ficha de un cliente propio, ni para moverla a ese cliente
            $this->assertAccessDenied(EditCliente::class, ['code' => $this->customer->codcliente], $tab + [
                'action' => 'edit',
                'code' => $account->codcuenta,
                'codcuenta' => $account->codcuenta,
                'codcliente' => $this->customer->codcliente,
                'descripcion' => 'Changed',
            ], 'move bank account');

            // añadir una cuenta al cliente ajeno
            $this->assertAccessDenied(EditCliente::class, [], $tab + [
                'action' => 'insert',
                'codcliente' => $this->otherCustomer->codcliente,
                'descripcion' => 'Added',
            ], 'insert bank account');

            // eliminarla, de una en una o seleccionando varias
            $this->assertAccessDenied(EditCliente::class, [], $tab + [
                'action' => 'delete',
                'code' => $account->codcuenta,
            ], 'delete bank account');
            $this->assertAccessDenied(EditCliente::class, ['code' => $this->customer->codcliente], $tab + [
                'action' => 'delete',
                'codes' => [$account->codcuenta],
            ], 'delete bank accounts');

            // la cuenta sigue como estaba y no hay ninguna más
            $accounts = CuentaBancoCliente::allWhereEq('codcliente', $this->otherCustomer->codcliente);
            $this->assertCount(1, $accounts);
            $this->assertSame('Other account', $accounts[0]->descripcion);
            $this->assertCount(0, CuentaBancoCliente::allWhereEq('codcliente', $this->customer->codcliente));
        } finally {
            $account->delete();
        }
    }

    public function testBankAccountsOfOwnCustomerCanBeManaged(): void
    {
        $query = ['code' => $this->customer->codcliente];
        $tab = ['activetab' => 'EditCuentaBancoCliente'];

        // añadir
        $this->runController(EditCliente::class, $query, $tab + [
            'action' => 'insert',
            'codcliente' => $this->customer->codcliente,
            'descripcion' => 'Own account',
        ]);
        $accounts = CuentaBancoCliente::allWhereEq('codcliente', $this->customer->codcliente);
        $this->assertCount(1, $accounts);

        // modificar
        $this->runController(EditCliente::class, $query, $tab + [
            'action' => 'edit',
            'code' => $accounts[0]->codcuenta,
            'codcuenta' => $accounts[0]->codcuenta,
            'codcliente' => $this->customer->codcliente,
            'descripcion' => 'Own account changed',
        ]);
        $this->assertTrue($accounts[0]->reload());
        $this->assertSame('Own account changed', $accounts[0]->descripcion);

        // eliminar
        $this->runController(EditCliente::class, $query, $tab + [
            'action' => 'delete',
            'code' => $accounts[0]->codcuenta,
        ]);
        $this->assertCount(0, CuentaBancoCliente::allWhereEq('codcliente', $this->customer->codcliente));
    }

    public function testOwnCustomerCanBeExported(): void
    {
        $response = $this->runController(EditCliente::class, [
            'code' => $this->customer->codcliente,
            'action' => 'export',
            'option' => 'CSV',
        ], []);

        $this->assertStringContainsString($this->customer->nombre, $response->getContent());
    }

    public function testContactOfAnotherAgentCanNotBeConverted(): void
    {
        $contact = $this->getRandomContact('OwnerDataActionsTest');
        $contact->codagente = $this->otherAgent->codagente;
        $this->assertTrue($contact->save());

        try {
            $this->assertAccessDenied(EditContacto::class, ['code' => $contact->idcontacto], [
                'action' => 'convert-into-customer',
            ], 'convert-into-customer');

            // no se ha creado ningún cliente a partir del contacto
            $contact->reload();
            $this->assertEmpty($contact->codcliente);
        } finally {
            $contact->delete();
        }
    }

    public function testEmailOfAnotherUserIsDenied(): void
    {
        $email = new EmailSent();
        $email->addressee = 'boss@example.com';
        $email->body = 'OwnerDataActionsTest';
        $email->html = '<b>OwnerDataActionsTest</b>';
        $email->nick = $this->otherUser->nick;
        $email->subject = 'OwnerDataActionsTest';
        $this->assertTrue($email->save());

        try {
            $code = (string)$email->id;
            $this->assertAccessDenied(EditEmailSent::class, ['code' => $code], [], 'view');
            $this->assertAccessDenied(EditEmailSent::class, ['code' => $code, 'action' => 'export', 'option' => 'CSV'], [], 'export');
            $this->assertAccessDenied(EditEmailSent::class, ['action' => 'getHtml', 'code' => $code], [], 'getHtml');

            // getHtml carga el email por su cuenta: tampoco sirve indicar otra pestaña activa
            $this->assertAccessDenied(EditEmailSent::class, ['action' => 'getHtml', 'code' => $code], [
                'activetab' => 'ListEmailSent',
            ], 'getHtml secondary tab');
        } finally {
            $email->delete();
        }
    }

    public function testUserCanNotExportAnotherUser(): void
    {
        $this->assertAccessDenied(EditUser::class, [
            'code' => $this->otherUser->nick,
            'action' => 'export',
            'option' => 'CSV',
        ], [], 'export', false);
    }

    public function testCustomerInvoiceActionsCheckOwner(): void
    {
        $own = $this->getRandomCustomerInvoice();
        $other = $this->getRandomCustomerInvoice();
        $this->checkInvoiceActions(EditFacturaCliente::class, 'ListReciboCliente', $own, $other);
    }

    public function testCustomerGroupActionsSkipCustomersOfAnotherAgent(): void
    {
        $group = new GrupoClientes();
        $group->codgrupo = 'OD' . mt_rand(1000, 9999);
        $group->nombre = 'OwnerDataActionsTest';
        $this->assertTrue($group->save());

        try {
            $query = ['code' => $group->codgrupo];
            $codes = [$this->customer->codcliente, $this->otherCustomer->codcliente];

            // la pestaña de clientes sin grupo solo lista los propios
            $this->runController(EditGrupoClientes::class, $query + ['activetab' => 'ListCliente-new'], []);
            $listed = $this->tabCodes('ListCliente-new', 'codcliente');
            $this->assertContains($this->customer->codcliente, $listed);
            $this->assertNotContains($this->otherCustomer->codcliente, $listed);

            // solo se añade al grupo el cliente propio
            $this->runController(EditGrupoClientes::class, $query, ['action' => 'add-customer', 'codes' => $codes]);
            $this->assertSame($group->codgrupo, $this->reloadCustomer($this->customer)->codgrupo);
            $this->assertNull($this->reloadCustomer($this->otherCustomer)->codgrupo);

            // y solo se quita el propio
            $this->otherCustomer->codgrupo = $group->codgrupo;
            $this->assertTrue($this->otherCustomer->save());
            $this->runController(EditGrupoClientes::class, $query, ['action' => 'remove-customer', 'codes' => $codes]);
            $this->assertNull($this->reloadCustomer($this->customer)->codgrupo);
            $this->assertSame($group->codgrupo, $this->reloadCustomer($this->otherCustomer)->codgrupo);

            // sin la restricción se listan y se cambian los dos
            $this->runController(EditGrupoClientes::class, $query + ['activetab' => 'ListCliente'], [], false);
            $this->assertContains($this->otherCustomer->codcliente, $this->tabCodes('ListCliente', 'codcliente'));
            $this->runController(EditGrupoClientes::class, $query, ['action' => 'remove-customer', 'codes' => $codes], false);
            $this->assertNull($this->reloadCustomer($this->otherCustomer)->codgrupo);
        } finally {
            $group->delete();
        }
    }

    public function testCustomerRateActionsSkipCustomersOfAnotherAgent(): void
    {
        $rate = new Tarifa();
        $rate->codtarifa = 'OD' . mt_rand(1000, 9999);
        $rate->nombre = 'OwnerDataActionsTest';
        $this->assertTrue($rate->save());

        try {
            $query = ['code' => $rate->codtarifa];

            // no se asigna la tarifa al cliente ajeno, pero sí al propio
            foreach ([$this->otherCustomer, $this->customer] as $customer) {
                $this->runController(EditTarifa::class, $query, [
                    'action' => 'setcustomerrate',
                    'setcustomerrate' => $customer->codcliente,
                ]);
            }
            $this->assertSame($rate->codtarifa, $this->reloadCustomer($this->customer)->codtarifa);
            $this->assertNull($this->reloadCustomer($this->otherCustomer)->codtarifa);

            // la pestaña de clientes de la tarifa solo lista los propios
            $this->otherCustomer->codtarifa = $rate->codtarifa;
            $this->assertTrue($this->otherCustomer->save());
            $this->runController(EditTarifa::class, $query + ['activetab' => 'ListCliente'], []);
            $listed = $this->tabCodes('ListCliente', 'codcliente');
            $this->assertContains($this->customer->codcliente, $listed);
            $this->assertNotContains($this->otherCustomer->codcliente, $listed);

            // y solo se quita la tarifa al propio
            $this->runController(EditTarifa::class, $query, [
                'action' => 'unsetcustomerrate',
                'codes' => [$this->customer->codcliente, $this->otherCustomer->codcliente],
            ]);
            $this->assertNull($this->reloadCustomer($this->customer)->codtarifa);
            $this->assertSame($rate->codtarifa, $this->reloadCustomer($this->otherCustomer)->codtarifa);

            // sin la restricción se listan y se cambian todos
            $this->runController(EditTarifa::class, $query + ['activetab' => 'ListCliente'], [], false);
            $this->assertContains($this->otherCustomer->codcliente, $this->tabCodes('ListCliente', 'codcliente'));
            $this->runController(EditTarifa::class, $query, [
                'action' => 'unsetcustomerrate',
                'codes' => [$this->otherCustomer->codcliente],
            ], false);
            $this->assertNull($this->reloadCustomer($this->otherCustomer)->codtarifa);
        } finally {
            $rate->delete();
        }
    }

    public function testSecondaryTabsHideRecordsOfAnotherUser(): void
    {
        // dos emails enviados al cliente propio: uno del usuario y otro de otro usuario
        $this->customer->email = 'owner-data-' . mt_rand(1000, 9999) . '@example.com';
        $this->assertTrue($this->customer->save());

        $emails = [];
        foreach ([$this->user, $this->otherUser] as $author) {
            $email = new EmailSent();
            $email->addressee = $this->customer->email;
            $email->body = 'OwnerDataActionsTest';
            $email->nick = $author->nick;
            $email->subject = 'OwnerDataActionsTest';
            $this->assertTrue($email->save());
            $emails[] = $email;
        }

        try {
            $query = ['code' => $this->customer->codcliente, 'activetab' => 'ListEmailSent'];

            // con la restricción, la pestaña solo lista los del usuario, como el listado de emails
            $this->runController(EditCliente::class, $query, []);
            $listed = $this->tabCodes('ListEmailSent', 'id');
            $this->assertContains($emails[0]->id, $listed);
            $this->assertNotContains($emails[1]->id, $listed);

            // sin ella, todos
            $this->runController(EditCliente::class, $query, [], false);
            $listed = $this->tabCodes('ListEmailSent', 'id');
            $this->assertContains($emails[0]->id, $listed);
            $this->assertContains($emails[1]->id, $listed);
        } finally {
            foreach ($emails as $email) {
                $email->delete();
            }
        }
    }

    public function testSupplierInvoiceActionsCheckOwner(): void
    {
        $own = $this->getRandomSupplierInvoice();
        $other = $this->getRandomSupplierInvoice();
        $this->checkInvoiceActions(EditFacturaProveedor::class, 'ListReciboProveedor', $own, $other);
    }

    protected function setUp(): void
    {
        MiniLog::clear();

        $this->agent = $this->getRandomAgent();
        $this->assertTrue($this->agent->save());

        $this->otherAgent = $this->getRandomAgent();
        $this->assertTrue($this->otherAgent->save());

        $this->user = $this->getRandomUser();
        $this->user->codagente = $this->agent->codagente;
        $this->assertTrue($this->user->save());

        $this->otherUser = $this->getRandomUser();
        $this->assertTrue($this->otherUser->save());

        $this->customer = $this->getRandomCustomer('OwnerDataActionsTest');
        $this->customer->codagente = $this->agent->codagente;
        $this->assertTrue($this->customer->save());

        $this->otherCustomer = $this->getRandomCustomer('OwnerDataActionsTest');
        $this->otherCustomer->codagente = $this->otherAgent->codagente;
        $this->assertTrue($this->otherCustomer->save());
    }

    protected function tearDown(): void
    {
        $this->customer->delete();
        $this->otherCustomer->delete();
        $this->user->delete();
        $this->otherUser->delete();
        $this->agent->delete();
        $this->otherAgent->delete();

        $this->logErrors();
    }

    private function assertAccessDenied(string $controllerClass, array $query, array $input, string $label, bool $onlyOwner = true): void
    {
        $label = $controllerClass . ' ' . $label;
        try {
            $response = $this->runController($controllerClass, $query, $input, $onlyOwner);
            $this->fail($label . ' not denied: ' . substr((string)$response->getContent(), 0, 200));
        } catch (KernelException $exception) {
            $this->assertEquals('AccessDenied', $exception->handler, $label);
        }
    }

    /**
     * Las acciones propias de las facturas (paid, new-refund, generate-receipts) se ejecutan antes
     * de la comprobación general de propietario: cada una debe comprobar la factura sobre la que actúa.
     */
    private function checkInvoiceActions(string $controllerClass, string $receiptsTab, $own, $other): void
    {
        $own->nick = $this->user->nick;
        $this->assertTrue($own->save());
        $other->codagente = $this->otherAgent->codagente;
        $other->nick = $this->otherUser->nick;
        $this->assertTrue($other->save());

        $generator = new ReceiptGenerator();
        foreach ([$own, $other] as $invoice) {
            if (empty($invoice->getReceipts())) {
                $this->assertTrue($generator->generate($invoice));
            }
        }
        $ownReceipt = $own->getReceipts()[0];
        $otherReceipt = $other->getReceipts()[0];
        $otherLine = $other->getLines()[0];

        // las pestañas de listado consultan el método de la petición
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';

        try {
            // no se puede pagar el recibo de una factura ajena, ni desde la factura propia ni sin factura
            foreach ([['code' => $own->id()], []] as $query) {
                $this->runController($controllerClass, $query, [
                    'action' => 'paid',
                    'activetab' => $receiptsTab,
                    'codes' => [$otherReceipt->id()],
                ]);
                $this->assertTrue($otherReceipt->reload());
                $this->assertFalse((bool)$otherReceipt->pagado, 'paid ' . json_encode($query));
                $this->assertNotEquals($this->user->nick, $otherReceipt->nick);
            }

            // tampoco indicando otra pestaña activa
            $this->runController($controllerClass, ['code' => $own->id()], [
                'action' => 'paid',
                'activetab' => 'refunds',
                'codes' => [$other->id()],
            ]);
            $this->assertTrue($other->reload());
            $this->assertNotEquals($this->user->nick, $other->nick);

            // no se puede crear una rectificativa de una factura ajena
            $this->runController($controllerClass, ['code' => $own->id()], [
                'action' => 'new-refund',
                'activetab' => 'refunds',
                'idfactura' => $other->id(),
                'refund_' . $otherLine->id() => '1',
            ]);
            $this->assertEmpty($other->getRefunds());
            $this->assertTrue($other->reload());
            $this->assertTrue((bool)$other->editable);

            // ni regenerar sus recibos
            $this->assertAccessDenied($controllerClass, ['code' => $other->id()], [
                'action' => 'generate-receipts',
                'number' => '3',
            ], 'generate-receipts');
            $this->assertCount(1, $other->getReceipts());

            // el recibo de la factura propia sí se puede pagar
            $this->runController($controllerClass, ['code' => $own->id()], [
                'action' => 'paid',
                'activetab' => $receiptsTab,
                'codes' => [$ownReceipt->id()],
            ]);
            $this->assertTrue($ownReceipt->reload());
            $this->assertTrue((bool)$ownReceipt->pagado);
        } finally {
            if (null === $method) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }

            foreach ([$own, $other] as $invoice) {
                foreach ($invoice->getRefunds() as $refund) {
                    $refund->delete();
                }
                foreach ($invoice->getReceipts() as $receipt) {
                    $receipt->pagado = false;
                    $receipt->save();
                }
                $invoice->reload();
                $invoice->delete();
                $invoice->getSubject()->delete();
            }
        }
    }

    private function reloadCustomer(Cliente $customer): Cliente
    {
        $reloaded = new Cliente();
        $this->assertTrue($reloaded->load($customer->codcliente));
        return $reloaded;
    }

    private function runController(string $controllerClass, array $query, array $input, bool $onlyOwner = true): Response
    {
        $pageName = substr(strrchr($controllerClass, '\\'), 1);
        $controller = new $controllerClass($pageName, '/' . $pageName);

        // token válido, para que la acción no se rechace por otro motivo
        $controller->multiRequestProtection->clearSeed();
        $controller->multiRequestProtection->addSeed($this->user->nick);
        $input['multireqtoken'] = $controller->multiRequestProtection->newToken();
        $controller->multiRequestProtection->clearSeed();
        $controller->request = new Request(['query' => $query, 'request' => $input]);

        // el constructor lee la pestaña activa de la petición original
        if (isset($input['activetab'])) {
            $controller->active = $input['activetab'];
        }

        // usuario con todos los permisos sobre la página, pero solo sobre sus datos
        $permissions = new ControllerPermissions();
        $permissions->set(true, 1, true, true, $onlyOwner);
        $permissions->allowExport = true;

        $response = new Response();
        $response->disableSend(true);
        $this->controller = $controller;
        $controller->privateCore($response, $this->user, $permissions);

        return $response;
    }

    /** Devuelve los valores de una columna de los registros cargados en una pestaña del último controlador. */
    private function tabCodes(string $viewName, string $column): array
    {
        return array_map(fn($row) => $row->{$column}, $this->controller->views[$viewName]->cursor);
    }
}
