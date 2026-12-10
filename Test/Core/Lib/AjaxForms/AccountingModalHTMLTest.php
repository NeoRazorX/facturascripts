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

use FacturaScripts\Core\Lib\AjaxForms\AccountingModalHTML;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Asiento;
use FacturaScripts\Dinamic\Model\Subcuenta;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use PHPUnit\Framework\TestCase;

/**
 * @covers AccountingModalHTML
 */
final class AccountingModalHTMLTest extends TestCase
{
    use DefaultSettingsTrait;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();

        // nos aseguramos de que existe el ejercicio actual antes de instalar el plan contable
        $asiento = new Asiento();
        $asiento->setDate(Tools::date());

        self::installAccountingPlan();
    }

    public function testSubaccountListIsLimited(): void
    {
        $asiento = $this->getAsiento();
        $total = Subcuenta::count([Where::eq('codejercicio', $asiento->codejercicio)]);
        $this->assertGreaterThan(50, $total, 'not-enough-subaccounts');

        AccountingModalHTML::apply($asiento, []);
        $html = AccountingModalHTML::renderSubaccountList($asiento);

        $this->assertSame(50, substr_count($html, 'data-subaccount="'));
    }

    public function testSearchFindsSubaccountsBeyondLimit(): void
    {
        $asiento = $this->getAsiento();
        $where = [Where::eq('codejercicio', $asiento->codejercicio)];
        $last = Subcuenta::all($where, ['codsubcuenta' => 'DESC'], 0, 1)[0] ?? null;
        $this->assertNotNull($last, 'subaccount-not-found');

        AccountingModalHTML::apply($asiento, ['fp_query' => $last->codsubcuenta]);
        $html = AccountingModalHTML::renderSubaccountList($asiento);

        $this->assertStringContainsString('data-subaccount="' . $last->codsubcuenta . '"', $html);
    }

    private function getAsiento(): Asiento
    {
        $asiento = new Asiento();
        $this->assertTrue($asiento->setDate(Tools::date()), 'can-not-set-date');

        return $asiento;
    }
}
