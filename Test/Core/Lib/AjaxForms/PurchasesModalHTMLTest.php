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

use FacturaScripts\Core\Lib\AjaxForms\PurchasesModalHTML;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class PurchasesModalHTMLTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    public function testSupplierListSearch(): void
    {
        $num = mt_rand(1, 99999);
        $supplier = $this->getRandomSupplier();
        $supplier->nombre = 'Proveedor Buscador ' . $num;
        $supplier->razonsocial = 'Razón & Social ' . $num;
        $supplier->cifnif = 'ZX' . $num;
        $this->assertTrue($supplier->save(), 'supplier-cant-save');
        $select = "value = '" . $supplier->codproveedor . "'";

        // sin búsqueda se listan los más recientes
        $this->assertStringContainsString($select, PurchasesModalHTML::renderSupplierList());

        // por nombre, sin distinguir mayúsculas: la coincidencia sale en negrita
        $html = PurchasesModalHTML::renderSupplierList('  buscador ' . $num . ' ');
        $this->assertStringContainsString($select, $html);
        $this->assertStringContainsString('Proveedor <strong>Buscador ' . $num . '</strong>', $html);
        $this->assertStringContainsString('<small>(Razón &amp; Social ' . $num . ')</small>', $html);

        // por cif/nif y por razón social
        $html = PurchasesModalHTML::renderSupplierList('zx' . $num);
        $this->assertStringContainsString($select, $html);
        $this->assertStringContainsString('<strong>ZX' . $num . '</strong>', $html);
        $this->assertStringContainsString($select, PurchasesModalHTML::renderSupplierList('& social ' . $num));

        // sin resultados
        $html = PurchasesModalHTML::renderSupplierList('no-existe-' . $num);
        $this->assertStringContainsString('<td colspan="2"', $html);
        $this->assertStringNotContainsString('clickableRow', $html);

        // los proveedores dados de baja no se muestran
        $supplier->fechabaja = Tools::date();
        $this->assertTrue($supplier->save(), 'supplier-cant-save');
        $this->assertStringNotContainsString($select, PurchasesModalHTML::renderSupplierList('buscador ' . $num));

        $supplier->getDefaultAddress()->delete();
        $this->assertTrue($supplier->delete(), 'supplier-cant-delete');
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
