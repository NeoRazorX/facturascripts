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

namespace FacturaScripts\Test\Core\Lib\Widget;

use FacturaScripts\Core\Lib\Widget\RowStatistics;
use PHPUnit\Framework\TestCase;

final class RowStatisticsTest extends TestCase
{
    public function testRenderDataLabels(): void
    {
        $controller = new class {
            public function total(): string
            {
                return '12,50';
            }
        };

        $row = new RowStatistics(['children' => [
            ['tag' => 'datalabel', 'function' => 'total', 'link' => 'ListTest', 'class' => 'test-class'],
            ['tag' => 'other', 'function' => 'total'],
        ]]);

        // en los listados, botones de tamaño normal
        $html = $row->render($controller);
        $this->assertSame(1, substr_count($html, '<a '));
        $this->assertStringContainsString('href="ListTest"', $html);
        $this->assertStringContainsString('test-class', $html);
        $this->assertStringContainsString('12,50', $html);
        $this->assertStringNotContainsString('btn-sm', $html);

        // en los formularios de edición, botones pequeños
        $html = $row->render($controller, true);
        $this->assertStringContainsString('test-class btn-sm', $html);
        $this->assertStringContainsString('12,50', $html);
    }
}
