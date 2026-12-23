<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2024-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;

class CodigoPostal extends ModelClass
{
    use ModelTrait;

    /** @var string Código del país al que pertenece el código postal. */
    public $codpais;

    /** @var string Fecha y hora de creación del código postal. */
    public $creation_date;

    /** @var int Identificador único del código postal. */
    public $id;

    /** @var int Identificador de la ciudad asociada. */
    public $idciudad;

    /** @var int Identificador de la provincia asociada. */
    public $idprovincia;

    /** @var string Nombre del último usuario que modificó el código postal. */
    public $last_nick;

    /** @var string Fecha y hora de la última modificación. */
    public $last_update;

    /** @var string Nombre del usuario que creó el código postal. */
    public $nick;

    /** @var string Número del código postal. Es texto para conservar los ceros a la izquierda y admitir letras. */
    public $number;

    public function clear(): void
    {
        parent::clear();
        $this->codpais = Tools::settings('default', 'codpais', 'ESP');
    }

    /**
     * Devuelve las ciudades, con su provincia, que tienen asignado el código postal indicado.
     *
     * @param string $number código postal a buscar
     * @param string $codpais país en el que buscar; vacío para buscar en todos
     *
     * @return array lista de ['ciudad' => string, 'provincia' => string], ordenada por ciudad
     */
    public static function findPlaces(string $number, string $codpais = ''): array
    {
        $number = trim($number);
        if ('' === $number) {
            return [];
        }

        $where = [Where::eq('number', $number)];
        if ('' !== $codpais) {
            $where[] = Where::eq('codpais', $codpais);
        }

        $places = [];
        foreach (static::all($where, [], 0, 50) as $zipCode) {
            $city = Ciudad::find($zipCode->idciudad);
            $province = Provincia::find($zipCode->idprovincia);
            if (null === $city || null === $province) {
                continue;
            }

            $places[] = [
                'ciudad' => (string)Tools::fixHtml($city->ciudad),
                'provincia' => (string)Tools::fixHtml($province->provincia)
            ];
        }

        usort($places, function (array $a, array $b): int {
            return strcmp($a['ciudad'], $b['ciudad']);
        });

        return $places;
    }

    /** @return Ciudad|null */
    public function getCity(): ?Ciudad
    {
        return $this->belongsTo(Ciudad::class, 'idciudad');
    }

    public function install(): string
    {
        // needed dependencies
        new Ciudad();

        return parent::install();
    }

    /**
     * Añade los códigos postales del archivo de datos del país predeterminado que todavía
     * no existen. No modifica ni elimina los existentes. Se descartan los códigos cuya
     * ciudad no existe, no pertenece a la provincia indicada en el archivo o tiene un nombre
     * distinto al del archivo de ciudades, porque en esa instalación los identificadores de
     * las ciudades no coinciden con los del archivo. Por ejemplo, una ciudad creada por el
     * usuario puede tener el identificador que el archivo asigna a una ciudad nueva.
     *
     * @return array|null ['added' => int, 'discarded' => int], o null si no hay archivo de datos
     */
    public static function restoreFromDataFile(): ?array
    {
        $filePath = CSVImport::getTableFilePath(static::tableName());
        if (empty($filePath)) {
            return null;
        }

        // provincia y nombre de cada ciudad instalada
        $provinces = [];
        $names = [];
        $sqlCities = 'SELECT idciudad, idprovincia, ciudad FROM ' . Ciudad::tableName();
        foreach (self::db()->select($sqlCities) as $row) {
            $provinces[(int)$row['idciudad']] = (int)$row['idprovincia'];
            $names[(int)$row['idciudad']] = (string)$row['ciudad'];
        }

        // nombre de cada ciudad en el archivo de datos
        $fileNames = [];
        $citiesPath = CSVImport::getTableFilePath(Ciudad::tableName());
        if (false === empty($citiesPath)) {
            foreach (CSVImport::readFile($citiesPath)->data as $row) {
                $fileNames[(int)($row['idciudad'] ?? 0)] = (string)($row['ciudad'] ?? '');
            }
        }

        // países instalados
        $countries = [];
        foreach (Pais::all() as $country) {
            $countries[$country->codpais] = true;
        }

        $values = [];
        $discarded = 0;
        foreach (CSVImport::readFile($filePath)->data as $row) {
            $idciudad = (int)($row['idciudad'] ?? 0);
            $idprovincia = (int)($row['idprovincia'] ?? 0);
            $codpais = $row['codpais'] ?? '';
            $number = trim($row['number'] ?? '');
            if (
                '' === $number
                || false === isset($countries[$codpais])
                || false === isset($provinces[$idciudad])
                || $provinces[$idciudad] !== $idprovincia
                || false === isset($fileNames[$idciudad])
                || false === static::isSameCityName($names[$idciudad], $fileNames[$idciudad])
            ) {
                $discarded++;
                continue;
            }

            $values[] = '(' . self::db()->var2str($codpais)
                . ',' . self::db()->var2str($idprovincia)
                . ',' . self::db()->var2str($idciudad)
                . ',' . self::db()->var2str($number)
                . ',' . self::db()->var2str(Tools::dateTime()) . ')';
        }

        // insertamos por bloques, ignorando los que ya existen
        $columns = implode(',', array_map(function (string $name): string {
            return self::db()->escapeColumn($name);
        }, ['codpais', 'idprovincia', 'idciudad', 'number', 'creation_date']));
        $onConflict = in_array(Tools::config('db_type'), ['postgresql', 'sqlite'], true);
        $insert = ($onConflict ? 'INSERT INTO ' : 'INSERT IGNORE INTO ') . static::tableName()
            . ' (' . $columns . ') VALUES ';
        $suffix = $onConflict ? ' ON CONFLICT DO NOTHING;' : ';';

        $before = static::count();
        $newTransaction = false === self::db()->inTransaction() && self::db()->beginTransaction();
        foreach (array_chunk($values, 1000) as $chunk) {
            if (false === self::db()->exec($insert . implode(',', $chunk) . $suffix)) {
                if ($newTransaction) {
                    self::db()->rollback();
                }
                return ['added' => 0, 'discarded' => $discarded + count($values)];
            }
        }
        if ($newTransaction) {
            self::db()->commit();
        }

        return ['added' => static::count() - $before, 'discarded' => $discarded];
    }

    public static function tableName(): string
    {
        return "codigos_postales";
    }

    public function test(): bool
    {
        $this->creation_date = $this->creation_date ?? Tools::dateTime();
        $this->nick = $this->nick ?? Session::user()->nick;

        // el código postal es texto: quitamos espacios y html, y si queda vacío lo dejamos a null
        $number = Tools::noHtml(trim((string)$this->number));
        $this->number = '' === $number ? null : $number;

        return parent::test();
    }

    public function url(string $type = 'auto', string $list = 'ListPais?activetab=List'): string
    {
        // al volver al listado vamos a la pestaña de códigos postales de su ciudad
        $city = 'list' === $type && !empty($this->id()) ? $this->getCity() : null;
        if ($city) {
            return $city->url() . '&activetab=List' . $this->modelClassName();
        }

        return parent::url($type, $list);
    }

    /**
     * Indica si el nombre de la ciudad instalada corresponde al del archivo de datos.
     * Se admiten los cambios habituales entre versiones del archivo: mayúsculas, tildes,
     * espacios, guiones o apóstrofos, el artículo o una parte de los nombres compuestos
     * y bilingües (Palma de Mallorca y Palma, Elche y Elx/Elche) y variantes ortográficas
     * próximas, con una o dos letras de diferencia (Benasal y Benassal).
     *
     * @param string $installed nombre de la ciudad instalada
     * @param string $file nombre de la ciudad en el archivo de datos
     *
     * @return bool
     */
    protected static function isSameCityName(string $installed, string $file): bool
    {
        $installed = Tools::slug((string)Tools::fixHtml($installed), ' ');
        $file = Tools::slug((string)Tools::fixHtml($file), ' ');
        if ('' === $installed || '' === $file) {
            return false;
        }

        // iguales sin espacios ni signos
        $joinedInstalled = str_replace(' ', '', $installed);
        $joinedFile = str_replace(' ', '', $file);
        if ($joinedInstalled === $joinedFile) {
            return true;
        }

        // todas las palabras significativas de un nombre están en el otro
        $significant = function (string $name): array {
            return array_values(array_filter(explode(' ', $name), function (string $word): bool {
                return strlen($word) >= 3;
            }));
        };
        $wordsInstalled = $significant($installed);
        $wordsFile = $significant($file);
        $contained = empty(array_diff($wordsInstalled, $wordsFile)) || empty(array_diff($wordsFile, $wordsInstalled));
        if ($contained && !empty($wordsInstalled) && !empty($wordsFile)) {
            return true;
        }

        // variantes ortográficas próximas: una o dos letras de diferencia, según la longitud
        $maxDistance = min(strlen($joinedInstalled), strlen($joinedFile)) >= 6 ? 2 : 1;
        return levenshtein($joinedInstalled, $joinedFile) <= $maxDistance;
    }

    protected function saveUpdate(): bool
    {
        $this->last_nick = Session::user()->nick;
        $this->last_update = Tools::dateTime();

        return parent::saveUpdate();
    }
}
