<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2017-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Lib\Widget;

use FacturaScripts\Core\Lib\AssetManager;
use FacturaScripts\Core\Model\CodeModel;
use FacturaScripts\Core\Tools;

/**
 * Widget de texto libre con sugerencias, declarado con type="datalist" en las vistas XMLView.
 * Hereda de WidgetSelect la carga de opciones desde un modelo o desde una lista de valores,
 * pero las presenta en un elemento datalist de HTML5, de modo que el usuario puede escribir
 * cualquier valor y no solo elegir uno de los propuestos.
 * Cuando el widget depende de otro campo (atributo parent) cada fila necesita su propio
 * datalist, porque JavaScript lo recarga según el valor del campo padre; en el resto de casos
 * todas las filas comparten uno solo.
 *
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 */
class WidgetDatalist extends WidgetSelect
{
    /**
     * Id of the datalist shared by every row of the view.
     *
     * @var string
     */
    protected $listId = null;

    protected function assets(): void
    {
        $route = Tools::config('route');
        AssetManager::addJs($route . '/Dinamic/Assets/JS/WidgetDatalist.js?v=2');
    }

    /**
     * Html of the datalist with every available option.
     *
     * @return string
     */
    protected function datalistHtml(): string
    {
        $html = '<datalist id="' . $this->listId . '">';
        foreach ($this->values as $option) {
            $title = empty($option['title']) ? $option['value'] : $option['title'];
            $html .= '<option value="' . $title . '" />';
        }

        return $html . '</datalist>';
    }

    /**
     * @param string $type
     * @param string $extraClass
     *
     * @return string
     */
    protected function inputHtml($type = 'datalist', $extraClass = '')
    {
        $class = $this->combineClasses($this->css('form-control'), $this->class, $extraClass);
        if ($this->parent) {
            $class = $class . ' parentDatalist';
        }

        // los datalist en cascada los recarga javascript según el valor del campo padre,
        // así que cada fila necesita el suyo. Los demás comparten uno entre todas las filas,
        // porque los valores se cargan una sola vez y son idénticos para todas.
        $newList = $this->parent || null === $this->listId;
        if ($newList) {
            $this->listId = $this->fieldname . '-list-' . $this->getUniqueId();
        }

        $html = '<input type="text" name="' . $this->fieldname . '" value="' . $this->escapeHtml($this->value) . '"'
            . ' class="' . $class . '"'
            . ' list="' . $this->listId . '"'
            . $this->inputHtmlExtraParams()
            . ' parent="' . $this->parent . '"'
            . ' data-field="' . $this->fieldname . '"'
            . ' data-source="' . $this->source . '"'
            . ' data-fieldcode="' . $this->fieldcode . '"'
            . ' data-fieldtitle="' . $this->fieldtitle . '"'
            . ' data-fieldfilter="' . $this->fieldfilter . '"'
            . ' data-fieldsign="' . $this->fieldSign() . '"'
            . ' data-limit="' . $this->limit . '"'
            . '/>';

        return $newList ? $html . $this->datalistHtml() : $html;
    }

    /**
     * Set datasource data and Load data from Model into values array.
     *
     * @param array $child
     * @param bool $loadData
     */
    protected function setSourceData(array $child, bool $loadData = true)
    {
        $this->source = $child['source'];
        $this->fieldcode = $child['fieldcode'] ?? 'id';
        $this->fieldfilter = $child['fieldfilter'] ?? $this->fieldfilter;
        $this->fieldtitle = $child['fieldtitle'] ?? $this->fieldcode;
        $this->limit = $child['limit'] ?? CodeModel::getlimit();
        if ($loadData && $this->source) {
            // el límite de CodeModel es estático: lo cambiamos solo mientras cargamos los valores
            $previousLimit = static::$codeModel::getLimit();
            static::$codeModel::setLimit($this->limit);
            $values = static::$codeModel->all($this->source, $this->fieldcode, $this->fieldtitle, false);
            $this->setValuesFromCodeModel($values, $this->translate);
            static::$codeModel::setLimit($previousLimit);
        }
    }
}
