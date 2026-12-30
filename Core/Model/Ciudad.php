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

use FacturaScripts\Core\Lib\Import\CSVImport;
use FacturaScripts\Core\Lib\Import\DataFileRestorer;
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;

/**
 * Ciudad
 *
 * @author Carlos García Gómez  <carlos@facturascripts.com>
 * @author Frank Aguirre        <faguirre@soenac.com>
 */
class Ciudad extends ModelClass
{
    use ModelTrait;

    /** @var string Nombre alternativo o alias de la ciudad. */
    public $alias;

    /** @var string Nombre de la ciudad. */
    public $ciudad;

    /** @var string Código geográfico identificativo de la ciudad. */
    public $codeid;

    /** @var string Fecha y hora de creación de la ciudad. */
    public $creation_date;

    /** @var int Identificador único de la ciudad. */
    public $idciudad;

    /** @var int Identificador de la provincia a la que pertenece la ciudad. */
    public $idprovincia;

    /** @var string Nombre del último usuario que modificó la ciudad. */
    public $last_nick;

    /** @var string Fecha y hora de la última modificación. */
    public $last_update;

    /** @var float Latitud geográfica de la ciudad. */
    public $latitude;

    /** @var float Longitud geográfica de la ciudad. */
    public $longitude;

    /** @var string Nombre del usuario que creó la ciudad. */
    public $nick;

    /**
     * Devuelve los nombres de las ciudades que contienen el texto indicado, sin repetir.
     *
     * @param string $query texto a buscar, de al menos 2 caracteres
     * @param int $limit número máximo de nombres
     *
     * @return string[] primero los nombres que empiezan por el texto y después el resto, por orden alfabético
     */
    public static function findNames(string $query, int $limit = 50): array
    {
        // los comodines los ponemos nosotros
        $query = trim(str_replace('%', '', $query));
        if (mb_strlen($query) < 2 || $limit < 1) {
            return [];
        }

        $names = [];
        $text = mb_strtolower(Tools::noHtml($query), 'UTF8');
        foreach ([$text . '%', '%' . $text . '%'] as $pattern) {
            // la misma ciudad puede estar en varias provincias: pedimos más filas y quitamos las repetidas
            foreach (static::all([Where::like('ciudad', $pattern)], ['ciudad' => 'ASC'], 0, $limit * 2) as $city) {
                $names[$city->ciudad] = (string)Tools::fixHtml($city->ciudad);
            }

            if (count($names) >= $limit) {
                break;
            }
        }

        return array_slice(array_values($names), 0, $limit);
    }

    /** @return Provincia|null */
    public function getProvince(): ?Provincia
    {
        return $this->belongsTo(Provincia::class, 'idprovincia');
    }

    /** @return PuntoInteresCiudad[] */
    public function getPuntosInteres(): array
    {
        return $this->hasMany(PuntoInteresCiudad::class, 'idciudad');
    }

    public function install(): string
    {
        // needed dependency
        new Provincia();

        return parent::install();
    }

    public static function primaryColumn(): string
    {
        return 'idciudad';
    }

    /**
     * Añade las ciudades del archivo de datos del país predeterminado que todavía no existen,
     * según su identificador o, si el archivo no lo trae, según su nombre y su provincia. No
     * modifica ni elimina las existentes. No se añaden aquellas cuya provincia no existe o no es la
     * misma que en el archivo de provincias, cuyo identificador usa otra ciudad, que ya existen con
     * otro identificador o cuyo nombre se parece al de otra de su provincia que no está en el archivo.
     *
     * @return array|null ver DataFileRestorer::restore(); null si no hay archivo de datos
     */
    public static function restoreFromDataFile(): ?array
    {
        // provincias del archivo de datos
        $fileProvinces = [];
        $fileCountries = [];
        $provincesPath = CSVImport::getTableFilePath(Provincia::tableName());
        if (false === empty($provincesPath)) {
            foreach (CSVImport::readFile($provincesPath)->data as $row) {
                $fileProvinces[$row['idprovincia'] ?? ''] = (string)($row['provincia'] ?? '');
                $fileCountries[$row['idprovincia'] ?? ''] = (string)($row['codpais'] ?? '');
            }
        }

        // solo son válidas las provincias instaladas que coinciden con las del archivo
        $provinces = [];
        foreach (Provincia::all() as $province) {
            $id = $province->idprovincia;
            if (
                isset($fileProvinces[$id])
                && $fileCountries[$id] === $province->codpais
                && DataFileRestorer::isSameName((string)$province->provincia, $fileProvinces[$id])
            ) {
                $provinces[$id] = (string)$province->provincia;
            }
        }

        return DataFileRestorer::restore(
            new static(),
            'ciudad',
            'ciudad',
            'idprovincia',
            $provinces,
            $fileProvinces
        );
    }

    public static function tableName(): string
    {
        return 'ciudades';
    }

    public function test(): bool
    {
        $this->creation_date = $this->creation_date ?? Tools::dateTime();
        $this->nick = $this->nick ?? Session::user()->nick;
        $this->alias = Tools::noHtml($this->alias);
        $this->ciudad = Tools::noHtml($this->ciudad);

        return parent::test();
    }

    public function url(string $type = 'auto', string $list = 'ListPais?activetab=List'): string
    {
        if ('list' === $type && !empty($this->id())) {
            return $this->getProvince()->url() . '&activetab=List' . $this->modelClassName();
        }

        return parent::url($type, $list);
    }

    protected function saveUpdate(): bool
    {
        $this->last_nick = Session::user()->nick;
        $this->last_update = Tools::dateTime();

        return parent::saveUpdate();
    }
}
