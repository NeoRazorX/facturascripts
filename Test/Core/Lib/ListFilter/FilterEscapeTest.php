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

namespace FacturaScripts\Test\Core\Lib\ListFilter;

use FacturaScripts\Core\Lib\ListFilter\AutocompleteFilter;
use FacturaScripts\Core\Lib\ListFilter\SelectFilter;
use FacturaScripts\Core\Lib\ListFilter\SelectWhereFilter;
use FacturaScripts\Core\Model\CodeModel;
use PHPUnit\Framework\TestCase;

/**
 * Comprueba que los filtros de los listados escapan los valores al pintarlos, aunque
 * lleguen sin limpiar desde la base de datos.
 */
final class FilterEscapeTest extends TestCase
{
    const PAYLOAD = '"></select><svg onload=alert(1)>';

    public function testAutocompleteEscapesValue(): void
    {
        // el valor no existe en la tabla, así que la descripción es el propio valor
        $filter = new AutocompleteFilter('codpais', 'codpais', 'country', 'paises', 'codpais', 'nombre');
        $filter->setValue(self::PAYLOAD);
        $this->assertEscaped($filter->render());
    }

    public function testSelectEscapesArrayOptions(): void
    {
        $filter = new SelectFilter('regimeniva', 'regimeniva', 'vat-regime', [
            ['code' => self::PAYLOAD, 'description' => self::PAYLOAD],
        ]);
        $this->assertEscaped($filter->render());
    }

    public function testSelectEscapesCodeModelOptions(): void
    {
        $filter = new SelectFilter('regimeniva', 'regimeniva', 'vat-regime', [
            new CodeModel(['code' => self::PAYLOAD, 'description' => self::PAYLOAD]),
        ]);
        $this->assertEscaped($filter->render());

        // con icono se pinta con otra plantilla
        $filter->icon = 'fa-solid fa-percent';
        $this->assertEscaped($filter->render());
    }

    public function testSelectEscapesStringOptions(): void
    {
        $filter = new SelectFilter('regimeniva', 'regimeniva', 'vat-regime', [self::PAYLOAD => self::PAYLOAD]);
        $this->assertEscaped($filter->render());
    }

    public function testSelectKeepsSelectedOption(): void
    {
        $filter = new SelectFilter('regimeniva', 'regimeniva', 'vat-regime', [
            new CodeModel(['code' => 'General', 'description' => 'General']),
            new CodeModel(['code' => 'Recargo', 'description' => 'Recargo']),
        ]);
        $filter->setValue('Recargo');
        $html = $filter->render();
        $this->assertStringContainsString('<option value="General">General</option>', $html);
        $this->assertStringContainsString('<option value="Recargo" selected="">Recargo</option>', $html);
    }

    public function testSelectWhereEscapesOptions(): void
    {
        $filter = new SelectWhereFilter('status', [
            ['label' => self::PAYLOAD, 'where' => []],
        ]);
        $this->assertEscaped($filter->render());
    }

    public function testStoredValueIsNotDoubleEscaped(): void
    {
        // los modelos guardan el texto ya codificado con Tools::noHtml()
        $stored = 'Tom &amp; Jerry &quot;S.L.&quot;';
        $filter = new SelectFilter('nombre', 'nombre', 'name', [
            new CodeModel(['code' => $stored, 'description' => $stored]),
        ]);
        $this->assertStringContainsString(
            '<option value="Tom &amp; Jerry &quot;S.L.&quot;">Tom &amp; Jerry &quot;S.L.&quot;</option>',
            $filter->render()
        );
    }

    private function assertEscaped(string $html): void
    {
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringNotContainsString('"></select>', $html);
        $this->assertStringContainsString('&lt;svg onload=alert(1)&gt;', $html);
    }
}
