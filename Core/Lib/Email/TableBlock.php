<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2019-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Lib\Email;

use FacturaScripts\Core\Template\ExtensionsTrait;

/**
 * Bloque de email que dibuja una tabla HTML a partir de un array de cabeceras y otro
 * de filas. Cada fila es a su vez un array cuyos elementos se convierten en celdas.
 * Admite clases CSS y estilos propios, y utiliza los de la plantilla por defecto si
 * no se indica ninguno.
 *
 * @author Carlos Garcia Gomez      <carlos@facturascripts.com>
 * @author Daniel Fernández Giménez <contacto@danielfg.es>
 */
class TableBlock extends BaseBlock
{
    use ExtensionsTrait;

    /** @var array */
    protected $header;

    /** @var array */
    protected $rows;

    public function __construct(array $header, array $rows, string $css = '', string $style = '')
    {
        $this->css = $css;
        $this->style = $style;
        $this->header = $header;
        $this->rows = $rows;
    }

    public static function fromShortcode(array $attrs, string $content): static
    {
        return new static([], [], $attrs['css'] ?? '', $attrs['style'] ?? '');
    }

    public function render(bool $footer = false): string
    {
        $this->footer = $footer;
        $return = $this->pipe('render');
        return $return ??
            '<table class="' . (empty($this->css) ? 'table mb-15 w-100' : $this->css) . '"'
            . $this->styleAttribute('width:100%;margin:0 0 24px 0;border-collapse:collapse;')
            . '>'
            . '<thead>'
            . '<tr>' . $this->renderHeaders() . '</tr>'
            . '</thead>'
            . '<tbody>' . $this->renderRows() . '</tbody>'
            . '</table>';
    }

    protected function renderHeaders(): string
    {
        $return = $this->pipe('renderHeaders');
        if ($return) {
            return $return;
        }

        $style = $this->useDefaultStyle()
            ? ' style="padding:10px 4px;border-bottom:2px solid #2458b8;' . self::FONT
                . 'font-size:13px;line-height:18px;font-weight:bold;color:#5b6672;text-align:left;"'
            : '';

        $html = '';
        foreach ($this->header as $head) {
            $html .= '<th' . $style . '>' . $head . '</th>';
        }

        return $html;
    }

    protected function renderRows(): string
    {
        $return = $this->pipe('renderRows');
        if ($return) {
            return $return;
        }

        $style = $this->useDefaultStyle()
            ? ' style="padding:12px 4px;border-bottom:1px solid #dfe4ea;' . self::FONT
                . 'font-size:15px;line-height:20px;color:#1f2933;text-align:left;"'
            : '';

        $html = '';
        foreach ($this->rows as $row) {
            $html .= '<tr>';
            foreach ($row as $col) {
                $html .= '<td' . $style . '>' . $col . '</td>';
            }
            $html .= '</tr>';
        }

        return $html;
    }
}
