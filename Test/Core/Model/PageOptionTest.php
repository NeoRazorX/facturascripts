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

use FacturaScripts\Core\Model\PageOption;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class PageOptionTest extends TestCase
{
    use LogErrorsTrait;

    public function testCreate(): void
    {
        // creamos
        $pageOption = new PageOption();
        $pageOption->name = 'test';
        $this->assertTrue($pageOption->save(), 'Error saving PageOption');

        // eliminamos
        $this->assertTrue($pageOption->delete(), 'Error deleting PageOption');
    }

    public function testSaveCleansHtml(): void
    {
        // los títulos de columna se pintan en las vistas: no pueden guardarse con html
        $pageOption = new PageOption();
        $pageOption->name = 'test-html';
        $pageOption->columns = [[
            'tag' => 'column',
            'name' => 'name',
            'title' => '<img src=x onerror="alert(1)">',
            'numcolumns' => 6,
            'children' => [[
                'tag' => 'widget',
                'type' => 'text',
                'onclick' => "x' onmouseover='alert(2)",
            ]],
        ]];
        $pageOption->modals = [['title' => '<script>alert(3)</script>']];
        $pageOption->rows = ['status' => ['title' => '<b>bold</b>']];
        $this->assertTrue($pageOption->save(), 'Error saving PageOption');

        $saved = new PageOption();
        $this->assertTrue($saved->load($pageOption->id));
        $this->assertSame('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $saved->columns[0]['title']);
        $this->assertSame('x&#39; onmouseover=&#39;alert(2)', $saved->columns[0]['children'][0]['onclick']);
        $this->assertSame('&lt;script&gt;alert(3)&lt;/script&gt;', $saved->modals[0]['title']);
        $this->assertSame('&lt;b&gt;bold&lt;/b&gt;', $saved->rows['status']['title']);

        // el resto de valores no cambia, y volver a guardar no altera los textos ya limpios
        $this->assertSame(6, $saved->columns[0]['numcolumns']);
        $this->assertSame('name', $saved->columns[0]['name']);
        $this->assertTrue($saved->save());
        $this->assertTrue($saved->reload());
        $this->assertSame('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $saved->columns[0]['title']);

        // eliminamos
        $this->assertTrue($saved->delete(), 'Error deleting PageOption');
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
