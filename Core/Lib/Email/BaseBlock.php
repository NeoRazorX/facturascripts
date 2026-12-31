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

/**
 * Clase base de los bloques que componen el cuerpo de un email. Cada bloque se
 * encarga de generar su propio fragmento de HTML mediante el método render(),
 * indicando si se está dibujando en el cuerpo o en el pie del mensaje, y puede
 * recibir clases CSS y estilos propios. También permite crear el bloque a partir
 * de un shortcode de la plantilla y asignarle el código de verificación del correo.
 *
 * @author Carlos Garcia Gomez      <carlos@facturascripts.com>
 * @author Daniel Fernández Giménez <contacto@danielfg.es>
 */
abstract class BaseBlock
{
    /** Tipografía de los emails: solo fuentes que tienen todos los clientes de correo */
    const FONT = 'font-family:Arial,Helvetica,sans-serif;';

    /** @var string */
    protected $css;

    /** @var bool */
    protected $footer = false;

    /** @var string */
    protected $style;

    /** @var string */
    protected $verificode;

    abstract public function render(bool $footer = false): string;

    /**
     * Crea una instancia del bloque a partir de los atributos y contenido de un shortcode.
     * Las subclases deben sobreescribir este método para mapear correctamente sus parámetros.
     */
    public static function fromShortcode(array $attrs, string $content): static
    {
        return new static($content);
    }

    public function setVerificode(string $code): void
    {
        $this->verificode = $code;
    }

    /**
     * Devuelve el atributo style del bloque, con los estilos por defecto y los indicados al crearlo.
     */
    protected function styleAttribute(string $default = ''): string
    {
        $style = ($this->useDefaultStyle() ? $default : '') . $this->style;

        return '' === $style ? '' : ' style="' . $style . '"';
    }

    /**
     * Los estilos por defecto van en línea porque algunos clientes de correo ignoran la etiqueta style.
     * No se aplican si el bloque tiene sus propias clases css, ni con las plantillas de los plugins,
     * que ya definen el aspecto de los bloques.
     */
    protected function useDefaultStyle(): bool
    {
        return empty($this->css) && NewMail::getTemplate() === NewMail::DEFAULT_TEMPLATE;
    }
}
