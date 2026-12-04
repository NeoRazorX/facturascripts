<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2024-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use FacturaScripts\Core\Model\Page;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class PageTest extends TestCase
{
    use LogErrorsTrait;

    public function testCreate(): void
    {
        // creamos
        $page = new Page();
        $page->name = 'test';
        $page->title = 'test';
        $this->assertTrue($page->save(), 'Error saving Page');

        // comprobamos que se ha creado
        $this->assertTrue($page->exists(), 'Page does not exist after saving');

        // eliminamos
        $this->assertTrue($page->delete(), 'Error deleting Page');
    }

    public function testNameExists(): void
    {
        $name = 'TestNameExists' . mt_rand(1000, 9999);
        $this->assertFalse(Page::nameExists($name));

        // al guardar la página se vacía la caché de nombres
        $page = new Page();
        $page->name = $name;
        $page->title = $name;
        $this->assertTrue($page->save(), 'Error saving Page');
        $this->assertTrue(Page::nameExists($name));
        $this->assertFalse(Page::nameExists($name . 'X'));
        $this->assertFalse(Page::nameExists(''));

        // y al eliminarla también
        $this->assertTrue($page->delete(), 'Error deleting Page');
        $this->assertFalse(Page::nameExists($name));
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
