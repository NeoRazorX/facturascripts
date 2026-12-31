<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2023-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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
 * Bloque contenedor de un email. Agrupa otros bloques dentro de un div y los dibuja
 * en orden, de forma que se pueden aplicar clases CSS o estilos comunes a todo el
 * conjunto. Si no se indican clases propias utiliza las de bloque por defecto.
 *
 * @author Carlos Garcia Gomez      <carlos@facturascripts.com>
 * @author Daniel Fernández Giménez <contacto@danielfg.es>
 */
class BoxBlock extends BaseBlock
{
    use ExtensionsTrait;

    /** @var array */
    protected $blocks;

    public function __construct(array $blocks, string $css = '', string $style = '')
    {
        $this->css = $css;
        $this->style = $style;
        $this->blocks = $blocks;
    }

    public static function fromShortcode(array $attrs, string $content): static
    {
        return new static([], $attrs['css'] ?? '', $attrs['style'] ?? '');
    }

    public function render(bool $footer = false): string
    {
        $this->footer = $footer;
        $return = $this->pipe('render');
        if ($return) {
            return $return;
        }

        $html = '';
        foreach ($this->blocks as $block) {
            if ($block instanceof BaseBlock) {
                $html .= $block->render($footer);
            }
        }

        return '<div class="' . (empty($this->css) ? 'block mb-15' : $this->css) . '"'
            . $this->styleAttribute('margin:0 0 16px 0;padding:20px 20px 4px 20px;border:1px solid #dfe4ea;border-radius:6px;')
            . '>' . $html . '</div>';
    }
}
