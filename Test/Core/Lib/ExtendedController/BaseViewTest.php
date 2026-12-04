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

use FacturaScripts\Core\Lib\ExtendedController\EditView;
use FacturaScripts\Core\Lib\ExtendedController\ListView;
use FacturaScripts\Core\Lib\Widget\VisualItemLoadEngine;
use FacturaScripts\Core\Model\PageOption;
use FacturaScripts\Core\Model\Pais;
use FacturaScripts\Core\Model\User;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

class BaseViewTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    const VIEW_NAME = 'ListPais';

    /** @var User[] */
    private $users = [];

    public function testBucleInfinitoLimitCero(): void
    {
        $base_view = new EditView('test', 'test', 'test', 'test');

        $base_view->settings['itemLimit'] = 0;

        $this->assertEmpty($base_view->getPagination());
    }

    public function testExportAddsTotalsPageWithTitle(): void
    {
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $view->loadPageOptions();
        $view->count = 1;
        $view->totalAmounts = ['total' => ['title' => 'total', 'total' => 10]];

        // capturamos las páginas que añade la vista al exportar
        $exportManager = new class {
            public $tables = [];

            public function addListModelPage($model, $where, $order, $offset, $columns, $title = ''): bool
            {
                return true;
            }

            public function addTablePage($headers, $rows, $options = [], $title = ''): bool
            {
                $this->tables[] = ['headers' => $headers, 'rows' => $rows, 'title' => $title];
                return true;
            }
        };

        $this->assertTrue($view->export($exportManager, []));
        $this->assertCount(1, $exportManager->tables);
        $this->assertSame(['total'], $exportManager->tables[0]['headers']);
        $this->assertSame([['total' => 10]], $exportManager->tables[0]['rows']);
        $this->assertSame(Tools::trans('totals'), $exportManager->tables[0]['title']);
    }

    public function testHasButtonYHasButtonGroup(): void
    {
        // sin cargar la vista no hay fila de acciones y no debe fallar
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $this->assertFalse($view->hasButton('test'));
        $this->assertFalse($view->hasButtonGroup('test-group'));

        $view->loadPageOptions();
        $this->assertFalse($view->hasButton('test'));
        $this->assertFalse($view->hasButtonGroup('test-group'));

        $view->addButtonGroup(['name' => 'test-group', 'label' => 'test']);
        $view->addButton(['action' => 'test', 'group' => 'test-group']);
        $view->addButton(['action' => 'loose']);

        $this->assertTrue($view->hasButtonGroup('test-group'));
        $this->assertTrue($view->hasButton('test'));
        $this->assertTrue($view->hasButton('test', 'test-group'));
        $this->assertFalse($view->hasButton('test', 'other-group'));
        $this->assertTrue($view->hasButton('loose'));
        $this->assertFalse($view->hasButton('loose', 'test-group'));
    }

    public function testLoadPageOptionsPrefiereLaDelUsuario(): void
    {
        $user = $this->createUser();
        $this->createPageOption(null, 'general-title');
        $this->createPageOption($user->nick, 'user-title');

        // la personalización del usuario gana a la general en todos los motores
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $view->loadPageOptions($user);
        $this->assertTrue($view->settings['customized']);
        $this->assertSame('user-title', $view->columnForName('code')->title);

        // sin usuario se aplica la general
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $view->loadPageOptions();
        $this->assertSame('general-title', $view->columnForName('code')->title);
    }

    public function testLoadPageOptionsSinGeneral(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();

        // sin ninguna personalización se usa el XML tal cual
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $view->loadPageOptions($user);
        $this->assertFalse($view->settings['customized']);

        // la del usuario se aplica aunque no haya una general, y da igual el orden en que se crearon
        $this->createPageOption($user->nick, 'user-title');
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $view->loadPageOptions($user);
        $this->assertTrue($view->settings['customized']);
        $this->assertSame('user-title', $view->columnForName('code')->title);

        $this->createPageOption(null, 'general-title');
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $view->loadPageOptions($user);
        $this->assertSame('user-title', $view->columnForName('code')->title);

        // otro usuario sin personalización propia recibe la general
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $view->loadPageOptions($other);
        $this->assertSame('general-title', $view->columnForName('code')->title);
    }

    public function testLoadPageOptionsUsaLaGeneralSiNoHayDelUsuario(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $this->createPageOption(null, 'general-title');
        $this->createPageOption($other->nick, 'other-title');

        // la personalización de otro usuario no se aplica
        $view = new ListView(self::VIEW_NAME, 'countries', Pais::class, 'fa-solid fa-globe');
        $view->loadPageOptions($user);
        $this->assertTrue($view->settings['customized']);
        $this->assertSame('general-title', $view->columnForName('code')->title);
    }

    protected function setUp(): void
    {
        $this->deletePageOptions();
    }

    protected function tearDown(): void
    {
        $this->deletePageOptions();
        foreach ($this->users as $user) {
            $user->delete();
        }
        $this->users = [];

        $this->logErrors();
    }

    private function createPageOption(?string $nick, string $title): void
    {
        $pageOption = new PageOption();
        VisualItemLoadEngine::installXML(self::VIEW_NAME, $pageOption);
        $pageOption->nick = $nick;
        foreach ($pageOption->columns as &$column) {
            if ($column['tag'] === 'column' && $column['name'] === 'code') {
                $column['title'] = $title;
            }
        }
        unset($column);

        $this->assertTrue($pageOption->save(), 'Error saving PageOption');
    }

    private function createUser(): User
    {
        $user = $this->getRandomUser();
        $this->assertTrue($user->save(), 'Error saving User');
        $this->users[] = $user;
        return $user;
    }

    private function deletePageOptions(): void
    {
        foreach (PageOption::all([Where::eq('name', self::VIEW_NAME)]) as $pageOption) {
            $pageOption->delete();
        }
    }
}
