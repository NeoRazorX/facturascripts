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

namespace FacturaScripts\Test\Core\Controller;

use FacturaScripts\Core\Controller\EditAsiento;
use FacturaScripts\Dinamic\Model\Asiento;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class EditAsientoTest extends TestCase
{
    use LogErrorsTrait;

    public function testApplyMainFormDataWithoutData(): void
    {
        // una petición sin el campo data no debe provocar un TypeError: el asiento se queda como estaba
        $controller = new EditAsiento('EditAsiento', '/EditAsiento');
        $method = new ReflectionMethod(EditAsiento::class, 'applyMainFormData');
        $method->setAccessible(true);

        $model = new Asiento();
        $model->concepto = 'test sin datos';
        $lines = [];
        $method->invokeArgs($controller, [&$model, &$lines]);

        $this->assertSame('test sin datos', $model->concepto);
        $this->assertSame([], $lines);
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
