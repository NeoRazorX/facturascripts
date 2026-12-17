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
 * @covers \FacturaScripts\Core\Lib\AjaxForms\AccountingModalHTML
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
        $where = [Where::eq('codejercicio', $asiento->codejercicio)];

        // hay planes contables con menos de 50 subcuentas: creamos las que falten para superar el límite
        $created = [];
        $missing = 51 - Subcuenta::count($where);
        foreach ($missing > 0 ? $this->getNewSubaccountCodes($asiento, $missing) : [] as $item) {
            $subaccount = new Subcuenta();
            $subaccount->codcuenta = $item['account']->codcuenta;
            $subaccount->codejercicio = $asiento->codejercicio;
            $subaccount->codsubcuenta = $subaccount->transformCodsubcuenta($item['code'], $asiento->codejercicio);
            $subaccount->descripcion = 'Test subaccount';
            $subaccount->idcuenta = $item['account']->idcuenta;
            $this->assertTrue($subaccount->save(), 'can-not-save-subaccount-' . $subaccount->codsubcuenta);
            $created[] = $subaccount;
        }
        $this->assertGreaterThan(50, Subcuenta::count($where), 'not-enough-subaccounts');

        AccountingModalHTML::apply($asiento, []);
        $html = AccountingModalHTML::renderSubaccountList($asiento);

        $this->assertSame(50, substr_count($html, 'data-subaccount="'));

        foreach ($created as $subaccount) {
            $this->assertTrue($subaccount->delete());
        }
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
        $item = $this->getNewSubaccountCodes($asiento, 1)[0];
        $account = $item['account'];
        $code = $item['code'];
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
            'newsubaccount_codsubcuenta' => $this->getNewSubaccountCodes($asiento, 1)[0]['code'],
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

    private function getAsiento(): Asiento
    {
        $asiento = new Asiento();
        $this->assertTrue($asiento->setDate(Tools::date()), 'can-not-set-date');

        return $asiento;
    }

    /**
     * Devuelve códigos de subcuenta que todavía no existen en el ejercicio, junto con su cuenta padre.
     * Los códigos usan el punto (cuenta.número) y cuelgan de cuentas sin cuentas hijas, para que sirvan
     * sea cual sea el plan contable del país y la longitud de subcuenta del ejercicio.
     *
     * @return array<int, array{account: Cuenta, code: string}>
     */
    private function getNewSubaccountCodes(Asiento $asiento, int $num): array
    {
        $codes = [];
        $length = (int)$asiento->getExercise()->longsubcuenta;
        $subaccount = new Subcuenta();

        // al ordenar por código, las cuentas hijas van justo después de su cuenta padre
        $where = [Where::eq('codejercicio', $asiento->codejercicio)];
        $accounts = Cuenta::all($where, ['codcuenta' => 'ASC'], 0, 0);
        foreach ($accounts as $key => $account) {
            $next = $accounts[$key + 1] ?? null;
            if ($next && str_starts_with($next->codcuenta, $account->codcuenta)) {
                continue;
            }

            // dígitos libres para el número de la subcuenta
            $digits = min(4, $length - strlen($account->codcuenta));
            for ($number = 1; $number < 10 ** $digits; $number++) {
                $code = $account->codcuenta . '.' . $number;
                $whereCode = [
                    Where::eq('codejercicio', $asiento->codejercicio),
                    Where::eq('codsubcuenta', $subaccount->transformCodsubcuenta($code, $asiento->codejercicio)),
                ];
                if (Subcuenta::count($whereCode) > 0) {
                    continue;
                }

                $codes[] = ['account' => $account, 'code' => $code];
                if (count($codes) >= $num) {
                    return $codes;
                }
            }
        }

        $this->fail('new-subaccount-codes-not-found');
    }
}
