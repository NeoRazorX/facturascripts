<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Lib\Import;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Tools;

/**
 * Añade a una tabla los registros de su archivo de datos (Core/Data) que todavía no existen,
 * comparándolos por su identificador. No modifica ni elimina los registros existentes. Los que
 * no se pueden añadir se devuelven con el motivo, para poder informar al usuario.
 */
class DataFileRestorer
{
    /** Motivo: ya existe con otro identificador. */
    public const DISCARD_DUPLICATED = 'duplicated';

    /** Motivo: su identificador ya lo usa otro registro distinto. */
    public const DISCARD_ID_IN_USE = 'id-in-use';

    /** Motivo: la fila del archivo no tiene identificador o nombre. */
    public const DISCARD_INVALID_ROW = 'invalid-row';

    /** Motivo: el registro del que depende no existe o no es el mismo que el del archivo. */
    public const DISCARD_MISSING_PARENT = 'missing-parent';

    /** Motivo: existe con el mismo identificador, pero depende de otro registro. */
    public const DISCARD_OTHER_PARENT = 'other-parent';

    /** Motivo: la base de datos no ha aceptado el registro. */
    public const DISCARD_REJECTED = 'rejected';

    /**
     * Indica si el nombre instalado corresponde al del archivo de datos. Se admiten los
     * cambios habituales entre versiones del archivo: mayúsculas, tildes, espacios, guiones o
     * apóstrofos, el artículo o una parte de los nombres compuestos y bilingües (Palma de
     * Mallorca y Palma, Elche y Elx/Elche) y variantes ortográficas próximas, con una o dos
     * letras de diferencia (Benasal y Benassal).
     *
     * @param string $installed nombre instalado
     * @param string $file nombre en el archivo de datos
     *
     * @return bool
     */
    public static function isSameName(string $installed, string $file): bool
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

    /**
     * Restaura los registros que faltan. Si el modelo no depende de otro (los países), basta con
     * que exista el identificador; si depende de otro, también se comprueba que el registro con
     * ese identificador sea el mismo, por su nombre y por el registro del que depende.
     *
     * @param ModelClass $model modelo a restaurar
     * @param string $nameColumn columna con el nombre
     * @param string $uniqueColumn columna que no se puede repetir, dentro del mismo padre si lo hay
     * @param string $parentColumn columna con el identificador del padre; vacía si no lo tiene
     * @param array $parents nombre de cada padre válido, por identificador
     * @param array $fileParents nombre de cada padre según su archivo de datos, por identificador
     *
     * @return array|null null si no hay archivo de datos, o ['added' => int, 'discarded' => int, 'error' => bool
     * (la base de datos ha fallado y no se ha añadido nada), 'details' => array (los descartados: ['reason' =>
     * string (constante DISCARD_*), 'id' => string, 'name' => string, 'parent' => string, 'found' => array
     * (registros existentes relacionados: id, name y parent)])]
     */
    public static function restore(
        ModelClass $model,
        string $nameColumn,
        string $uniqueColumn,
        string $parentColumn = '',
        array $parents = [],
        array $fileParents = []
    ): ?array {
        $filePath = CSVImport::getTableFilePath($model::tableName());
        if (empty($filePath)) {
            return null;
        }

        // registros instalados, y su índice por padre y por valor único
        $idColumn = $model::primaryColumn();
        $installed = self::installed($model, $nameColumn, $uniqueColumn, $parentColumn);
        $byParent = [];
        $byUnique = [];
        foreach ($installed as $id => $item) {
            $byParent[$item['parent']][] = $id;
            if ('' !== $item['unique']) {
                $byUnique[$item['parent'] . '|' . $item['unique']] = $id;
            }
        }

        $rows = [];
        $details = [];
        foreach (CSVImport::readFile($filePath)->data as $row) {
            $id = trim((string)($row[$idColumn] ?? ''));
            $name = trim((string)($row[$nameColumn] ?? ''));
            $parent = '' === $parentColumn ? '' : trim((string)($row[$parentColumn] ?? ''));
            $unique = self::normalize((string)($row[$uniqueColumn] ?? ''));

            $found = [];
            $sameUnique = '' === $unique ? null : $byUnique[$parent . '|' . $unique] ?? null;
            if ('' === $id || '' === $name) {
                $reason = self::DISCARD_INVALID_ROW;
            } elseif (isset($installed[$id]) && ('' === $parentColumn || (string)$sameUnique === $id)) {
                // ya existe
                continue;
            } elseif (null !== $sameUnique) {
                $reason = self::DISCARD_DUPLICATED;
                $found = [$sameUnique];
            } elseif (isset($installed[$id])) {
                if ($installed[$id]['parent'] === $parent && self::isSameName($installed[$id]['name'], $name)) {
                    // ya existe, con un nombre algo distinto
                    continue;
                }

                // puede que exista con otro identificador y un nombre parecido
                $found = array_filter(
                    $byParent[$parent] ?? [],
                    function ($other) use ($installed, $name): bool {
                        return self::isSameName($installed[$other]['name'], $name);
                    }
                );
                if (empty($found)) {
                    // en otro padre solo vale el mismo nombre, porque uno parecido suele ser otro registro
                    $reason = self::normalize($installed[$id]['name']) === self::normalize($name)
                        ? self::DISCARD_OTHER_PARENT
                        : self::DISCARD_ID_IN_USE;
                    $found = [$id];
                } else {
                    $reason = self::DISCARD_DUPLICATED;
                }
            } elseif ('' !== $parentColumn && false === isset($parents[$parent])) {
                $reason = self::DISCARD_MISSING_PARENT;
            } else {
                // lo añadimos a los índices para detectar también los repetidos dentro del archivo
                $rows[$id] = $row;
                $installed[$id] = ['name' => $name, 'parent' => $parent, 'unique' => $unique];
                $byParent[$parent][] = $id;
                if ('' !== $unique) {
                    $byUnique[$parent . '|' . $unique] = $id;
                }
                continue;
            }

            $details[] = [
                'reason' => $reason,
                'id' => $id,
                'name' => $name,
                'parent' => (string)($fileParents[$parent] ?? $parents[$parent] ?? $parent),
                'found' => array_values(array_map(function ($other) use ($installed, $parents): array {
                    $parent = $installed[$other]['parent'];
                    return [
                        'id' => (string)$other,
                        'name' => (string)Tools::fixHtml($installed[$other]['name']),
                        'parent' => (string)Tools::fixHtml((string)($parents[$parent] ?? $parent))
                    ];
                }, $found))
            ];
        }

        $error = false === self::insert($model, $rows);
        $added = 0;
        if (false === $error && false === empty($rows)) {
            // comprobamos cuáles se han añadido, porque las inserciones ignoran los conflictos
            $saved = self::installed($model, $nameColumn, $uniqueColumn, $parentColumn);
            foreach ($rows as $id => $row) {
                if (isset($saved[$id])) {
                    $added++;
                    continue;
                }

                $parent = $installed[$id]['parent'];
                $details[] = [
                    'reason' => self::DISCARD_REJECTED,
                    'id' => (string)$id,
                    'name' => $installed[$id]['name'],
                    'parent' => (string)($fileParents[$parent] ?? $parents[$parent] ?? $parent),
                    'found' => []
                ];
            }
        }

        return ['added' => $added, 'discarded' => count($details), 'error' => $error, 'details' => $details];
    }

    /**
     * Inserta las filas por bloques, dentro de una transacción e ignorando los conflictos.
     *
     * @param ModelClass $model modelo al que pertenecen las filas
     * @param array $rows filas del archivo de datos
     *
     * @return bool false si la base de datos falla; en ese caso no se añade ninguna
     */
    private static function insert(ModelClass $model, array $rows): bool
    {
        if (empty($rows)) {
            return true;
        }

        $db = new DataBase();
        $table = $model::tableName();
        $columns = array_keys(reset($rows));
        $isPostgres = 'postgresql' === Tools::config('db_type');
        $insert = ($isPostgres ? 'INSERT INTO ' : 'INSERT IGNORE INTO ') . $table . ' ('
            . implode(',', array_map([$db, 'escapeColumn'], $columns)) . ',creation_date) VALUES ';
        $suffix = $isPostgres ? ' ON CONFLICT DO NOTHING;' : ';';

        $values = [];
        foreach ($rows as $row) {
            // las celdas vacías se guardan como null, porque hay columnas numéricas
            $values[] = '(' . implode(',', array_map(function (string $column) use ($db, $row): string {
                $value = (string)($row[$column] ?? '');
                return $db->var2str('' === $value || 'NULL' === $value ? null : $value);
            }, $columns)) . ',' . $db->var2str(Tools::dateTime()) . ')';
        }

        $newTransaction = false === $db->inTransaction() && $db->beginTransaction();
        foreach (array_chunk($values, 1000) as $chunk) {
            if (false === $db->exec($insert . implode(',', $chunk) . $suffix)) {
                if ($newTransaction) {
                    $db->rollback();
                }
                return false;
            }
        }
        if ($newTransaction) {
            $db->commit();
        }

        // hemos insertado los identificadores a mano: en postgresql hay que actualizar la secuencia
        $db->updateSequence($table, $model->getModelFields());
        $model->clearCache();

        return true;
    }

    /**
     * Devuelve los registros de la tabla, por identificador.
     *
     * @param ModelClass $model
     * @param string $nameColumn
     * @param string $uniqueColumn
     * @param string $parentColumn
     *
     * @return array lista de ['name' => string, 'parent' => string, 'unique' => string (normalizado)]
     */
    private static function installed(
        ModelClass $model,
        string $nameColumn,
        string $uniqueColumn,
        string $parentColumn
    ): array {
        $db = new DataBase();
        $items = [];
        foreach ($db->select('SELECT * FROM ' . $model::tableName()) as $row) {
            $items[$row[$model::primaryColumn()]] = [
                'name' => (string)$row[$nameColumn],
                'parent' => '' === $parentColumn ? '' : (string)$row[$parentColumn],
                'unique' => self::normalize((string)$row[$uniqueColumn])
            ];
        }

        return $items;
    }

    /**
     * Normaliza un valor único para compararlo sin mayúsculas ni tildes, como hace MySQL.
     *
     * @param string $value
     *
     * @return string
     */
    private static function normalize(string $value): string
    {
        return strtolower(Tools::ascii(trim((string)Tools::fixHtml($value))));
    }
}
