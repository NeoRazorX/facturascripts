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

use FacturaScripts\Core\Tools;

/**
 * Fila de estadísticas de un XMLView. Pinta una serie de etiquetas con forma de
 * botón, cada una con su icono, color y enlace, cuyo valor se obtiene llamando al
 * método del controlador indicado en el atributo function del elemento datalabel.
 * Se emplea para mostrar contadores y totales rápidos encima de una vista.
 *
 * @author Carlos García Gómez  <carlos@facturascripts.com>
 */
class RowStatistics extends VisualItem
{
    /** @var array */
    protected $children;

    /**
     * @param array $data
     */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->children = $data['children'];
    }

    /**
     * @param object $controller
     * @param bool $small Botones pequeños, para los formularios de edición.
     *
     * @return string
     */
    public function render(&$controller, bool $small = false): string
    {
        $html = '';
        foreach ($this->children as $child) {
            if ($child['tag'] === 'datalabel') {
                // en los formularios de edición los botones son pequeños, como el resto de sus botones
                $child['class'] = trim(($child['class'] ?? '') . ($small ? ' btn-sm' : ''));
                $html .= $this->renderDataLabel($controller, $child);
            }
        }

        return $html;
    }

    /**
     * @param object $controller
     * @param array $data
     *
     * @return string
     */
    protected function renderDataLabel(&$controller, array $data): string
    {
        $color = isset($data['color']) ? $this->colorToClass($data['color'], 'btn-') : 'btn-light';
        $icon = isset($data['icon']) ? '<i class="' . $data['icon'] . ' fa-fw"></i> ' : '';
        $label = isset($data['label']) ? Tools::trans($data['label']) : '';
        $link = $data['link'] ?? '#';
        $divID = empty($data['id']) ? '' : ' id="' . $data['id'] . '"';
        $class = empty($data['class']) ? '' : $data['class'];

        if (!isset($data['function'])) {
            return ' ERROR';
        }

        $value = method_exists($controller, $data['function']) ? $controller->{$data['function']}() : '-';
        return ' <a href="' . $link . '"' . $divID . ' class="btn ' . $color . ' ' . $class . ' mb-2">' . $icon . $label . ' ' . $value . '</a>';
    }
}
