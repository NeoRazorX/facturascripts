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

use FacturaScripts\Core\Lib\AjaxForms\PurchasesLineHTML;
use FacturaScripts\Core\Lib\AjaxForms\SalesLineHTML;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Model\Base\BusinessDocument;
use FacturaScripts\Core\Model\Base\SalesDocumentLine;
use FacturaScripts\Core\Model\PresupuestoCliente;
use FacturaScripts\Core\Model\PresupuestoProveedor;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\Proveedor;
use FacturaScripts\Dinamic\Model\Stock;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class CommonLineHTMLTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var Cliente|null */
    private $customer;

    /** @var Producto|null */
    private $product;

    /** @var Proveedor|null */
    private $supplier;

    public function testPurchasesQuantityStatusShowsQuantityToServe(): void
    {
        $this->supplier = $this->getRandomSupplier();
        $this->assertTrue($this->supplier->save(), 'supplier-cant-save');

        $document = new PresupuestoProveedor();
        $document->setSubject($this->supplier);

        $line = $document->getNewLine();
        $line->idlinea = 1;
        $line->cantidad = 10;
        $line->servido = 4;

        $html = PurchasesLineHTML::render([$line], $document);

        // las compras no muestran stock, solo lo que queda por servir
        $this->assertStringContainsString('doc-line-status', $html);
        $this->assertStringContainsString('fa-truck', $html);
        $this->assertStringContainsString('DocumentStitcher?model=PresupuestoProveedor', $html);
        $this->assertStringContainsString(Tools::trans('quantity-remaining'), $html);
        $this->assertStringContainsString('<span>6</span>', $html);
        $this->assertStringNotContainsString(Tools::trans('physical-stock'), $html);
    }

    public function testSalesQuantityStatusHiddenWithoutStockOrServed(): void
    {
        $document = $this->getSalesDocument();

        $line = $document->getNewLine();
        $line->idlinea = 1;
        $line->cantidad = 3;

        $html = SalesLineHTML::render([$line], $document);
        $this->assertStringNotContainsString('doc-line-status', $html);
    }

    public function testSalesQuantityStatusShowsEnoughStock(): void
    {
        $document = $this->getSalesDocument();
        $line = $this->getLineWithStock($document, 2, 1);

        $html = SalesLineHTML::render([$line], $document);
        $this->assertStringContainsString('doc-line-status', $html);
        $this->assertStringContainsString('btn-outline-success', $html);
        $this->assertStringContainsString('fa-check', $html);
        $this->assertStringContainsString(Tools::trans('physical-stock'), $html);
        $this->assertStringNotContainsString('text-danger', $html);
    }

    public function testSalesQuantityStatusShowsMissingStock(): void
    {
        $document = $this->getSalesDocument();
        $line = $this->getLineWithStock($document, 2, 5);

        $html = SalesLineHTML::render([$line], $document);
        $this->assertStringContainsString('btn-outline-danger', $html);
        $this->assertStringContainsString('fa-triangle-exclamation', $html);
        $this->assertStringContainsString(Tools::trans('physical-stock'), $html);
        $this->assertStringContainsString('fw-bold text-danger', $html);
        $this->assertStringNotContainsString('DocumentStitcher', $html);
    }

    public function testSalesQuantityStatusShowsQuantityToServe(): void
    {
        $document = $this->getSalesDocument();

        $line = $document->getNewLine();
        $line->idlinea = 1;
        $line->cantidad = 10;
        $line->servido = 4;

        $html = SalesLineHTML::render([$line], $document);
        $this->assertStringContainsString('btn-outline-primary', $html);
        $this->assertStringContainsString('fa-truck', $html);
        $this->assertStringContainsString('DocumentStitcher?model=PresupuestoCliente', $html);
        $this->assertStringContainsString(Tools::trans('quantity-served'), $html);
        $this->assertStringContainsString('<span>6</span>', $html);

        // si el documento no es editable, no se muestra el estado
        $document->editable = false;
        $html = SalesLineHTML::render([$line], $document);
        $this->assertStringNotContainsString('doc-line-status', $html);
    }

    public function testSalesSubtotalIncludesGlobalDiscount(): void
    {
        $document = new PresupuestoCliente();

        $this->assertSubtotalIncludesGlobalDiscount(
            $document,
            SalesLineHTML::class
        );
    }

    public function testPurchasesSubtotalIncludesGlobalDiscount(): void
    {
        $document = new PresupuestoProveedor();

        $this->assertSubtotalIncludesGlobalDiscount(
            $document,
            PurchasesLineHTML::class
        );
    }

    protected function tearDown(): void
    {
        // al eliminar el producto se elimina también su stock
        if ($this->product) {
            $this->product->delete();
        }
        if ($this->customer) {
            $this->customer->getDefaultAddress()->delete();
            $this->customer->delete();
        }
        if ($this->supplier) {
            $this->supplier->getDefaultAddress()->delete();
            $this->supplier->delete();
        }

        $this->logErrors();
    }

    private function assertSubtotalIncludesGlobalDiscount(
        BusinessDocument $document,
        string $lineHtmlClass
    ): void {
        $document->dtopor1 = 10;
        $document->dtopor2 = 20;

        $line = $document->getNewLine();
        $line->idlinea = 1;
        $line->cantidad = 1;
        $line->pvpunitario = 100;
        $line->iva = 21;

        $lines = [$line];
        $this->assertTrue(Calculator::calculate($document, $lines, false));

        $map = $lineHtmlClass::map($lines, $document);

        // 100 × 0,90 × 0,80 × 1,21 = 87,12
        $this->assertEquals(87.12, $map['linetotal_1']);
        $this->assertEquals($document->total, $map['linetotal_1']);
    }

    private function getLineWithStock(PresupuestoCliente $document, float $stock, float $quantity): SalesDocumentLine
    {
        $this->product = $this->getRandomProduct();
        $this->assertTrue($this->product->save(), 'product-cant-save');

        $record = new Stock();
        $record->codalmacen = $document->codalmacen;
        $record->idproducto = $this->product->idproducto;
        $record->referencia = $this->product->referencia;
        $record->cantidad = $stock;
        $this->assertTrue($record->save(), 'stock-cant-save');

        $line = $document->getNewProductLine($this->product->referencia);
        $line->idlinea = 1;
        $line->cantidad = $quantity;
        return $line;
    }

    private function getSalesDocument(): PresupuestoCliente
    {
        $this->customer = $this->getRandomCustomer();
        $this->assertTrue($this->customer->save(), 'customer-cant-save');

        $document = new PresupuestoCliente();
        $document->setSubject($this->customer);
        return $document;
    }
}
