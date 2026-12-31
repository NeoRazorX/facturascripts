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
 * Bloque de email que muestra un párrafo de texto. Convierte los saltos de línea del
 * texto en etiquetas HTML para respetar el formato original, y permite personalizar
 * las clases CSS y los estilos del párrafo.
 *
 * @author Carlos Garcia Gomez      <carlos@facturascripts.com>
 * @author Daniel Fernández Giménez <contacto@danielfg.es>
 */
class TextBlock extends BaseBlock
{
    use ExtensionsTrait;

    /** @var string */
    protected $text;

    public function __construct(string $text, string $css = '', string $style = '')
    {
        $this->css = $css;
        $this->style = $style;
        $this->text = $text;
    }

    public static function fromShortcode(array $attrs, string $content): static
    {
        return new static(
            $attrs['text'] ?? $content,
            $attrs['css'] ?? '',
            $attrs['style'] ?? ''
        );
    }

    public function render(bool $footer = false): string
    {
        $this->footer = $footer;
        $return = $this->pipe('render');
        return $return ?? '<p class="' . (empty($this->css) ? 'text' : $this->css) . '"'
        . $this->styleAttribute('margin:0 0 16px 0;' . self::FONT . 'font-size:16px;line-height:25px;color:#1f2933;')
        . '>' . nl2br($this->text) . '</p>';
    }
}
