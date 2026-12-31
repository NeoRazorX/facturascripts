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
 * Bloque de email que dibuja un botón con un texto y un enlace. Al generar el HTML
 * añade automáticamente a la URL el parámetro verificode del correo, respetando los
 * parámetros que el enlace ya pudiera tener, de manera que se pueda comprobar que el
 * destinatario ha abierto el mensaje y llegado al enlace.
 *
 * @author Carlos Garcia Gomez      <carlos@facturascripts.com>
 * @author Daniel Fernández Giménez <contacto@danielfg.es>
 */
class ButtonBlock extends BaseBlock
{
    use ExtensionsTrait;

    /** @var string */
    protected $label;

    /** @var string */
    protected $href;

    public function __construct(string $label, string $href, string $css = '', string $style = '')
    {
        $this->css = $css;
        $this->style = $style;
        $this->label = $label;
        $this->href = $href;
    }

    public static function fromShortcode(array $attrs, string $content): static
    {
        return new static(
            $attrs['label'] ?? $content,
            $attrs['href'] ?? '',
            $attrs['css'] ?? '',
            $attrs['style'] ?? ''
        );
    }

    public function render(bool $footer = false): string
    {
        $this->footer = $footer;
        $return = $this->pipe('render');
        if ($return) {
            return $return;
        }

        $link = '<a href="' . $this->buildHref() . '"'
            . $this->styleAttribute('display:block;padding:14px 20px;border-radius:6px;background-color:#2458b8;'
                . self::FONT . 'font-size:16px;line-height:20px;font-weight:bold;color:#ffffff;'
                . 'text-align:center;text-decoration:none;')
            . '>' . $this->label . '</a>';

        if (false === $this->useDefaultStyle()) {
            return '<span class="' . (empty($this->css) ? 'btn w-100' : $this->css) . '">' . $link . '</span>';
        }

        // una tabla, para que Outlook también pinte el botón a todo el ancho
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"'
            . ' style="width:100%;margin:8px 0 24px 0;"><tr>'
            . '<td align="center" bgcolor="#2458b8" style="border-radius:6px;background-color:#2458b8;">'
            . $link . '</td></tr></table>';
    }

    protected function buildHref(): string
    {
        $query = parse_url($this->href, PHP_URL_QUERY);
        if ($query) {
            return $this->href . '&verificode=' . $this->verificode;
        }

        return $this->href . '?verificode=' . $this->verificode;
    }
}
