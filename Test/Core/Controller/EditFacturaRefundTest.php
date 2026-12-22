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
use FacturaScripts\Core\Controller\EditFacturaCliente;
use FacturaScripts\Core\Controller\EditFacturaProveedor;
use FacturaScripts\Core\Model\FacturaCliente;
use FacturaScripts\Core\Model\FacturaProveedor;
use FacturaScripts\Core\Model\User;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

/**
 * Creación de rectificativas desde la pestaña Devoluciones de las facturas de cliente y de proveedor.
 */
final class EditFacturaRefundTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
    }

    public function testRefundFreeLineOfPaidCustomerInvoice(): void
    {
        $this->checkPaidRefund($this->getRandomCustomerInvoice(), $this->getCustomerController(), true);
    }

    public function testRefundFreeLineOfPaidSupplierInvoice(): void
    {
        $this->checkPaidRefund($this->getRandomSupplierInvoice(), $this->getSupplierController(), true);
    }

    public function testRefundPaidCustomerInvoice(): void
    {
        $this->checkPaidRefund($this->getRandomCustomerInvoice(), $this->getCustomerController());
    }

    public function testRefundPaidSupplierInvoice(): void
    {
        $this->checkPaidRefund($this->getRandomSupplierInvoice(), $this->getSupplierController());
    }

    /**
     * Paga la factura, crea su rectificativa con el controlador y comprueba que queda pagada y con el estado elegido.
     * Con $onlyFreeLine solo devuelve una línea gratuita, así que la rectificativa es de total 0 y no tiene recibos.
     *
     * @param FacturaCliente|FacturaProveedor $invoice
     * @param EditFacturaCliente|EditFacturaProveedor $controller
     */
    private function checkPaidRefund($invoice, $controller, bool $onlyFreeLine = false): void
    {
        $user = $this->getRandomUser();
        $this->assertTrue($user->save(), 'can-not-save-user');

        // añadimos una línea gratuita, si hace falta
        $lines = $invoice->getLines();
        if ($onlyFreeLine) {
            $freeLine = $invoice->getNewLine();
            $freeLine->cantidad = 1;
            $freeLine->descripcion = 'free';
            $freeLine->pvpunitario = 0;
            $this->assertTrue($freeLine->save(), 'can-not-save-free-line');
            $lines = [$freeLine];
        }

        // pagamos los recibos de la factura
        foreach ($invoice->getReceipts() as $receipt) {
            $receipt->pagado = true;
            $this->assertTrue($receipt->save(), 'can-not-pay-receipt');
        }
        $this->assertTrue($invoice->reload(), 'can-not-reload-invoice');
        $this->assertTrue($invoice->pagada, 'invoice-should-be-paid');

        // elegimos un estado no editable para la rectificativa
        $idestado = null;
        foreach ($invoice->getAvailableStatus() as $status) {
            if ($status->activo && false === $status->editable && empty($status->generadoc)) {
                $idestado = $status->idestado;
                break;
            }
        }
        $this->assertNotNull($idestado, 'no-status-found');

        // devolvemos las líneas elegidas
        $data = [
            'codserie' => $invoice->codserie,
            'fecha' => Tools::date(),
            'idestado' => $idestado,
            'idfactura' => $invoice->idfactura,
        ];
        foreach ($lines as $line) {
            $data['refund_' . $line->idlinea] = $line->cantidad;
        }
        $this->runRefund($controller, $user, $data);

        // la rectificativa debe quedar pagada, igual que sus recibos, y con el estado elegido
        $refunds = $invoice::all([Where::eq('idfacturarect', $invoice->idfactura)]);
        $this->assertCount(1, $refunds, 'refund-not-created');
        $receipts = $refunds[0]->getReceipts();
        if ($onlyFreeLine) {
            $this->assertEquals(0, $refunds[0]->total, 'refund-total-should-be-zero');
            $this->assertEmpty($receipts, 'refund-should-not-have-receipts');
        } else {
            $this->assertNotEmpty($receipts, 'refund-without-receipts');
        }
        foreach ($receipts as $receipt) {
            $this->assertTrue($receipt->pagado, 'refund-receipt-should-be-paid');
        }
        $this->assertTrue($refunds[0]->pagada, 'refund-should-be-paid');
        $this->assertEquals($idestado, $refunds[0]->idestado, 'refund-should-use-status');

        // limpiamos (primero la rectificativa, luego la original)
        $this->unlockAndDelete($refunds[0]);
        $invoice->reload();
        $subject = $invoice->getSubject();
        $this->unlockAndDelete($invoice);
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'can-not-delete-contact');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
        $this->assertTrue($user->delete(), 'can-not-delete-user');
    }

    private function getCustomerController(): EditFacturaCliente
    {
        return new class ('EditFacturaCliente') extends EditFacturaCliente {
            public function exec(): bool
            {
                $this->response = new Response();
                return $this->newRefundAction();
            }
        };
    }

    private function getSupplierController(): EditFacturaProveedor
    {
        return new class ('EditFacturaProveedor') extends EditFacturaProveedor {
            public function exec(): bool
            {
                $this->response = new Response();
                return $this->newRefundAction();
            }
        };
    }

    /**
     * Ejecuta la acción de crear la rectificativa con un usuario con permisos y un token válido.
     *
     * @param EditFacturaCliente|EditFacturaProveedor $controller
     */
    private function runRefund($controller, User $user, array $data): void
    {
        $controller->user = $user;
        $controller->permissions = new ControllerPermissions();
        $controller->permissions->set(true, 1, false, true);

        $controller->multiRequestProtection->clearSeed();
        $controller->multiRequestProtection->addSeed($user->nick);
        $data['multireqtoken'] = $controller->multiRequestProtection->newToken();

        $controller->request = new Request(['request' => $data]);

        // devuelve false cuando crea la rectificativa y redirige a ella
        $this->assertFalse($controller->exec(), 'refund-failed');
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }

    /**
     * Elimina una factura, devolviéndola antes a un estado editable si hace falta.
     *
     * @param FacturaCliente|FacturaProveedor $invoice
     */
    private function unlockAndDelete($invoice): void
    {
        if (false === $invoice->editable) {
            foreach ($invoice->getAvailableStatus() as $status) {
                if ($status->editable && $status->activo) {
                    $invoice->idestado = $status->idestado;
                    $this->assertTrue($invoice->save(), 'can-not-unlock-invoice');
                    break;
                }
            }
        }

        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');
    }
}
