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

namespace FacturaScripts\Test\Core\Lib\Export;

use FacturaScripts\Core\Lib\Export\PDFExport;
use FacturaScripts\Core\Model\CuentaBanco;
use FacturaScripts\Core\Model\CuentaBancoCliente;
use FacturaScripts\Core\Model\FormaPago;
use FacturaScripts\Core\Model\ReciboCliente;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class PDFExportTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
        self::installAccountingPlan();
        self::removeTaxRegularization();

        // la librería PDF guarda en caché las métricas de las fuentes
        Tools::folderCheckOrCreate(Tools::folder('MyFiles', 'Cache'));
    }

    public function testCustomerInvoiceWithLineOptions(): void
    {
        // factura de venta con numero2 y una línea sin precio ni cantidad y con salto de página
        $invoice = $this->getRandomCustomerInvoice();
        $invoice->numero2 = 'PED-1234';
        $this->assertTrue($invoice->save());

        foreach ($invoice->getLines() as $line) {
            $this->assertTrue($line->hasColumn('mostrar_precio'));
            $line->mostrar_cantidad = false;
            $line->mostrar_precio = false;
            $line->salto_pagina = true;
            $this->assertTrue($line->save());
        }

        $export = new PDFExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addBusinessDocPage($invoice);
        $this->assertStringStartsWith('%PDF', $export->getDoc());

        // eliminamos
        $this->assertTrue($invoice->delete());
        $this->assertTrue($invoice->getSubject()->delete());
    }

    public function testPngWithAlphaDoesNotShowDeprecations(): void
    {
        // la librería PDF usa imagedestroy(), obsoleta desde PHP 8.5, con los PNG con transparencia
        $filePath = Tools::folder('MyFiles', 'Cache', 'test-alpha.png');
        $image = imagecreatetruecolor(10, 10);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 0, 0, 60));
        $this->assertTrue(imagepng($image, $filePath));

        $document = new class extends PDFExport {
            public function addTestImage(string $filePath): void
            {
                $this->newPage();
                $this->addImageFromFile($filePath, 10, 10, 20, 20);
            }
        };

        $level = error_reporting();
        $deprecations = [];
        set_error_handler(function (int $errno, string $message) use (&$deprecations): bool {
            if (error_reporting() & $errno) {
                $deprecations[] = $message;
            }
            return true;
        }, E_DEPRECATED);

        try {
            $document->addTestImage($filePath);
        } finally {
            restore_error_handler();
            unlink($filePath);
        }

        $this->assertSame([], $deprecations);
        $this->assertSame($level, error_reporting());
    }

    public function testSupplierInvoiceWithoutLineOptions(): void
    {
        // las líneas de compra no tienen mostrar_precio, mostrar_cantidad ni salto_pagina
        $invoice = $this->getRandomSupplierInvoice();
        $invoice->numproveedor = 'PROV-1234';
        $this->assertTrue($invoice->save());

        foreach ($invoice->getLines() as $line) {
            $this->assertFalse($line->hasColumn('mostrar_precio'));
            $this->assertFalse($line->hasColumn('salto_pagina'));
        }

        $export = new PDFExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addBusinessDocPage($invoice);
        $this->assertStringStartsWith('%PDF', $export->getDoc());

        // eliminamos
        $this->assertTrue($invoice->delete());
        $this->assertTrue($invoice->getSubject()->delete());
    }

    /**
     * Comprueba que los datos bancarios del recibo incluyen el SWIFT de la cuenta de la empresa
     * solo si está definido y si la forma de pago permite imprimirlos.
     */
    public function testReceiptBankDataWithCompanySwift(): void
    {
        $account = new CuentaBanco();
        $account->descripcion = 'Test SWIFT';
        $account->iban = 'ES9121000418450200051332';
        $account->swift = 'CAIXESBBXXX';
        $this->assertTrue($account->save());

        $payMethod = new FormaPago();
        $payMethod->descripcion = 'Transferencia test';
        $payMethod->codcuentabanco = $account->codcuenta;
        $payMethod->imprimir = true;
        $this->assertTrue($payMethod->save());

        $receipt = new ReciboCliente();
        $receipt->codpago = $payMethod->codpago;

        // con SWIFT
        $ibanText = 'Transferencia test : ES91 2100 0418 4502 0005 1332';
        $swiftText = "\n" . Tools::lang('es_ES')->trans('swift') . ': CAIXESBBXXX';
        $this->assertEquals($ibanText . $swiftText, $this->getBankData($receipt));

        // sin SWIFT
        $account->swift = '';
        $this->assertTrue($account->save());
        $this->assertEquals($ibanText, $this->getBankData($receipt));

        // con SWIFT, pero sin imprimir los datos bancarios
        $account->swift = 'CAIXESBBXXX';
        $this->assertTrue($account->save());
        $payMethod->imprimir = false;
        $this->assertTrue($payMethod->save());
        $this->assertEquals('Transferencia test', $this->getBankData($receipt));

        // eliminamos
        $this->assertTrue($payMethod->delete());
        $this->assertTrue($account->delete());
    }

    /**
     * Comprueba que, si la forma de pago está domiciliada, se muestra el SWIFT de la cuenta del cliente.
     */
    public function testReceiptBankDataWithCustomerSwift(): void
    {
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save());

        $account = new CuentaBancoCliente();
        $account->codcliente = $customer->codcliente;
        $account->descripcion = 'Test SWIFT';
        $account->iban = 'ES7921000813610123456789';
        $account->swift = 'BBVAESMMXXX';
        $this->assertTrue($account->save());

        $payMethod = new FormaPago();
        $payMethod->descripcion = 'Domiciliado test';
        $payMethod->domiciliado = true;
        $payMethod->imprimir = true;
        $this->assertTrue($payMethod->save());

        $receipt = new ReciboCliente();
        $receipt->codcliente = $customer->codcliente;
        $receipt->codpago = $payMethod->codpago;

        // con SWIFT
        $ibanText = 'Domiciliado test : ES79 XXXX XXXX XXXX XXXX 6789';
        $swiftText = "\n" . Tools::lang('es_ES')->trans('swift') . ': BBVAESMMXXX';
        $this->assertEquals($ibanText . $swiftText, $this->getBankData($receipt));

        // sin SWIFT
        $account->swift = '';
        $this->assertTrue($account->save());
        $this->assertEquals($ibanText, $this->getBankData($receipt));

        // eliminamos
        $this->assertTrue($payMethod->delete());
        $this->assertTrue($account->delete());
        $this->assertTrue($customer->delete());
    }

    /**
     * Devuelve los datos bancarios que el PDF muestra para el recibo.
     */
    private function getBankData(ReciboCliente $receipt): string
    {
        $export = new class extends PDFExport {
            /** Expone el método protegido para poder comprobar su resultado. */
            public function bankData(ReciboCliente $receipt): string
            {
                return $this->getBankData($receipt);
            }
        };
        $export->newDoc('test', 0, 'es_ES');
        return $export->bankData($receipt);
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
