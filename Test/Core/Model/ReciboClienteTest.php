<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2022-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Test\Core\Model;

use Closure;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Lib\ReceiptGenerator;
use FacturaScripts\Core\Model\Base\ModelCore;
use FacturaScripts\Core\Model\Base\SalesDocument;
use FacturaScripts\Core\Model\AlbaranCliente;
use FacturaScripts\Core\Model\Asiento;
use FacturaScripts\Core\Model\Cliente;
use FacturaScripts\Core\Model\Divisa;
use FacturaScripts\Core\Model\FacturaCliente;
use FacturaScripts\Core\Model\FormaPago;
use FacturaScripts\Core\Model\PagoCliente;
use FacturaScripts\Core\Model\PedidoCliente;
use FacturaScripts\Core\Model\ReciboCliente;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class ReciboClienteTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var int|null */
    public static $blockedPayment;

    /** @var int|null */
    public static $blockedReceipt;

    /** @var string|null Divisa de la empresa que hay que restaurar al terminar el test. */
    private $oldCurrency;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
        self::installAccountingPlan();
    }

    public function testCantChangeReceiptInvoice(): void
    {
        // creamos dos facturas
        $invoice1 = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice1->exists(), 'can-not-create-random-invoice');
        $invoice2 = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice2->exists(), 'can-not-create-random-invoice');

        // obtenemos el recibo de la primera factura
        $receipts = $invoice1->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $receipt = $receipts[0];

        // guardar con el mismo idfactura como cadena (como llega del formulario) debe funcionar
        $receipt->idfactura = (string)$invoice1->idfactura;
        $this->assertTrue($receipt->save(), 'can-not-save-receipt-same-invoice');

        // no se puede mover el recibo a otra factura
        $receipt->idfactura = $invoice2->idfactura;
        $this->assertFalse($receipt->save(), 'can-move-receipt-to-another-invoice');

        // ni dejarlo sin factura
        $receipt->idfactura = null;
        $this->assertFalse($receipt->save(), 'can-remove-receipt-invoice');

        // comprobamos que el recibo sigue en la primera factura
        $this->assertTrue($receipt->reload(), 'can-not-reload-receipt');
        $this->assertEquals($invoice1->idfactura, $receipt->idfactura, 'receipt-invoice-changed');
        $this->assertCount(1, $invoice1->getReceipts(), 'bad-invoice1-receipts-count');
        $this->assertCount(1, $invoice2->getReceipts(), 'bad-invoice2-receipts-count');

        // eliminamos las facturas y sus sujetos
        foreach ([$invoice1, $invoice2] as $invoice) {
            $subject = $invoice->getSubject();
            $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');
            $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
            $this->assertTrue($subject->delete(), 'can-not-delete-subject');
        }
    }

    public function testCreateInvoiceCreateReceipt(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // comprobamos que existe un recibo para esta factura
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');

        // obtenemos el subject de la factura
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // comprobamos que el recibo se ha eliminado
        foreach ($receipts as $receipt) {
            $this->assertFalse($receipt->exists());
        }

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testCreateInvoiceOnPastDate(): void
    {
        // creamos una factura de ayer
        $yesterday = date(ModelCore::DATE_STYLE, strtotime('-1 day'));
        $invoice = $this->getRandomCustomerInvoice($yesterday);
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // comprobamos que existe un recibo de ayer para esta factura
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $this->assertEquals($yesterday, $receipts[0]->fecha);

        // obtenemos el subject de la factura
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testCreatePaidInvoiceOnPastDate(): void
    {
        // creamos una forma de pago pagada
        $payMethod = new FormaPago();
        $payMethod->descripcion = 'test';
        $payMethod->plazovencimiento = 0;
        $payMethod->tipovencimiento = 'days';
        $payMethod->pagado = true;
        $this->assertTrue($payMethod->save(), 'cant-save-forma-pago');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'cant-create-customer');

        // creamos una factura de ayer
        $yesterday = date(ModelCore::DATE_STYLE, strtotime('-1 day'));
        $invoice = new FacturaCliente();
        $invoice->setSubject($customer);
        $invoice->setDate($yesterday, $invoice->hora);
        $invoice->codpago = $payMethod->codpago;
        $this->assertTrue($invoice->save(), 'can-not-create-invoice');

        // añadimos una línea a la factura
        $newLine = $invoice->getNewLine();
        $newLine->cantidad = 1;
        $newLine->descripcion = 'test';
        $newLine->pvpunitario = 100;
        $this->assertTrue($newLine->save(), 'cant-add-invoice-line');

        // recalculamos
        $lines = $invoice->getLines();
        $this->assertTrue(Calculator::calculate($invoice, $lines, true), 'cant-update-invoice');

        // comprobamos que la factura está pagada
        $this->assertTrue($invoice->pagada, 'invoice-unpaid');

        // comprobamos que existe un recibo pagado de ayer para esta factura
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $this->assertTrue($receipts[0]->pagado, 'unpaid-receipt');
        $this->assertEquals($yesterday, $receipts[0]->fecha, 'bad-receipt-date');
        $this->assertEquals($yesterday, $receipts[0]->vencimiento, 'bad-receipt-expiration');
        $this->assertEquals($yesterday, $receipts[0]->fechapago, 'bad-receipt-payment-date');

        // eliminamos
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'can-not-delete-customer');
        $this->assertTrue($payMethod->delete(), 'can-not-delete-forma-pago');
    }

    public function testCustomerPaymentDays(): void
    {
        // creamos una forma de pago con vencimiento de 0 días
        $payMethod = new FormaPago();
        $payMethod->descripcion = 'test';
        $payMethod->plazovencimiento = 0;
        $payMethod->tipovencimiento = 'days';
        $payMethod->pagado = false;
        $this->assertTrue($payMethod->save(), 'cant-save-forma-pago');

        // creamos un cliente con días de pago 1 y 15
        $customer = $this->getRandomCustomer();
        $customer->diaspago = '1,15';
        $this->assertTrue($customer->save(), 'cant-create-customer');

        // creamos una factura con fecha del día 10 de marzo
        $invoice = new FacturaCliente();
        $invoice->setSubject($customer);
        $date = date('10-03-Y');
        $invoice->setDate($date, $invoice->hora);
        $invoice->codpago = $payMethod->codpago;
        $this->assertTrue($invoice->save(), 'can-not-create-invoice');

        // añadimos una línea a la factura
        $newLine = $invoice->getNewLine();
        $newLine->cantidad = 1;
        $newLine->descripcion = 'test';
        $newLine->pvpunitario = 100;
        $this->assertTrue($newLine->save(), 'cant-add-invoice-line');

        // recalculamos
        $lines = $invoice->getLines();
        $this->assertTrue(Calculator::calculate($invoice, $lines, true), 'cant-update-invoice');

        // comprobamos que el recibo tiene vencimiento el día 15 de marzo
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $vencimiento10 = date('15-03-Y');
        $this->assertEquals($vencimiento10, $receipts[0]->vencimiento, 'bad-receipt-expiration');

        // eliminamos el recibo
        $this->assertTrue($receipts[0]->delete(), 'can-not-delete-receipt');

        // ahora cambiamos los días de pago a 1 y 7
        $customer->diaspago = '1,7';
        $this->assertTrue($customer->save(), 'cant-update-customer');

        // generados el recibo de nuevo
        $generator = new ReceiptGenerator();
        $generator->generate($invoice);

        // comprobamos que el recibo tiene vencimiento el día 1 de abril
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $vencimiento20 = date('01-04-Y');
        $this->assertEquals($vencimiento20, $receipts[0]->vencimiento, 'bad-receipt-expiration');

        // eliminamos
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'can-not-delete-customer');
        $this->assertTrue($payMethod->delete(), 'can-not-delete-forma-pago');
    }

    public function testCustomerPaymentDaysExpiration(): void
    {
        // creamos un cliente con día de pago 25
        $customer = $this->getRandomCustomer();
        $customer->diaspago = '25';
        $this->assertTrue($customer->save(), 'cant-create-customer');

        $receipt = new ReciboCliente();
        $receipt->codcliente = $customer->codcliente;

        // el vencimiento cae en el propio día de pago
        $receipt->setExpiration('25-12-2026');
        $this->assertEquals('25-12-2026', $receipt->vencimiento);

        // el vencimiento cae un día después, en un mes de 31 días: pasa al 25 del mes siguiente
        $receipt->setExpiration('26-12-2026');
        $this->assertEquals('25-01-2027', $receipt->vencimiento);

        // día de pago 30: en febrero se usa el último día del mes
        $customer->diaspago = '30';
        $this->assertTrue($customer->save(), 'cant-update-customer');
        $receipt->setExpiration('31-01-2027');
        $this->assertEquals('28-02-2027', $receipt->vencimiento);
        $receipt->setExpiration('10-02-2028');
        $this->assertEquals('29-02-2028', $receipt->vencimiento);

        // varios días de pago: se elige el más próximo
        $customer->diaspago = '10,25';
        $this->assertTrue($customer->save(), 'cant-update-customer');
        $receipt->setExpiration('26-12-2026');
        $this->assertEquals('10-01-2027', $receipt->vencimiento);

        // sin días de pago, la fecha no cambia
        $customer->diaspago = '';
        $this->assertTrue($customer->save(), 'cant-update-customer');
        $receipt->setExpiration('26-12-2026');
        $this->assertEquals('26-12-2026', $receipt->vencimiento);

        // eliminamos
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'can-not-delete-customer');
    }

    public function testReceiptWithNullPaid(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // la columna pagado no admite nulos: un recibo con pagado nulo se guarda como no pagado
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $receipt = $receipts[0];
        $receipt->pagado = null;
        $this->assertTrue($receipt->save(), 'can-not-save-receipt-with-null-paid');
        $this->assertTrue($receipt->reload(), 'can-not-reload-receipt');
        $this->assertFalse($receipt->pagado, 'receipt-paid');
        $this->assertNull($receipt->fechapago, 'receipt-with-payment-date');

        // eliminamos
        $subject = $invoice->getSubject();
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testReceiptsTotalGreaterThanInvoice(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // aumentamos el total y marcamos como pagados
        foreach ($invoice->getReceipts() as $receipt) {
            $receipt->importe += 10;
            $receipt->pagado = true;
            $this->assertTrue($receipt->save(), 'can-not-set-paid-receipt');
        }

        // comprobamos que la factura está pagada
        $invoice->load($invoice->primaryColumnValue());
        $this->assertTrue($invoice->pagada, 'invoice-unpaid');

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testUpdateAndCreateReceipts(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // modificamos el recibo existente para reducir el importe a 1, y nos guardamos el resto
        $resto = 0;
        foreach ($invoice->getReceipts() as $receipt) {
            $resto = $receipt->importe - 1;

            $receipt->importe = 1;
            $this->assertTrue($receipt->save(), 'can-not-update-receipt-1');
            break;
        }

        // creamos un nuevo recibo
        $newReceipt = new ReciboCliente();
        $newReceipt->codcliente = $invoice->codcliente;
        $newReceipt->coddivisa = $invoice->coddivisa;
        $newReceipt->idempresa = $invoice->idempresa;
        $newReceipt->idfactura = $invoice->idfactura;
        $newReceipt->importe = $resto;
        $newReceipt->setPaymentMethod($invoice->codpago);
        $this->assertTrue($newReceipt->save(), 'can-not-create-receipt-1');

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testUpdateReceiptsUpdateInvoice(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // eliminamos los recibos
        foreach ($invoice->getReceipts() as $receipt) {
            $this->assertTrue($receipt->delete(), 'can-not-delete-receipt');
        }

        // creamos 3 recibos
        $generator = new ReceiptGenerator();
        $this->assertTrue($generator->generate($invoice, 3), 'can-not-create-new-receipts');
        $this->assertCount(3, $invoice->getReceipts(), 'bad-invoice-receipts-count');

        // marcamos todos como pagados
        foreach ($invoice->getReceipts() as $receipt) {
            $receipt->pagado = true;
            $this->assertTrue($receipt->save(), 'can-not-set-paid-receipt');
        }

        // comprobamos que la factura está pagada
        $invoice->load($invoice->primaryColumnValue());
        $this->assertTrue($invoice->pagada, 'invoice-unpaid');

        // marcamos un recibo como impagado
        foreach ($invoice->getReceipts() as $receipt) {
            $receipt->pagado = false;
            $this->assertTrue($receipt->save(), 'can-not-set-unpaid-receipt');
            break;
        }

        // comprobamos que la factura está impagada
        $invoice->load($invoice->primaryColumnValue());
        $this->assertFalse($invoice->pagada, 'invoice-paid');

        // marcamos todos como pagados
        foreach ($invoice->getReceipts() as $receipt) {
            $receipt->pagado = true;
            $this->assertTrue($receipt->save(), 'can-not-set-paid-receipt');
        }

        // comprobamos que la factura está pagada
        $invoice->load($invoice->primaryColumnValue());
        $this->assertTrue($invoice->pagada, 'invoice-unpaid');

        // eliminamos un recibo
        foreach ($invoice->getReceipts() as $receipt) {
            $this->assertTrue($receipt->delete(), 'can-not-delete-receipt');
            break;
        }

        // comprobamos que la factura está impagada
        $invoice->load($invoice->primaryColumnValue());
        $this->assertFalse($invoice->pagada, 'invoice-paid');

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testUpdateInvoiceWithPaidReceipt(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // marcamos el recibo como pagado
        $receipt = $invoice->getReceipts()[0];
        $receipt->pagado = true;
        $this->assertTrue($receipt->save(), 'can-not-set-paid-receipt');

        // comprobamos que la factura está pagada
        $invoice->load($invoice->primaryColumnValue());
        $this->assertTrue($invoice->pagada, 'invoice-unpaid');

        // añadimos una línea con precio 0
        $newLine = $invoice->getNewLine();
        $newLine->cantidad = 1;
        $newLine->descripcion = 'test';
        $newLine->pvpunitario = 0;
        $this->assertTrue($newLine->save(), 'can-not-create-new-line');

        // forzamos a que se recalcule la factura
        $invoice->fecha = date('d-m-Y', strtotime('+1 day'));
        $lines = $invoice->getLines();
        $this->assertTrue(Calculator::calculate($invoice, $lines, true), 'can-not-calculate-invoice');

        // comprobamos que la factura sigue pagada
        $invoice->load($invoice->primaryColumnValue());
        $this->assertTrue($invoice->pagada, 'invoice-unpaid');

        // comprobamos que solamente hay un recibo
        $this->assertCount(1, $invoice->getReceipts(), 'bad-invoice-receipts-count');

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testPayReceiptUpdatesCustomerRisk(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // eliminamos sus recibos
        foreach ($invoice->getReceipts() as $receipt) {
            $this->assertTrue($receipt->delete(), 'can-not-delete-receipt');
        }

        // creamos dos recibos
        $generator = new ReceiptGenerator();
        $this->assertTrue($generator->generate($invoice, 2), 'can-not-create-new-receipts');

        // marcamos los recibos como impagados
        foreach ($invoice->getReceipts() as $receipt) {
            $receipt->pagado = false;
            $this->assertTrue($receipt->save(), 'can-not-set-unpaid-receipt');
        }

        // comprobamos que el cliente tiene un riesgo igual al total de la factura
        $customer = $invoice->getSubject();
        $this->assertEquals($invoice->total, $customer->riesgoalcanzado, 'bad-customer-risk');

        // nos guardamos el riesgo antes de pagar el recibo
        $risk = $customer->riesgoalcanzado;

        // marcamos un recibo como pagado
        foreach ($invoice->getReceipts() as $receipt) {
            $receipt->pagado = true;
            $this->assertTrue($receipt->save(), 'can-not-set-paid-receipt');
            break;
        }

        // comprobamos que el riesgo es menor que el anterior
        $customer->load($customer->primaryColumnValue());
        $this->assertLessThan($risk, $customer->riesgoalcanzado, 'bad-customer-risk');

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testCustomerRiskConvertsForeignOrder(): void
    {
        $this->setCompanyCurrency('EUR');
        $customer = $this->newRiskCustomer(5000);

        // 10.000 MXN a 20 pesos por euro son 500 euros
        $order = $this->newRiskDocument(new PedidoCliente(), $customer, 10000, 'MXN', 20);
        $this->assertCustomerRisk(500, $customer);

        // el cliente no ha llegado a su límite, así que admite otro pedido
        $order2 = $this->newRiskDocument(new PedidoCliente(), $customer, 100, 'EUR', 1);
        $this->assertCustomerRisk(600, $customer);

        $this->deleteRiskData($customer, [$order2, $order]);
    }

    public function testCustomerRiskConvertsForeignInvoice(): void
    {
        $this->setCompanyCurrency('EUR');
        $customer = $this->newRiskCustomer(5000);

        // 4.500 GBP a 0,85 libras por euro son 5.294,12 euros
        $invoice = $this->newRiskDocument(new FacturaCliente(), $customer, 4500, 'GBP', 0.85);
        $this->assertCustomerRisk(5294.12, $customer);

        // el cliente ha superado su límite, así que no admite otro pedido
        $order = new PedidoCliente();
        $this->assertTrue($order->setSubject($customer), 'can-not-set-customer');
        $order->total = $order->neto = 100;
        $this->assertFalse($order->save(), 'customer-over-maximum-risk');

        $this->deleteRiskData($customer, [$invoice]);
    }

    public function testCustomerRiskWithPartPaidForeignInvoice(): void
    {
        $this->setCompanyCurrency('EUR');
        $customer = $this->newRiskCustomer();
        $invoice = $this->newRiskDocument(new FacturaCliente(), $customer, 10000, 'MXN', 20);

        // sustituimos sus recibos por dos de 5.000 MXN
        foreach ($invoice->getReceipts() as $receipt) {
            $this->assertTrue($receipt->delete(), 'can-not-delete-receipt');
        }
        $generator = new ReceiptGenerator();
        $this->assertTrue($generator->generate($invoice, 2), 'can-not-create-new-receipts');
        $receipts = $invoice->getReceipts();
        $this->assertCount(2, $receipts, 'bad-invoice-receipts-count');
        $this->assertCustomerRisk(500, $customer);

        // pagamos uno: quedan 5.000 MXN, que son 250 euros
        $receipts[0]->pagado = true;
        $this->assertTrue($receipts[0]->save(), 'can-not-set-paid-receipt');
        $this->assertCustomerRisk(250, $customer);

        $this->deleteRiskData($customer, [$invoice]);
    }

    public function testCustomerRiskWithNonEuroCompany(): void
    {
        // la empresa trabaja en una divisa de la que hacen falta 2 unidades por euro
        $currency = new Divisa();
        $currency->coddivisa = 'TSR';
        $currency->descripcion = 'Test risk';
        $currency->tasaconv = 2;
        $this->assertTrue($currency->save(), 'can-not-save-currency');

        $this->setCompanyCurrency($currency->coddivisa);
        $customer = $this->newRiskCustomer();
        $order1 = $this->newRiskDocument(new PedidoCliente(), $customer, 50, 'TSR', 2);
        $this->assertCustomerRisk(50, $customer);

        // 100 EUR son 200 TSR
        $order2 = $this->newRiskDocument(new PedidoCliente(), $customer, 100, 'EUR', 1);
        $this->assertCustomerRisk(250, $customer);

        // 1.000 MXN a 20 pesos por euro son 50 EUR, es decir, 100 TSR
        $order3 = $this->newRiskDocument(new PedidoCliente(), $customer, 1000, 'MXN', 20);
        $this->assertCustomerRisk(350, $customer);

        $this->deleteRiskData($customer, [$order3, $order2, $order1]);
        $this->restoreCompanyCurrency();
        $this->assertTrue($currency->delete(), 'can-not-delete-currency');
    }

    public function testCustomerRiskWithoutConversion(): void
    {
        $this->setCompanyCurrency('EUR');
        $customer = $this->newRiskCustomer();

        // los documentos en la divisa de la empresa no se convierten, sea cual sea su tasa
        $docs = [
            $this->newRiskDocument(new FacturaCliente(), $customer, 1234.56, 'EUR', 1),
            $this->newRiskDocument(new AlbaranCliente(), $customer, 0.07, 'EUR', 1),
            $this->newRiskDocument(new PedidoCliente(), $customer, 99.99, 'EUR', 1.5),
        ];
        $this->assertCustomerRisk(1334.62, $customer);

        // tampoco los que tienen una tasa vacía, 0 o negativa
        $docs[] = $this->newRiskDocument(new PedidoCliente(), $customer, 100, 'MXN', null);
        $docs[] = $this->newRiskDocument(new PedidoCliente(), $customer, 100, 'MXN', 0);
        $docs[] = $this->newRiskDocument(new PedidoCliente(), $customer, 100, 'MXN', -20);
        $this->assertCustomerRisk(1634.62, $customer);

        $this->deleteRiskData($customer, $docs);
    }

    public function testCustomerRiskIsRoundedOnce(): void
    {
        $this->setCompanyCurrency('EUR');
        // 1 / 3 + 1 / 3 son 0,67, pero redondeando cada documento serían 0,66
        $customer = $this->newRiskCustomer();
        $note = $this->newRiskDocument(new AlbaranCliente(), $customer, 1, 'MXN', 3);
        $order = $this->newRiskDocument(new PedidoCliente(), $customer, 1, 'MXN', 3);
        $this->assertCustomerRisk(0.67, $customer);

        $this->deleteRiskData($customer, [$order, $note]);
    }

    public function testPayReceiptCreatesPayment(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // comprobamos que existe un recibo impagado
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $this->assertFalse($receipts[0]->pagado, 'receipt-should-be-unpaid');

        // comprobamos que no hay pagos
        $this->assertCount(0, $receipts[0]->getPayments(), 'should-have-no-payments');

        // marcamos el recibo como pagado
        $receipts[0]->pagado = true;
        $this->assertTrue($receipts[0]->save(), 'can-not-set-paid-receipt');

        // comprobamos que se ha creado un pago
        $payments = $receipts[0]->getPayments();
        $this->assertCount(1, $payments, 'should-have-one-payment');
        $this->assertEquals($receipts[0]->importe, $payments[0]->importe, 'bad-payment-amount');
        $this->assertEquals($receipts[0]->idrecibo, $payments[0]->idrecibo, 'bad-payment-receipt-id');

        // comprobamos que el pago tiene un asiento
        $this->assertNotEmpty($payments[0]->idasiento, 'payment-should-have-accounting-entry');

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testPayReceiptWithBankFeesAccounting(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // obtenemos el recibo impagado
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');

        // marcamos el recibo como pagado con gastos bancarios
        $receipts[0]->gastos = 10.0;
        $receipts[0]->pagado = true;
        $this->assertTrue($receipts[0]->save(), 'can-not-set-paid-receipt');

        // obtenemos el pago y comprobamos que arrastra los gastos y tiene asiento
        $payments = $receipts[0]->getPayments();
        $this->assertCount(1, $payments, 'should-have-one-payment');
        $this->assertEqualsWithDelta(10.0, $payments[0]->gastos, 0.001, 'bad-payment-expenses');
        $this->assertNotEmpty($payments[0]->idasiento, 'payment-should-have-accounting-entry');

        // cargamos el asiento del pago
        $entry = new Asiento();
        $this->assertTrue($entry->load($payments[0]->idasiento), 'can-not-load-accounting-entry');

        // el asiento debe estar cuadrado
        $this->assertTrue($entry->isBalanced(), 'accounting-entry-not-balanced');

        // los gastos bancarios no deben inflar los totales: el movimiento del asiento
        // (debe = haber) debe coincidir con el importe del recibo, no con importe + gastos
        $debe = 0.0;
        $haber = 0.0;
        foreach ($entry->getLines() as $line) {
            $debe += $line->debe;
            $haber += $line->haber;
        }
        $this->assertEqualsWithDelta($receipts[0]->importe, $debe, 0.001, 'bad-accounting-entry-debit');
        $this->assertEqualsWithDelta($receipts[0]->importe, $haber, 0.001, 'bad-accounting-entry-credit');

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testUnpayReceiptWithBankFeesReversesAccounting(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // obtenemos el recibo impagado
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');

        // marcamos el recibo como pagado con gastos bancarios
        $receipts[0]->gastos = 10.0;
        $receipts[0]->pagado = true;
        $this->assertTrue($receipts[0]->save(), 'can-not-set-paid-receipt');

        // desmarcamos el recibo como pagado
        $receipts[0]->pagado = false;
        $this->assertTrue($receipts[0]->save(), 'can-not-set-unpaid-receipt');

        // debe haber dos pagos: el cobro y su anulación
        $payments = $receipts[0]->getPayments();
        $this->assertCount(2, $payments, 'should-have-two-payments');

        // la anulación debe deshacer el cobro: el saldo de cada subcuenta en los dos asientos es cero
        $balances = [];
        foreach ($payments as $payment) {
            $this->assertNotEmpty($payment->idasiento, 'payment-should-have-accounting-entry');

            $entry = new Asiento();
            $this->assertTrue($entry->load($payment->idasiento), 'can-not-load-accounting-entry');
            $this->assertTrue($entry->isBalanced(), 'accounting-entry-not-balanced');
            foreach ($entry->getLines() as $line) {
                $balances[$line->codsubcuenta] = ($balances[$line->codsubcuenta] ?? 0.0) + $line->debe - $line->haber;
            }
        }
        foreach ($balances as $code => $balance) {
            $this->assertEqualsWithDelta(0.0, $balance, 0.001, 'bad-balance-after-unpay-' . $code);
        }

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testPaidReceiptFeesCanNotChange(): void
    {
        // creamos una factura
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');

        // marcamos el recibo como pagado con gastos bancarios
        $receipt = $invoice->getReceipts()[0];
        $receipt->gastos = 10.0;
        $receipt->pagado = true;
        $this->assertTrue($receipt->save(), 'can-not-set-paid-receipt');

        // no se pueden cambiar los gastos de un recibo pagado
        $receipt->gastos = 0.0;
        $this->assertFalse($receipt->save(), 'paid-receipt-fees-changed');

        // tampoco cambiándolos a la vez que se desmarca el recibo
        $receipt->pagado = false;
        $this->assertFalse($receipt->save(), 'paid-receipt-fees-changed-on-unpay');

        // el recibo sigue pagado, con los gastos originales y un único pago
        $fresh = new ReciboCliente();
        $this->assertTrue($fresh->load($receipt->idrecibo), 'can-not-load-receipt');
        $this->assertTrue($fresh->pagado, 'receipt-should-be-paid');
        $this->assertEqualsWithDelta(10.0, $fresh->gastos, 0.001, 'bad-receipt-fees');
        $this->assertCount(1, $fresh->getPayments(), 'should-have-one-payment');

        // desmarcado, ya se pueden cambiar los gastos
        $fresh->pagado = false;
        $this->assertTrue($fresh->save(), 'can-not-set-unpaid-receipt');
        $fresh->gastos = 5.0;
        $this->assertTrue($fresh->save(), 'can-not-change-unpaid-receipt-fees');
        $this->assertCount(2, $fresh->getPayments(), 'should-have-two-payments');

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testDeleteBeforeExtensionKeepsPayments(): void
    {
        // creamos una factura y marcamos su recibo como pagado
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $receipts[0]->pagado = true;
        $this->assertTrue($receipts[0]->save(), 'can-not-set-paid-receipt');
        $payments = $receipts[0]->getPayments();
        $this->assertCount(1, $payments, 'should-have-one-payment');
        $this->assertNotEmpty($payments[0]->idasiento, 'payment-should-have-accounting-entry');

        // añadimos una extensión que impide eliminar este recibo, como hacen algunos plugins
        self::$blockedReceipt = $receipts[0]->idrecibo;
        ReciboCliente::addExtension(new class {
            public function deleteBefore(): Closure
            {
                return function () {
                    if ($this instanceof ReciboCliente && $this->idrecibo === ReciboClienteTest::$blockedReceipt) {
                        return false;
                    }
                };
            }
        });

        // el recibo no se puede eliminar y conserva su pago y el asiento del pago
        $this->assertFalse($receipts[0]->delete(), 'receipt-should-not-be-deleted');
        $this->assertTrue($receipts[0]->exists(), 'receipt-should-exist');
        $this->assertCount(1, $receipts[0]->getPayments(), 'payment-should-not-be-deleted');
        $this->assertTrue($payments[0]->getAccountingEntry()->exists(), 'payment-entry-should-not-be-deleted');

        // retiramos el bloqueo
        self::$blockedReceipt = null;

        // obtenemos el subject
        $subject = $invoice->getSubject();

        // eliminamos la factura
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');
        $this->assertFalse($payments[0]->exists(), 'payment-should-be-deleted');

        // eliminamos el subject
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    public function testPaymentDeleteBeforeExtensionKeepsAccountingEntry(): void
    {
        // creamos una factura y marcamos su recibo como pagado
        $invoice = $this->getRandomCustomerInvoice();
        $this->assertTrue($invoice->exists(), 'can-not-create-random-invoice');
        $receipts = $invoice->getReceipts();
        $this->assertCount(1, $receipts, 'bad-invoice-receipts-count');
        $receipts[0]->pagado = true;
        $this->assertTrue($receipts[0]->save(), 'can-not-set-paid-receipt');
        $payments = $receipts[0]->getPayments();
        $this->assertCount(1, $payments, 'should-have-one-payment');
        $this->assertTrue($payments[0]->getAccountingEntry()->exists(), 'payment-should-have-accounting-entry');

        // añadimos una extensión que impide eliminar este pago
        self::$blockedPayment = $payments[0]->idpago;
        PagoCliente::addExtension(new class {
            public function deleteBefore(): Closure
            {
                return function () {
                    if ($this instanceof PagoCliente && $this->idpago == ReciboClienteTest::$blockedPayment) {
                        return false;
                    }
                };
            }
        });

        // el pago no se puede eliminar y conserva su asiento
        $this->assertFalse($payments[0]->delete(), 'payment-should-not-be-deleted');
        $this->assertTrue($payments[0]->exists(), 'payment-should-exist');
        $this->assertTrue($payments[0]->getAccountingEntry()->exists(), 'payment-entry-should-not-be-deleted');

        // retiramos el bloqueo
        self::$blockedPayment = null;

        // eliminamos
        $subject = $invoice->getSubject();
        $this->assertTrue($invoice->delete(), 'can-not-delete-invoice');
        $this->assertFalse($payments[0]->exists(), 'payment-should-be-deleted');
        $this->assertTrue($subject->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($subject->delete(), 'can-not-delete-subject');
    }

    private function assertCustomerRisk(float $expected, Cliente $customer): void
    {
        $this->assertTrue($customer->reload(), 'can-not-reload-customer');
        $this->assertSame($expected, (float)$customer->riesgoalcanzado, 'bad-customer-risk');
    }

    private function deleteRiskData(Cliente $customer, array $docs): void
    {
        foreach ($docs as $doc) {
            $this->assertTrue($doc->delete(), 'can-not-delete-document');
        }

        $this->assertCustomerRisk(0, $customer);
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'can-not-delete-customer');
    }

    private function newRiskCustomer(float $maxRisk = 0): Cliente
    {
        $customer = $this->getRandomCustomer(__CLASS__);
        $customer->riesgomax = $maxRisk;
        $this->assertTrue($customer->save(), 'can-not-save-customer');

        return $customer;
    }

    private function newRiskDocument(
        SalesDocument $doc,
        Cliente $customer,
        float $total,
        string $currency,
        ?float $rate
    ): SalesDocument {
        $this->assertTrue($doc->setSubject($customer), 'can-not-set-customer');
        $doc->coddivisa = $currency;
        $doc->tasaconv = $rate;
        $this->assertTrue($doc->save(), 'can-not-save-document');

        // añadimos una línea sin impuestos, para que el total sea el importe indicado
        $line = $doc->getNewLine();
        $line->cantidad = 1;
        $line->pvpunitario = $total;
        $line->setTax(null);
        $this->assertTrue($line->save(), 'can-not-save-line');

        $lines = $doc->getLines();
        $this->assertTrue(Calculator::calculate($doc, $lines, true), 'can-not-update-document');
        $this->assertEquals($total, $doc->total, 'bad-document-total');

        return $doc;
    }

    private function restoreCompanyCurrency(): void
    {
        if (null !== $this->oldCurrency) {
            Tools::settingsSet('default', 'coddivisa', $this->oldCurrency);
            $this->oldCurrency = null;
        }
    }

    /**
     * Cambia la divisa de la empresa hasta que termine el test. No todos los países usan el euro.
     */
    private function setCompanyCurrency(string $code): void
    {
        $this->oldCurrency = Tools::settings('default', 'coddivisa');
        Tools::settingsSet('default', 'coddivisa', $code);
    }

    protected function tearDown(): void
    {
        $this->restoreCompanyCurrency();
        $this->logErrors();
    }
}
