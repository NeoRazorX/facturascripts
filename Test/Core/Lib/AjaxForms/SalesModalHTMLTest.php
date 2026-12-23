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

use FacturaScripts\Core\Lib\AjaxForms\SalesModalHTML;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Lib\ProductType;
use FacturaScripts\Core\Model\Atributo;
use FacturaScripts\Core\Model\Cliente;
use FacturaScripts\Core\Model\FacturaCliente;
use FacturaScripts\Core\Model\Familia;
use FacturaScripts\Core\Model\PagoCliente;
use FacturaScripts\Core\Model\PresupuestoCliente;
use FacturaScripts\Core\Model\Producto;
use FacturaScripts\Core\Model\ProductoImagen;
use FacturaScripts\Core\Model\Stock;
use FacturaScripts\Core\Model\User;
use FacturaScripts\Core\Model\Variante;
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class SalesModalHTMLTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var Cliente */
    private $customer;

    /** @var FacturaCliente[] */
    private $invoices = [];

    /** @var Producto */
    private $product;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
        self::installAccountingPlan();
        self::removeTaxRegularization();

        // la consulta del modal necesita la tabla de stocks
        new Stock();

        // tablas que se usan dentro de transacciones (borrar el producto, guardar los recibos de la factura),
        // donde no se pueden crear
        new ProductoImagen();
        new PagoCliente();
    }

    protected function setUp(): void
    {
        $this->customer = $this->getRandomCustomer();
        $this->assertTrue($this->customer->save(), 'customer-cant-save');

        $this->product = $this->getRandomProduct();
        $this->assertTrue($this->product->save(), 'product-cant-save');

        $this->invoices = [];
    }

    public function testCustomerListSearch(): void
    {
        $num = mt_rand(1, 99999);
        $this->customer->nombre = 'Cliente Buscador ' . $num;
        $this->customer->razonsocial = 'Razón & Social ' . $num;
        $this->customer->cifnif = 'ZX' . $num;
        $this->assertTrue($this->customer->save(), 'customer-cant-save');
        $select = "value = '" . $this->customer->codcliente . "'";

        // el listado depende de los permisos del usuario de la sesión
        $user = new User();
        $user->nick = 'modal-test';
        Session::set('user', $user);

        // por nombre, sin distinguir mayúsculas: la coincidencia sale en negrita
        $html = SalesModalHTML::renderCustomerList('  buscador ' . $num . ' ');
        $this->assertStringContainsString($select, $html);
        $this->assertStringContainsString('Cliente <strong>Buscador ' . $num . '</strong>', $html);
        $this->assertStringContainsString('<small>(Razón &amp; Social ' . $num . ')</small>', $html);
        $this->assertStringNotContainsString('</span>)', $html);

        // por cif/nif y por razón social
        $html = SalesModalHTML::renderCustomerList('zx' . $num);
        $this->assertStringContainsString($select, $html);
        $this->assertStringContainsString('<strong>ZX' . $num . '</strong>', $html);
        $this->assertStringContainsString($select, SalesModalHTML::renderCustomerList('& social ' . $num));

        // sin resultados
        $html = SalesModalHTML::renderCustomerList('no-existe-' . $num);
        $this->assertStringContainsString('<td colspan="2"', $html);
        $this->assertStringNotContainsString('clickableRow', $html);

        // los clientes dados de baja no se muestran
        $this->customer->fechabaja = Tools::date();
        $this->assertTrue($this->customer->save(), 'customer-cant-save');
        $this->assertStringNotContainsString($select, SalesModalHTML::renderCustomerList('buscador ' . $num));
    }

    public function testEmptyListSpansAllColumns(): void
    {
        $html = $this->findProducts('no-existe-' . mt_rand(1, 99999), false);
        $this->assertStringContainsString('<td colspan="4">', $html);

        // con «vendido anteriormente» se añade la columna del último precio
        $html = $this->findProducts('no-existe-' . mt_rand(1, 99999), true);
        $this->assertStringContainsString('<td colspan="5">', $html);
    }

    public function testProductFiltersApplyToTheModalQuery(): void
    {
        $modal = new class extends SalesModalHTML {
            protected static function productFilters(): array
            {
                return [Where::eq('v.idvariante', -1)];
            }
        };

        $row = 'data-reference="' . $this->product->referencia . '"';
        $html = $this->findProducts($this->product->referencia, false);
        $this->assertStringContainsString($row, $html);
        $this->assertStringNotContainsString($row, $modal::renderProductList());
    }

    public function testProductFiltersKnowTheCustomerOnFirstRender(): void
    {
        $modal = new class extends SalesModalHTML {
            /** @var array */
            public static $customers = [];

            protected static function productFilters(): array
            {
                self::$customers[] = self::$codcliente;
                return [];
            }
        };

        $user = new User();
        $user->nick = 'modal-test';
        Session::set('user', $user);

        // el formulario se pinta antes de cualquier búsqueda
        $invoice = new FacturaCliente();
        $invoice->setSubject($this->customer);
        $modal::render($invoice, '');
        $this->assertSame([$this->customer->codcliente], $modal::$customers);
    }

    public function testModalCanBeExtendedWithItsOwnSubfamilias(): void
    {
        $modal = new class extends SalesModalHTML {
            public static function options(): string
            {
                return static::familias();
            }

            private static function subfamilias(): string
            {
                return '';
            }
        };

        $family = new Familia();
        $family->descripcion = 'Familia ' . mt_rand(1, 99999);
        $this->assertTrue($family->save(), 'family-cant-save');
        try {
            $this->assertStringContainsString($family->descripcion, $modal::options());
        } finally {
            $family->delete();
        }
    }

    public function testFindByAttributeValue(): void
    {
        // segunda variante con un atributo; la principal no tiene
        $attribute = new Atributo();
        $attribute->nombre = 'Talla ' . mt_rand(1, 99999);
        $this->assertTrue($attribute->save(), 'attribute-cant-save');
        $attValue = $attribute->getNewValue('xxl' . mt_rand(1, 99999));
        $this->assertTrue($attValue->save(), 'attribute-value-cant-save');

        $variant = new Variante();
        $variant->idproducto = $this->product->idproducto;
        $variant->referencia = $this->product->referencia . '-B';
        $variant->idatributovalor1 = $attValue->id;
        $this->assertTrue($variant->save(), 'variant-cant-save');

        // una sola palabra: el valor del atributo
        $html = $this->findProducts($attValue->valor, false);
        $this->assertStringContainsString('data-reference="' . $variant->referencia . '"', $html);
        $this->assertStringNotContainsString('data-reference="' . $this->product->referencia . '"', $html);

        // varias palabras: descripción del producto y valor del atributo
        $html = $this->findProducts($this->product->descripcion . ' ' . $attValue->valor, false);
        $this->assertStringContainsString('data-reference="' . $variant->referencia . '"', $html);
        $this->assertStringNotContainsString('data-reference="' . $this->product->referencia . '"', $html);

        $this->assertTrue($this->product->delete(), 'product-cant-delete');
        $this->assertTrue($attribute->delete(), 'attribute-cant-delete');
    }

    /**
     * El valor de atributo también se encuentra cuando está en la última posición de la variante.
     */
    public function testFindByAttributeValueInLastSlot(): void
    {
        $attribute = new Atributo();
        $attribute->nombre = 'Acabado ' . mt_rand(1, 99999);
        $this->assertTrue($attribute->save(), 'attribute-cant-save');
        $attValue = $attribute->getNewValue('satinado' . mt_rand(1, 99999));
        $this->assertTrue($attValue->save(), 'attribute-value-cant-save');

        $variant = new Variante();
        $variant->idproducto = $this->product->idproducto;
        $variant->referencia = $this->product->referencia . '-C';
        $variant->idatributovalor4 = $attValue->id;
        $this->assertTrue($variant->save(), 'variant-cant-save');

        $html = $this->findProducts($attValue->valor, false);
        $this->assertStringContainsString('data-reference="' . $variant->referencia . '"', $html);
        $this->assertStringNotContainsString('data-reference="' . $this->product->referencia . '"', $html);

        $this->assertTrue($this->product->delete(), 'product-cant-delete');
        $this->assertTrue($attribute->delete(), 'attribute-cant-delete');
    }

    /**
     * Los espacios repetidos no generan palabras vacías en la búsqueda.
     */
    public function testFindIgnoresEmptyWords(): void
    {
        $attribute = new Atributo();
        $attribute->nombre = 'Tejido ' . mt_rand(1, 99999);
        $this->assertTrue($attribute->save(), 'attribute-cant-save');
        $attValue = $attribute->getNewValue('lino' . mt_rand(1, 99999));
        $this->assertTrue($attValue->save(), 'attribute-value-cant-save');
        $value = $attValue->valor;

        $variant = new Variante();
        $variant->idproducto = $this->product->idproducto;
        $variant->referencia = $this->product->referencia . '-D';
        $variant->idatributovalor1 = $attValue->id;
        $this->assertTrue($variant->save(), 'variant-cant-save');

        $modal = new class extends SalesModalHTML {
            /** @var string[] */
            public static $words = [];

            protected static function wordFilter(string $word): string
            {
                self::$words[] = $word;
                return parent::wordFilter($word);
            }
        };

        $doc = new PresupuestoCliente();
        $doc->setSubject($this->customer);
        $modal::apply($doc, ['fp_query' => '  ' . $this->product->descripcion . '   ' . $value . '  ']);
        $html = $modal::renderProductList();

        $this->assertStringContainsString('data-reference="' . $variant->referencia . '"', $html);
        $this->assertStringNotContainsString('data-reference="' . $this->product->referencia . '"', $html);
        $this->assertNotContains('', $modal::$words);
        $this->assertContains($value, $modal::$words);

        $this->assertTrue($this->product->delete(), 'product-cant-delete');
        $this->assertTrue($attribute->delete(), 'attribute-cant-delete');
    }

    public function testLastPriceUsesLatestInvoiceOfTheDay(): void
    {
        $date = Tools::date();
        $this->createInvoice($date, '09:00:00', 10);
        $this->createInvoice($date, '18:00:00', 20);

        $html = $this->findProducts($this->product->referencia, true);
        $lastPrice = '<td class="text-end">' . str_replace(' ', '&nbsp;', Tools::money(20)) . '</td>';
        $this->assertStringContainsString($lastPrice, $html);
    }

    /**
     * Cada producto muestra su propio último precio, aunque se obtengan todos en una sola consulta.
     */
    public function testLastPriceOfSeveralProducts(): void
    {
        $other = $this->getRandomProduct();
        $other->descripcion = $this->product->descripcion . ' bis';
        $this->assertTrue($other->save(), 'product-cant-save');

        $date = Tools::date();
        $this->createInvoice($date, '09:00:00', 10);
        $this->createInvoice($date, '10:00:00', 20);
        $this->createInvoice($date, '11:00:00', 35, $other->referencia);
        $this->createInvoice($date, '12:00:00', 45, $other->referencia);

        $html = $this->findProducts($this->product->descripcion, true);
        $this->assertStringContainsString($this->moneyCell(20), $this->getRow($html, $this->product->referencia));
        $this->assertStringNotContainsString($this->moneyCell(45), $this->getRow($html, $this->product->referencia));
        $this->assertStringContainsString($this->moneyCell(45), $this->getRow($html, $other->referencia));
        $this->assertStringNotContainsString($this->moneyCell(20), $this->getRow($html, $other->referencia));

        foreach (array_reverse($this->invoices) as $invoice) {
            $this->assertTrue($invoice->delete(), 'invoice-cant-delete');
        }
        $this->invoices = [];
        $this->assertTrue($other->delete(), 'product-cant-delete');
    }

    /**
     * La fila muestra las descripciones de todos los valores de atributo de la variante.
     */
    public function testListShowsAttributeValues(): void
    {
        $attribute = new Atributo();
        $attribute->nombre = 'Medida ' . mt_rand(1, 99999);
        $this->assertTrue($attribute->save(), 'attribute-cant-save');
        $first = $attribute->getNewValue('ancho' . mt_rand(1, 99999));
        $this->assertTrue($first->save(), 'attribute-value-cant-save');
        $second = $attribute->getNewValue('largo' . mt_rand(1, 99999));
        $this->assertTrue($second->save(), 'attribute-value-cant-save');

        $variant = new Variante();
        $variant->idproducto = $this->product->idproducto;
        $variant->referencia = $this->product->referencia . '-E';
        $variant->idatributovalor1 = $first->id;
        $variant->idatributovalor3 = $second->id;
        $this->assertTrue($variant->save(), 'variant-cant-save');

        $html = $this->findProducts($this->product->referencia, false);
        $this->assertStringContainsString(
            ', ' . $first->descripcion . ', ' . $second->descripcion . '</td>',
            $this->getRow($html, $variant->referencia)
        );
        $this->assertStringNotContainsString($first->descripcion, $this->getRow($html, $this->product->referencia));

        $this->assertTrue($this->product->delete(), 'product-cant-delete');
        $this->assertTrue($attribute->delete(), 'attribute-cant-delete');
    }

    public function testPriceWithTax(): void
    {
        $variant = $this->product->getVariants()[0];
        $variant->precio = 100;
        $this->assertTrue($variant->save(), 'variant-cant-save');

        $html = $this->findProducts($this->product->referencia, false);
        $this->assertStringContainsString($this->moneyCell(100) . $this->moneyCell($variant->priceWithTax()), $html);
    }

    public function testSecondHandPriceWithTax(): void
    {
        $this->product->tipo = ProductType::SECOND_HAND;
        $this->assertTrue($this->product->save(), 'product-cant-save');

        $variant = $this->product->getVariants()[0];
        $variant->coste = 60;
        $variant->precio = 100;
        $this->assertTrue($variant->save(), 'variant-cant-save');

        // el impuesto solo se aplica sobre el margen
        $html = $this->findProducts($this->product->referencia, false);
        $this->assertNotEquals(100 * (100 + $this->product->getTax()->iva) / 100, $variant->priceWithTax());
        $this->assertStringContainsString($this->moneyCell(100) . $this->moneyCell($variant->priceWithTax()), $html);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->invoices) as $invoice) {
            $invoice->delete();
        }

        Session::set('user', null);
        $this->product->delete();
        $this->customer->getDefaultAddress()->delete();
        $this->customer->delete();
        $this->logErrors();
    }

    private function createInvoice(string $date, string $hour, float $price, ?string $reference = null): void
    {
        $invoice = new FacturaCliente();
        $invoice->setSubject($this->customer);
        $this->assertTrue($invoice->setDate($date, $hour), 'invoice-cant-set-date');
        $this->assertTrue($invoice->save(), 'invoice-cant-save');
        $this->invoices[] = $invoice;

        $line = $invoice->getNewProductLine($reference ?? $this->product->referencia);
        $line->cantidad = 1;
        $line->pvpunitario = $price;
        $this->assertTrue($line->save(), 'invoice-line-cant-save');

        $lines = $invoice->getLines();
        $this->assertTrue(Calculator::calculate($invoice, $lines, true), 'invoice-cant-calculate');
    }

    private function findProducts(string $query, bool $vendido): string
    {
        $doc = new PresupuestoCliente();
        $doc->setSubject($this->customer);

        SalesModalHTML::apply($doc, ['fp_query' => $query, 'fp_vendido' => $vendido]);
        return SalesModalHTML::renderProductList();
    }

    private function getRow(string $html, string $referencia): string
    {
        $pattern = '/<tr[^>]*data-reference="' . preg_quote($referencia, '/') . '".*?<\/tr>/s';
        $this->assertSame(1, preg_match($pattern, $html, $matches), 'row-not-found: ' . $referencia);
        return $matches[0];
    }

    private function moneyCell(float $value): string
    {
        return '<td class="text-end">' . str_replace(' ', '&nbsp;', Tools::money($value)) . '</td>';
    }
}
