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

use FacturaScripts\Core\Lib\Widget\WidgetAutocomplete;
use PHPUnit\Framework\TestCase;
use stdClass;

class WidgetAutocompleteTest extends TestCase
{
    public function testClearButtonDoesNotSubmitTheForm(): void
    {
        $model = new stdClass();
        $model->test = 'ABC';

        $widget = new WidgetAutocomplete($this->widgetData());
        $widget->setSelected('Selected value');
        $html = $widget->edit($model);

        // con valor, se muestra el botón para quitarlo, que no envía el formulario
        $this->assertStringContainsString('<input type="hidden" name="test" value="ABC"/>', $html);
        $this->assertStringContainsString('value="Selected value"', $html);
        $this->assertStringContainsString('onclick="return widgetAutocompleteClear(this);"', $html);
        $this->assertStringNotContainsString('submit', $html);

        // el botón va a la derecha del campo, en lugar de la lupa
        $this->assertStringContainsString('fa-delete-left', $html);
        $this->assertStringNotContainsString('fa-search', $html);
        $this->assertGreaterThan(strpos($html, 'widget-autocomplete'), strpos($html, 'widgetAutocompleteClear'));
    }

    public function testClearButtonIsNotRenderedWithoutValue(): void
    {
        $model = new stdClass();
        $model->test = null;

        $widget = new WidgetAutocomplete($this->widgetData());
        $widget->setSelected('Empty');
        $html = $widget->edit($model);

        // sin valor, la lupa va a la derecha del campo
        $this->assertGreaterThan(strpos($html, 'widget-autocomplete'), strpos($html, 'fa-search'));
        $this->assertStringNotContainsString('widgetAutocompleteClear', $html);
    }

    public function testClearButtonIsNotRenderedWhenReadOnly(): void
    {
        $model = new stdClass();
        $model->test = 'ABC';

        $widget = new WidgetAutocomplete($this->widgetData(['readonly' => 'true']));
        $widget->setSelected('Selected value');
        $html = $widget->edit($model);

        $this->assertStringContainsString('fa-search', $html);
        $this->assertStringNotContainsString('widgetAutocompleteClear', $html);
    }

    private function widgetData(array $extra = []): array
    {
        return array_merge([
            'children' => [],
            'fieldname' => 'test',
            'type' => 'autocomplete',
        ], $extra);
    }
}
