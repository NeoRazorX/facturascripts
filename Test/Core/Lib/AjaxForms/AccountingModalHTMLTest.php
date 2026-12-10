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
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Asiento;
use FacturaScripts\Dinamic\Model\Cuenta;
use FacturaScripts\Dinamic\Model\Subcuenta;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

/**
 * @covers AccountingModalHTML
 */
final class AccountingModalHTMLTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;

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

    public function testCanCreateSubaccountNeedsPermission(): void
    {
        $asiento = $this->getAsiento();

        $user = new User();
        $user->nick = 'test_' . mt_rand(1000, 9999);
        $user->enabled = true;
        $user->admin = false;
        $this->assertFalse(AccountingModalHTML::canCreateSubaccount($asiento, $user));

        $user->admin = true;
        $this->assertTrue(AccountingModalHTML::canCreateSubaccount($asiento, $user));

        // si el asiento no se puede editar, no se crean subcuentas
        $asiento->editable = false;
        $this->assertFalse(AccountingModalHTML::canCreateSubaccount($asiento, $user));
    }

    public function testCreateSubaccount(): void
    {
        $asiento = $this->getAsiento();
        $account = $this->getAccountWithoutChildren($asiento);
        $code = $account->codcuenta . '.' . mt_rand(1000, 9999);
        $subaccount = AccountingModalHTML::createSubaccount($asiento, [
            'newsubaccount_codsubcuenta' => $code,
            'newsubaccount_descripcion' => ' Test subaccount ',
        ]);
        $this->assertNotNull($subaccount, 'subaccount-not-created');

        // el código se completa con ceros y la cuenta padre se busca por el código
        $expected = (new Subcuenta())->transformCodsubcuenta($code, $asiento->codejercicio);
        $this->assertSame($expected, $subaccount->codsubcuenta);
        $this->assertSame($asiento->codejercicio, $subaccount->codejercicio);
        $this->assertSame($account->codcuenta, $subaccount->codcuenta);
        $this->assertSame('Test subaccount', $subaccount->descripcion);
        $this->assertTrue($subaccount->exists());

        // no se puede crear dos veces
        $this->assertNull(AccountingModalHTML::createSubaccount($asiento, [
            'newsubaccount_codsubcuenta' => $code,
            'newsubaccount_descripcion' => 'Test subaccount',
        ]));

        $this->assertTrue($subaccount->delete());
    }

    public function testCreateSubaccountWithoutParent(): void
    {
        $this->assertNull(AccountingModalHTML::createSubaccount($this->getAsiento(), [
            'newsubaccount_codsubcuenta' => '0.1',
            'newsubaccount_descripcion' => 'Test subaccount',
        ]));
    }

    public function testCreateSubaccountWithInvalidData(): void
    {
        $asiento = $this->getAsiento();

        $this->assertNull(AccountingModalHTML::createSubaccount($asiento, [
            'newsubaccount_codsubcuenta' => '',
            'newsubaccount_descripcion' => 'Test subaccount',
        ]));
        $this->assertNull(AccountingModalHTML::createSubaccount($asiento, [
            'newsubaccount_codsubcuenta' => '572.' . mt_rand(1000, 9999),
            'newsubaccount_descripcion' => '',
        ]));
        $this->assertNull(AccountingModalHTML::createSubaccount($asiento, [
            'newsubaccount_codsubcuenta' => ['572.1'],
            'newsubaccount_descripcion' => 'Test subaccount',
        ]));
    }

    public function testRenderShowsNewButtonOnlyWithPermission(): void
    {
        $asiento = $this->getAsiento();

        $user = new User();
        $user->nick = 'test_' . mt_rand(1000, 9999);
        $user->enabled = true;
        $user->admin = false;
        Session::set('user', $user);
        $html = AccountingModalHTML::render($asiento);
        $this->assertStringNotContainsString('id="newSubaccountModal"', $html);
        $this->assertStringNotContainsString('showNewSubaccountModal()', $html);

        $user->admin = true;
        $html = AccountingModalHTML::render($asiento);
        $this->assertStringContainsString('id="newSubaccountModal"', $html);
        $this->assertStringContainsString('showNewSubaccountModal()', $html);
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

    protected function tearDown(): void
    {
        Session::set('user', null);
        $this->logErrors();
    }

    /**
     * Devuelve una cuenta del plan contable del ejercicio sin cuentas hijas, para que sea la cuenta padre
     * de cualquier subcuenta que empiece por su código, sea cual sea el plan contable del país.
     */
    private function getAccountWithoutChildren(Asiento $asiento): Cuenta
    {
        // dejamos sitio para los 4 dígitos de la subcuenta
        $maxLength = $asiento->getExercise()->longsubcuenta - 4;

        // al ordenar por código, las cuentas hijas van justo después de su cuenta padre
        $where = [Where::eq('codejercicio', $asiento->codejercicio)];
        $accounts = Cuenta::all($where, ['codcuenta' => 'ASC'], 0, 0);
        foreach ($accounts as $key => $account) {
            if (strlen($account->codcuenta) > $maxLength) {
                continue;
            }

            $next = $accounts[$key + 1] ?? null;
            if (null === $next || false === str_starts_with($next->codcuenta, $account->codcuenta)) {
                return $account;
            }
        }

        $this->fail('account-without-children-not-found');
    }

    private function getAsiento(): Asiento
    {
        $asiento = new Asiento();
        $this->assertTrue($asiento->setDate(Tools::date()), 'can-not-set-date');

        return $asiento;
    }
}
