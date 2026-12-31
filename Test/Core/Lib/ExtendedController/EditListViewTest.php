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

use FacturaScripts\Core\Lib\ExtendedController\EditListView;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Atributo;
use FacturaScripts\Dinamic\Model\AtributoValor;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class EditListViewTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;

    private const ROWS = 300;

    /** @var Atributo */
    private static $attribute;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();

        self::$attribute = new Atributo();
        self::$attribute->codatributo = 'TEST' . mt_rand(1, 999);
        self::$attribute->nombre = 'EditListView test';
        self::assertTrue(self::$attribute->save());

        for ($num = 1; $num <= self::ROWS; $num++) {
            $value = new AtributoValor();
            $value->codatributo = self::$attribute->codatributo;
            $value->valor = 'V' . $num;
            self::assertTrue($value->save());
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$attribute->delete();
    }

    public function testExplicitLimitWins(): void
    {
        $view = $this->newView();
        $view->settings['itemLimit'] = 10;
        $this->loadView($view, 0, 7);

        $this->assertCount(7, $view->cursor);
    }

    public function testItemLimitSetting(): void
    {
        $view = $this->newView();
        $view->settings['itemLimit'] = 10;
        $this->loadView($view);

        $this->assertSame(self::ROWS, $view->count);
        $this->assertCount(10, $view->cursor);

        // las filas cargadas coinciden con las páginas: la última es la 30 y empieza en la 290
        $pages = $view->getPagination();
        $last = end($pages);
        $this->assertSame(30, $last['num']);
        $this->assertSame(290, $last['offset']);
    }

    public function testWithoutOwnSettingUsesGeneralLimit(): void
    {
        $view = $this->newView();
        $this->loadView($view);

        $this->assertCount((int)Tools::settings('default', 'item_limit', 50), $view->cursor);
    }

    public function testZeroLimitMeansNoLimit(): void
    {
        $view = $this->newView();
        $view->settings['itemLimit'] = 10;
        $this->loadView($view, 0, 0);

        $this->assertCount(self::ROWS, $view->cursor);
    }

    private function loadView(EditListView $view, int $offset = -1, int $limit = -1): void
    {
        $where = [Where::eq('codatributo', self::$attribute->codatributo)];
        $view->loadData('', $where, ['id' => 'ASC'], $offset, $limit);
    }

    private function newView(): EditListView
    {
        return new EditListView('EditAtributoValor', 'attribute-values', 'FacturaScripts\\Dinamic\\Model\\AtributoValor', 'fa-solid fa-list');
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
