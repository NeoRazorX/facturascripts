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

namespace FacturaScripts\Core\Lib;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Atributo;
use FacturaScripts\Dinamic\Model\AtributoValor;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\Variante;

/**
 * Genera las variantes de un producto a partir de las combinaciones de valores de sus atributos.
 * Los errores se registran en el log.
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
class VariantGenerator
{
    /** Número de columnas idatributovalorX de la tabla de variantes. */
    const MAX_ATTRIBUTES = 4;

    const MAX_COMBINATIONS = 500;

    const MAX_REFERENCE_LENGTH = 30;

    /** @var Atributo[] atributos de los valores cargados, por código */
    protected $attributes = [];

    /** @var Producto */
    protected $product;

    /** @var AtributoValor[] valores cargados, por id */
    protected $values = [];

    public function __construct(Producto $product)
    {
        $this->product = $product;
    }

    /**
     * Devuelve todas las combinaciones de los valores indicados, sin guardar nada. Cada una con:
     *   - values: los ids de los valores
     *   - description: los nombres de los valores
     *   - reference: la referencia propuesta o, si ya existe, la de la variante
     *   - exists: true si el producto ya tiene una variante con esos valores
     *
     * @param int[] $valueIds
     *
     * @return array vacío si no se pueden combinar
     */
    public function combinations(array $valueIds): array
    {
        if (empty($valueIds)) {
            Tools::log()->warning('no-selected-item');
            return [];
        }

        if (false === $this->loadValues($valueIds)) {
            return [];
        }

        $slots = $this->assignSlots(array_keys($this->attributes));
        if (empty($slots)) {
            return [];
        }

        // agrupamos los valores por atributo, en el orden de los selectores
        $groups = array_fill_keys($slots, []);
        foreach ($this->values as $value) {
            $groups[$value->codatributo][] = $value;
        }

        $total = array_product(array_map('count', $groups));
        if ($total > static::MAX_COMBINATIONS) {
            Tools::log()->warning('max-variant-combinations', [
                '%count%' => $total,
                '%max%' => static::MAX_COMBINATIONS
            ]);
            return [];
        }

        $combinations = [[]];
        foreach ($groups as $values) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($values as $value) {
                    $next[] = array_merge($combination, [$value]);
                }
            }
            $combinations = $next;
        }

        return $this->describe($combinations);
    }

    /**
     * Crea las variantes indicadas, todas o ninguna. Las combinaciones que ya existen se omiten.
     * Si una combinación lleva la referencia de la variante principal y esta está sin usar,
     * se le asignan los valores en lugar de crear otra.
     *
     * @param array $rows lista de ['values' => int[], 'reference' => string]
     *
     * @return Variante[] vacío si no se ha creado ninguna
     */
    public function generate(array $rows, float $cost = 0.0, float $margin = 0.0, float $price = 0.0): array
    {
        if (empty($rows)) {
            Tools::log()->warning('no-selected-item');
            return [];
        }

        if (count($rows) > static::MAX_COMBINATIONS) {
            Tools::log()->warning('max-variant-combinations', [
                '%count%' => count($rows),
                '%max%' => static::MAX_COMBINATIONS
            ]);
            return [];
        }

        $variants = $this->buildVariants($rows);
        if (empty($variants)) {
            return [];
        }

        $database = new DataBase();
        $newTransaction = false === $database->inTransaction() && $database->beginTransaction();

        foreach ($variants as $variant) {
            $variant->coste = $cost;
            $variant->margen = $margin;
            $variant->precio = $price;

            // actualizamos el producto una sola vez, al final
            $variant->disableProductUpdate();
            if (false === $variant->save()) {
                if ($newTransaction) {
                    $database->rollback();
                }
                Tools::log()->error('record-save-error');
                return [];
            }
            $variant->disableProductUpdate(false);
        }

        $variants[0]->getProducto()->updateInfo();

        if ($newTransaction) {
            $database->commit();
        }

        return $variants;
    }

    /**
     * Devuelve los atributos que tienen valores, con sus valores, indicando los que ya usa el producto.
     *
     * @return array lista de ['code', 'name', 'values' => [['id', 'name', 'used']]]
     */
    public function getAttributes(): array
    {
        $used = [];
        foreach ($this->product->getVariants() as $variant) {
            foreach ($this->variantValues($variant) as $id) {
                $used[$id] = true;
            }
        }

        $values = [];
        foreach (AtributoValor::all([], ['orden' => 'ASC', 'id' => 'ASC'], 0, 0) as $value) {
            $values[$value->codatributo][] = [
                'id' => (int)$value->id,
                'name' => Tools::fixHtml($value->valor),
                'used' => isset($used[$value->id])
            ];
        }

        $result = [];
        foreach (Atributo::all([], ['nombre' => 'ASC'], 0, 0) as $attribute) {
            if (isset($values[$attribute->codatributo])) {
                $result[] = [
                    'code' => $attribute->codatributo,
                    'name' => Tools::fixHtml($attribute->nombre),
                    'values' => $values[$attribute->codatributo]
                ];
            }
        }

        return $result;
    }

    public function getMainVariant(): ?Variante
    {
        foreach ($this->product->getVariants() as $variant) {
            if ($variant->referencia === $this->product->referencia) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Reparte los atributos entre los selectores de la variante: los que tienen posición fija van
     * a su selector y los genéricos, por nombre, a los que queden libres.
     *
     * @param string[] $codes
     *
     * @return string[] código de atributo por número de selector; vacío si no se pueden combinar
     */
    protected function assignSlots(array $codes): array
    {
        if (count($codes) > static::MAX_ATTRIBUTES) {
            Tools::log()->warning('max-variant-attributes', ['%max%' => static::MAX_ATTRIBUTES]);
            return [];
        }

        $slots = [];
        $generic = [];
        foreach ($codes as $code) {
            $attribute = $this->attributes[$code];
            $position = (int)$attribute->num_selector;
            if ($position < 1 || $position > static::MAX_ATTRIBUTES) {
                $generic[$attribute->codatributo] = $attribute->nombre;
                continue;
            }

            if (isset($slots[$position])) {
                Tools::log()->warning('variant-attributes-same-selector', [
                    '%attributes%' => $this->attributes[$slots[$position]]->nombre . ', ' . $attribute->nombre
                ]);
                return [];
            }

            $slots[$position] = $attribute->codatributo;
        }

        asort($generic);
        foreach (array_keys($generic) as $code) {
            for ($position = 1; isset($slots[$position]); $position++) {
                continue;
            }
            $slots[$position] = (string)$code;
        }

        ksort($slots);
        return $slots;
    }

    /**
     * Compone la referencia con la del producto y los valores. Si no cabe, recorta primero
     * los valores y después la referencia del producto.
     *
     * @param AtributoValor[] $values
     */
    protected function buildReference(array $values): string
    {
        $base = str_replace(['<', '>', '"', "'"], '', Tools::fixHtml((string)$this->product->referencia));
        $parts = [];
        foreach ($values as $value) {
            $slug = strtoupper(Tools::slug(Tools::fixHtml($value->valor)));
            $parts[] = $slug === '' ? (string)$value->id : $slug;
        }

        $reference = $base . '-' . implode('-', $parts);
        if (mb_strlen($reference) <= static::MAX_REFERENCE_LENGTH) {
            return $reference;
        }

        $suffix = '';
        foreach ($parts as $part) {
            $suffix .= '-' . trim(substr($part, 0, 5), '-');
        }
        return mb_substr($base, 0, static::MAX_REFERENCE_LENGTH - strlen($suffix)) . $suffix;
    }

    /**
     * @return Variante[] variantes listas para guardar; vacío si hay algún error
     */
    protected function buildVariants(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach ((array)($row['values'] ?? []) as $id) {
                $ids[] = (int)$id;
            }
        }
        if (empty($ids)) {
            Tools::log()->warning('no-selected-item');
            return [];
        }
        if (false === $this->loadValues($ids)) {
            return [];
        }

        $existing = $this->existingVariants();
        $main = $this->getReusableVariant();
        $slotsCache = [];
        $variants = [];
        foreach ($rows as $row) {
            // un solo valor por atributo
            $byAttribute = [];
            foreach (array_unique(array_map('intval', (array)($row['values'] ?? []))) as $id) {
                $code = $this->values[$id]->codatributo;
                if (isset($byAttribute[$code])) {
                    Tools::log()->warning('invalid-request');
                    return [];
                }
                $byAttribute[$code] = $id;
            }

            $key = $this->combinationKey($byAttribute);
            if ($key === '' || isset($existing[$key])) {
                continue;
            }

            $codes = array_keys($byAttribute);
            sort($codes);
            $cacheKey = implode('|', $codes);
            $slotsCache[$cacheKey] = $slotsCache[$cacheKey] ?? $this->assignSlots($codes);
            if (empty($slotsCache[$cacheKey])) {
                return [];
            }

            $reference = trim((string)($row['reference'] ?? ''));
            if ($main && Tools::noHtml($reference) === $main->referencia) {
                $variant = $main;
                $main = null;
            } else {
                $variant = new Variante();
                $variant->idproducto = $this->product->idproducto;
                $variant->referencia = $reference;
            }

            foreach ($slotsCache[$cacheKey] as $position => $code) {
                $variant->{'idatributovalor' . $position} = $byAttribute[$code];
            }

            $existing[$key] = $variant;
            $variants[] = $variant;
        }

        if (empty($variants)) {
            Tools::log()->warning('record-already-exists');
        }
        return $variants;
    }

    /**
     * Identifica una combinación por sus valores, sin importar en qué selector está cada uno.
     *
     * @param int[] $ids
     */
    protected function combinationKey(array $ids): string
    {
        sort($ids);
        return implode('-', $ids);
    }

    /**
     * @param array $combinations lista de AtributoValor[]
     */
    protected function describe(array $combinations): array
    {
        $existing = $this->existingVariants();
        $main = $this->getReusableVariant();
        $rows = [];
        $references = [];
        foreach ($combinations as $combination) {
            $ids = array_map(fn($value) => (int)$value->id, $combination);
            $variant = $existing[$this->combinationKey($ids)] ?? null;
            $reference = $variant ? $variant->referencia : $this->buildReference($combination);

            // la primera combinación nueva aprovecha la variante principal sin usar
            if (null === $variant && $main) {
                $reference = $main->referencia;
                $main = null;
            } elseif (null === $variant) {
                $references[count($rows)] = $reference;
            }

            $rows[] = [
                'description' => implode(' / ', array_map(fn($value) => Tools::fixHtml($value->valor), $combination)),
                'exists' => null !== $variant,
                'reference' => Tools::fixHtml($reference),
                'values' => $ids
            ];
        }

        foreach ($this->uniqueReferences($references) as $num => $reference) {
            $rows[$num]['reference'] = $reference;
        }

        return $rows;
    }

    /**
     * @return Variante[] variantes del producto con atributos, por combinación
     */
    protected function existingVariants(): array
    {
        $result = [];
        foreach ($this->product->getVariants() as $variant) {
            $key = $this->combinationKey($this->variantValues($variant));
            if ($key !== '') {
                $result[$key] = $variant;
            }
        }

        return $result;
    }

    /**
     * Devuelve la variante principal si no tiene atributos, stock ni documentos: es la que se crea
     * con el producto y todavía no representa nada.
     */
    protected function getReusableVariant(): ?Variante
    {
        $main = $this->getMainVariant();
        if (null === $main || $this->variantValues($main) || $main->stockfis != 0 || $main->isInDocuments()) {
            return null;
        }

        return $main;
    }

    /**
     * Carga los valores y sus atributos.
     *
     * @param int[] $ids
     */
    protected function loadValues(array $ids): bool
    {
        $this->attributes = [];
        $this->values = [];

        $ids = array_values(array_unique(array_map('intval', $ids)));
        $codes = [];
        foreach (AtributoValor::all([Where::in('id', $ids)], ['orden' => 'ASC', 'id' => 'ASC'], 0, 0) as $value) {
            $this->values[$value->id] = $value;
            $codes[$value->codatributo] = (string)$value->codatributo;
        }

        if (count($this->values) !== count($ids)) {
            Tools::log()->warning('record-not-found');
            return false;
        }

        $where = [Where::in('codatributo', array_values($codes))];
        foreach (Atributo::all($where, ['nombre' => 'ASC'], 0, 0) as $attribute) {
            $this->attributes[$attribute->codatributo] = $attribute;
        }

        return true;
    }

    /**
     * Añade un número a las referencias repetidas o que ya usa otra variante.
     *
     * @param string[] $references
     *
     * @return string[]
     */
    protected function uniqueReferences(array $references): array
    {
        if (empty($references)) {
            return [];
        }

        // comparamos en minúsculas porque MySQL no las distingue de las mayúsculas
        $used = [];
        $where = [Where::in('referencia', array_values(array_unique($references)))];
        foreach (Variante::all($where, [], 0, 0) as $variant) {
            $used[mb_strtolower($variant->referencia)] = true;
        }

        foreach ($references as $num => $reference) {
            $unique = $reference;
            for ($count = 2; isset($used[mb_strtolower($unique)]); $count++) {
                $suffix = '-' . $count;
                $unique = mb_substr($reference, 0, static::MAX_REFERENCE_LENGTH - strlen($suffix)) . $suffix;
                if (Variante::count([Where::eq('referencia', $unique)]) > 0) {
                    $used[mb_strtolower($unique)] = true;
                }
            }

            $used[mb_strtolower($unique)] = true;
            $references[$num] = $unique;
        }

        return $references;
    }

    /**
     * @return int[] ids de los valores de atributo de la variante
     */
    protected function variantValues(Variante $variant): array
    {
        $ids = [];
        for ($position = 1; $position <= static::MAX_ATTRIBUTES; $position++) {
            $id = (int)$variant->{'idatributovalor' . $position};
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
