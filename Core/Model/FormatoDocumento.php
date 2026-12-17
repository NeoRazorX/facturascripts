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

namespace FacturaScripts\Core\Model;

use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;
use FacturaScripts\Core\Tools;

/**
 * Model to personalize the print format of sales and buy documents.
 *
 * @author Cristo M. Estévez Hernández  <cristom.estevez@gmail.com>
 * @author Carlos García Gómez          <carlos@facturascripts.com>
 */
class FormatoDocumento extends ModelClass
{
    use ModelTrait;

    /** @var bool Indica si el formato se aplica automáticamente al imprimir. */
    public $autoaplicar;

    /** @var string Código de la serie a la que se aplica el formato. */
    public $codserie;

    /** @var int Identificador único del formato de documento. */
    public $id;

    /** @var int Identificador de la empresa a la que pertenece el formato. */
    public $idempresa;

    /** @var int Identificador del archivo utilizado como logotipo. */
    public $idlogo;

    /** @var string Nombre identificativo del formato de documento. */
    public $nombre;

    /** @var string Texto adicional que se imprime en el documento. */
    public $texto;

    /** @var string Tipo de documento al que se aplica el formato. */
    public $tipodoc;

    /** @var string Título que se muestra al imprimir el documento. */
    public $titulo;

    public function clear(): void
    {
        parent::clear();
        $this->autoaplicar = true;
    }

    public function install(): string
    {
        // needed dependencies
        new Serie();
        new Empresa();

        return parent::install();
    }

    public static function tableName(): string
    {
        return 'formatos_documentos';
    }

    public function test(): bool
    {
        $this->nombre = empty($this->nombre) ? Tools::noHtml($this->titulo) : Tools::noHtml($this->nombre);
        $this->texto = Tools::noHtml($this->texto);
        $this->tipodoc = Tools::noHtml($this->tipodoc);
        $this->titulo = Tools::noHtml($this->titulo);

        if (empty($this->idempresa)) {
            $this->idempresa = Tools::settings('default', 'idempresa');
        }

        return parent::test();
    }

    public function url(string $type = 'auto', string $list = 'EditSettings?activetab=List'): string
    {
        return parent::url($type, $list);
    }
}
