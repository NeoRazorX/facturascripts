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

    /** Motivo de descarte: la ciudad existe en su provincia, pero con otro identificador. */
    public const DISCARD_DIFFERENT_ID = 'different-id';

    /** Motivo de descarte: la fila no tiene número, o su país o su ciudad no son válidos. */
    public const DISCARD_INVALID_ROW = 'invalid-row';

    /** Motivo de descarte: la ciudad no existe en ninguna provincia. */
    public const DISCARD_MISSING_CITY = 'missing-city';

    /** Motivo de descarte: la provincia no existe. */
    public const DISCARD_MISSING_PROVINCE = 'missing-province';

    /** Motivo de descarte: solo hay ciudades con ese nombre en otras provincias. */
    public const DISCARD_OTHER_PROVINCE = 'other-province';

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
     * El detalle de los descartes viene en 'details', con un elemento por ciudad del archivo.
     *
     * @return array|null ['added' => int, 'discarded' => int, 'details' => array], o null si no
     * hay archivo de datos. Ver explainDiscarded() para el formato de 'details'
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
        $discardedCities = [];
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
                $validRow = '' !== $number && isset($countries[$codpais]) && isset($fileNames[$idciudad]);
                $key = $idprovincia . '|' . $idciudad . '|' . (int)$validRow;
                $discardedCities[$key] ??= [
                    'idciudad' => $idciudad,
                    'idprovincia' => $idprovincia,
                    'ciudad' => $fileNames[$idciudad] ?? '',
                    'valid' => $validRow,
                    'codes' => 0
                ];
                $discardedCities[$key]['codes']++;
                continue;
            }

            $values[] = '(' . self::db()->var2str($codpais)
                . ',' . self::db()->var2str($idprovincia)
                . ',' . self::db()->var2str($idciudad)
                . ',' . self::db()->var2str($number)
                . ',' . self::db()->var2str(Tools::dateTime()) . ')';
        }

        $details = static::explainDiscarded(array_values($discardedCities), $names, $provinces);

        // insertamos por bloques, ignorando los que ya existen
        $columns = implode(',', array_map(function (string $name): string {
            return self::db()->escapeColumn($name);
        }, ['codpais', 'idprovincia', 'idciudad', 'number', 'creation_date']));
        $isPostgres = 'postgresql' === Tools::config('db_type');
        $insert = ($isPostgres ? 'INSERT INTO ' : 'INSERT IGNORE INTO ') . static::tableName()
            . ' (' . $columns . ') VALUES ';
        $suffix = $isPostgres ? ' ON CONFLICT DO NOTHING;' : ';';

        $before = static::count();
        $newTransaction = false === self::db()->inTransaction() && self::db()->beginTransaction();
        foreach (array_chunk($values, 1000) as $chunk) {
            if (false === self::db()->exec($insert . implode(',', $chunk) . $suffix)) {
                if ($newTransaction) {
                    self::db()->rollback();
                }
                return ['added' => 0, 'discarded' => $discarded + count($values), 'details' => $details];
            }
        }
        if ($newTransaction) {
            self::db()->commit();
        }

        return ['added' => static::count() - $before, 'discarded' => $discarded, 'details' => $details];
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
     * Averigua por qué se ha descartado cada ciudad del archivo de datos, buscándola por su
     * nombre entre las ciudades instaladas: primero en su provincia y después en las demás.
     *
     * @param array $cities ciudades descartadas: idciudad, idprovincia, ciudad, valid y codes
     * @param array $names nombre de cada ciudad instalada, por idciudad
     * @param array $provinces idprovincia de cada ciudad instalada, por idciudad
     *
     * @return array lista de ['reason' => string (constante DISCARD_*), 'codes' => int (códigos postales
     * descartados), 'idciudad' => int, 'ciudad' => string, 'provincia' => string (los tres, según el
     * archivo), 'found' => array (ciudades instaladas encontradas: idciudad, ciudad y provincia)]
     */
    protected static function explainDiscarded(array $cities, array $names, array $provinces): array
    {
        if (empty($cities)) {
            return [];
        }

        // nombre de las provincias instaladas y de las del archivo
        $provinceNames = [];
        foreach (self::db()->select('SELECT idprovincia, provincia FROM ' . Provincia::tableName()) as $row) {
            $provinceNames[(int)$row['idprovincia']] = (string)Tools::fixHtml($row['provincia']);
        }
        $fileProvinces = [];
        $provincesPath = CSVImport::getTableFilePath(Provincia::tableName());
        if (false === empty($provincesPath)) {
            foreach (CSVImport::readFile($provincesPath)->data as $row) {
                $fileProvinces[(int)($row['idprovincia'] ?? 0)] = (string)($row['provincia'] ?? '');
            }
        }

        // ciudades instaladas por provincia y por nombre, sin mayúsculas, tildes, espacios ni signos
        $normalize = function (string $name): string {
            return str_replace('-', '', Tools::slug((string)Tools::fixHtml($name)));
        };
        $byProvince = [];
        $byName = [];
        foreach ($names as $id => $name) {
            $byProvince[$provinces[$id]][] = $id;
            $byName[$normalize($name)][] = $id;
        }

        $details = [];
        foreach ($cities as $city) {
            $idprovincia = $city['idprovincia'];
            $sameName = $city['valid'] ? $byName[$normalize($city['ciudad'])] ?? [] : [];
            $found = array_filter($sameName, function (int $id) use ($provinces, $idprovincia): bool {
                return $provinces[$id] === $idprovincia;
            });

            // si en su provincia no hay ninguna con el mismo nombre, buscamos nombres parecidos
            if ($city['valid'] && empty($found)) {
                $found = array_filter(
                    $byProvince[$idprovincia] ?? [],
                    function (int $id) use ($names, $city): bool {
                        return static::isSameCityName($names[$id], $city['ciudad']);
                    }
                );
            }

            if (false === $city['valid']) {
                $reason = self::DISCARD_INVALID_ROW;
            } elseif (false === isset($provinceNames[$idprovincia])) {
                $reason = self::DISCARD_MISSING_PROVINCE;
            } elseif (false === empty($found)) {
                $reason = self::DISCARD_DIFFERENT_ID;
            } elseif (false === empty($sameName)) {
                $reason = self::DISCARD_OTHER_PROVINCE;
                $found = $sameName;
            } else {
                $reason = self::DISCARD_MISSING_CITY;
            }

            $details[] = [
                'reason' => $reason,
                'codes' => $city['codes'],
                'idciudad' => $city['idciudad'],
                'ciudad' => $city['ciudad'],
                'provincia' => $fileProvinces[$idprovincia] ?? $provinceNames[$idprovincia] ?? '#' . $idprovincia,
                'found' => array_values(array_map(function (int $id) use ($names, $provinces, $provinceNames): array {
                    return [
                        'idciudad' => $id,
                        'ciudad' => (string)Tools::fixHtml($names[$id]),
                        'provincia' => $provinceNames[$provinces[$id]] ?? '#' . $provinces[$id]
                    ];
                }, $found))
            ];
        }

        return $details;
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
