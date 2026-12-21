<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2014-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use FacturaScripts\Core\Model\Base\ExerciseRelationTrait;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Core\WorkQueue;
use FacturaScripts\Dinamic\Model\AttachedFileRelation as DinAttachedFileRelation;
use FacturaScripts\Dinamic\Model\Diario as DinDiario;
use FacturaScripts\Dinamic\Model\Ejercicio as DinEjercicio;
use FacturaScripts\Dinamic\Model\Partida as DinPartida;
use FacturaScripts\Dinamic\Model\RegularizacionImpuesto as DinRegularizacionImpuesto;

/**
 * The accounting entry. It is related to an exercise and consists of games.
 *
 * @author Carlos García Gómez  <carlos@facturascripts.com>
 * @author Artex Trading sa     <jcuello@artextrading.com>
 */
class Asiento extends ModelClass
{
    use ModelTrait;
    use ExerciseRelationTrait;

    const OPERATION_GENERAL = null;
    const OPERATION_OPENING = 'A';
    const OPERATION_CLOSING = 'C';
    const OPERATION_REGULARIZATION = 'R';
    /** Evento que recalcula los saldos de las partidas de una subcuenta desde una fecha. */
    const RECALCULATE_EVENT = 'Model.Subcuenta.Recalculate';

    const RENUMBER_LIMIT = 1000;

    /** @var int Canal contable utilizado con fines estadísticos. */
    public $canal;

    /** @var string Concepto del asiento contable. */
    public $concepto;

    /** @var float Importe total del debe del asiento. */
    public $debe = 0.0;

    /** @var string Documento asociado al asiento contable. */
    public $documento;

    /** @var bool Indica si el asiento contable se puede editar. */
    public $editable;

    /** @var string Fecha del asiento contable. */
    public $fecha;

    /** @var float Importe total del haber del asiento. */
    public $haber = 0.0;

    /** @var int Identificador único del asiento contable. */
    public $idasiento;

    /** @var int Identificador del diario contable asociado. */
    public $iddiario;

    /** @var int Identificador de la empresa asociada. */
    public $idempresa;

    /** @var float|int Importe total del asiento contable. */
    public $importe;

    /** @var string Número del asiento contable, modificable durante la renumeración. */
    public $numero;

    /** @var string Tipo de operación especial del asiento: apertura, regularización o cierre. */
    public $operacion;

    /**
     * Accumulate the amounts of the detail in the document
     *
     * @param array $detail
     */
    public function accumulateAmounts(array &$detail)
    {
        $nf0 = Tools::settings('default', 'decimals', 2);
        $haber = isset($detail['haber']) ? (float)$detail['haber'] : 0.0;
        $this->importe += round($haber, $nf0);
    }

    public function clear(): void
    {
        parent::clear();
        $this->editable = true;
        $this->fecha = Tools::date();
        $this->idempresa = Tools::settings('default', 'idempresa');
        $this->importe = 0.0;
        $this->numero = '';
        $this->operacion = self::OPERATION_GENERAL;
    }

    public function delete(): bool
    {
        if (false === $this->editable()) {
            Tools::log()->warning('non-editable-accounting-entry');
            return false;
        }

        // las partidas y las relaciones con archivos adjuntos se eliminan en onDeleteBefore()
        if (false === parent::delete()) {
            return false;
        }

        // add audit log
        Tools::log(LogMessage::AUDIT_CHANNEL)->warning('deleted-model', [
            '%model%' => $this->modelClassName(),
            '%key%' => $this->id(),
            '%desc%' => $this->primaryDescription(),
            'model-class' => $this->modelClassName(),
            'model-code' => $this->id(),
            'model-data' => $this->toArray()
        ]);

        return true;
    }

    public function editable(): bool
    {
        $exercise = $this->getExercise();
        if (false === $exercise->isOpened()) {
            Tools::log()->warning('closed-exercise', ['%exerciseName%' => $exercise->nombre]);
            return false;
        }

        $reg = new DinRegularizacionImpuesto();
        $reg->idempresa = $this->idempresa;
        if ($reg->loadFechaInside($this->fecha) && $reg->bloquear) {
            Tools::log()->warning('accounting-within-regularization', [
                '%period%' => $reg->periodo,
                '%startDate%' => $reg->fechainicio,
                '%endDate%' => $reg->fechafin
            ]);
            return false;
        }

        return $this->editable || $this->getOriginal('editable');
    }

    /** @return DinAttachedFileRelation[] */
    public function getAttachedFiles(): array
    {
        // al eliminar una factura ya hay una transacción abierta, donde no se pueden crear tablas:
        // si la tabla todavía no existe, el asiento no tiene archivos adjuntos
        if (empty($this->idasiento) || !self::db()->tableExists(DinAttachedFileRelation::tableName())) {
            return [];
        }

        return DinAttachedFileRelation::all([
            Where::eq('model', $this->modelClassName()),
            Where::eq('modelid|modelcode', $this->id())
        ], ['id' => 'ASC'], 0, 0);
    }

    /**
     * @return DinPartida[]
     */
    public function getLines(): array
    {
        $partida = new DinPartida();
        $where = [Where::eq('idasiento', $this->idasiento)];
        return $partida->all($where, ['orden' => 'DESC', 'codsubcuenta' => 'ASC'], 0, 0);
    }

    /**
     * @return DinPartida
     */
    public function getNewLine(?Subcuenta $subcuenta = null): Partida
    {
        $partida = new DinPartida();
        $partida->concepto = $this->concepto;
        $partida->documento = $this->documento;
        $partida->idasiento = $this->id();

        if ($subcuenta) {
            $partida->setAccount($subcuenta);
        }

        return $partida;
    }

    /**
     * Initializes the total fields
     */
    public function initTotals()
    {
        $this->importe = 0.0;
    }

    public function install(): string
    {
        new DinDiario();
        new DinEjercicio();

        return parent::install();
    }

    /**
     * Returns TRUE if accounting entry is balanced.
     *
     * @return bool
     */
    public function isBalanced(): bool
    {
        $debe = 0.0;
        $haber = 0.0;
        foreach ($this->getLines() as $line) {
            $debe += $line->debe;
            $haber += $line->haber;
        }

        $nf0 = Tools::settings('default', 'decimals', 2);
        return Tools::floatCmp($debe, $haber, $nf0, true);
    }

    /**
     * Returns the following code for the reported field or the primary key of the model.
     *
     * @param string $field
     * @param array $where
     *
     * @return int
     */
    public function newCode(string $field = '', array $where = [])
    {
        if ($field !== $this->primaryColumn()) {
            $where[] = Where::eq('codejercicio', $this->codejercicio);
        }
        return parent::newCode($field, $where);
    }

    public static function primaryColumn(): string
    {
        return 'idasiento';
    }

    public function primaryDescriptionColumn(): string
    {
        return 'numero';
    }

    /**
     * Renumber the accounting entries of the given exercise.
     *
     * @param string $codejercicio
     *
     * @return bool
     */
    public function renumber(string $codejercicio): bool
    {
        $exercise = new DinEjercicio();
        if (false === $exercise->load($codejercicio)) {
            Tools::log()->error('exercise-not-found', ['%code%' => $codejercicio]);
            return false;
        } elseif (false === $exercise->isOpened()) {
            Tools::log()->warning('closed-exercise', ['%exerciseName%' => $exercise->nombre]);
            return false;
        }

        $offset = 0;
        $number = 1;
        $firstChange = null;
        $sql = 'SELECT idasiento,numero,fecha FROM ' . static::tableName()
            . ' WHERE codejercicio = ' . self::db()->var2str($exercise->codejercicio)
            . " ORDER BY fecha ASC, CASE WHEN operacion = 'A' THEN 1 ELSE 2 END ASC, idasiento ASC";

        $rows = self::db()->selectLimit($sql, self::RENUMBER_LIMIT, $offset);
        while (!empty($rows)) {
            // anotamos la fecha del primer asiento que cambia de número. Están ordenados por fecha
            $expected = $number;
            foreach ($rows as $row) {
                if (null === $firstChange && (int)$row['numero'] !== $expected) {
                    $firstChange = Tools::date($row['fecha']);
                }
                ++$expected;
            }

            if (false === $this->renumberAccEntries($rows, $number)) {
                Tools::log()->warning('renumber-accounting-error', ['%exerciseCode%' => $codejercicio]);
                return false;
            }

            $offset += self::RENUMBER_LIMIT;
            $rows = self::db()->selectLimit($sql, self::RENUMBER_LIMIT, $offset);
        }

        // el saldo de las partidas depende del número de asiento: lo recalculamos en las subcuentas
        // con partidas desde la fecha del primer asiento que ha cambiado de número
        if (null !== $firstChange) {
            $sqlSub = 'SELECT DISTINCT p.idsubcuenta FROM ' . DinPartida::tableName() . ' p'
                . ' INNER JOIN ' . static::tableName() . ' a ON p.idasiento = a.idasiento'
                . ' WHERE a.codejercicio = ' . self::db()->var2str($exercise->codejercicio)
                . ' AND a.fecha >= ' . self::db()->var2str($firstChange);
            $this->sendRecalculateEvents(array_column(self::db()->select($sqlSub), 'idsubcuenta'), $firstChange);
        }

        return true;
    }

    public function save(): bool
    {
        if (empty($this->codejercicio)) {
            $this->setDate($this->fecha);
        }

        if (false === $this->editable()) {
            Tools::log()->warning('non-editable-accounting-entry');
            return false;
        }

        if (false === parent::save()) {
            return false;
        }

        // add audit log
        Tools::log(LogMessage::AUDIT_CHANNEL)->info('updated-model', [
            '%model%' => $this->modelClassName(),
            '%key%' => $this->id(),
            '%desc%' => $this->primaryDescription(),
            'model-class' => $this->modelClassName(),
            'model-code' => $this->id(),
            'model-data' => $this->toArray()
        ]);

        return true;
    }

    public function setDate(string $date): bool
    {
        $exercise = new DinEjercicio();
        $exercise->idempresa = $this->idempresa;
        if (false === $exercise->loadFromDate($date)) {
            return false;
        }

        $this->codejercicio = $exercise->codejercicio;
        $this->fecha = $date;

        return true;
    }

    public static function tableName(): string
    {
        return 'asientos';
    }

    public function test(): bool
    {
        $this->concepto = Tools::noHtml($this->concepto);
        $this->documento = Tools::noHtml($this->documento);

        if (strlen($this->concepto ?? '') < 1) {
            Tools::log()->warning('field-required', ['%field%' => 'concepto']);
            return false;
        }

        if (empty($this->canal)) {
            $this->canal = null;
        }

        return parent::test();
    }

    protected function onChange(string $field): bool
    {
        switch ($field) {
            case 'codejercicio':
                Tools::log()->warning('cant-change-accounting-entry-exercise');
                return false;

            case 'fecha':
                $this->setDate($this->fecha);
                if ($this->codejercicio != $this->getOriginal('codejercicio')) {
                    Tools::log()->warning('cant-change-accounting-entry-exercise');
                    return false;
                }
                return true;
        }

        return parent::onChange($field);
    }

    protected function onDeleteBefore(): bool
    {
        // forzamos la eliminación de las partidas para actualizar las subcuentas. Lo hacemos aquí,
        // y no en delete(), para que se ejecuten antes las extensiones deleteBefore
        foreach ($this->getLines() as $line) {
            $line->delete();
        }

        // eliminamos las relaciones con archivos adjuntos para que no queden huérfanas.
        // Los archivos se conservan en la biblioteca
        foreach ($this->getAttachedFiles() as $relation) {
            if (false === $relation->delete()) {
                return false;
            }
        }

        return parent::onDeleteBefore();
    }

    protected function onUpdate(): void
    {
        // el saldo de las partidas depende de la fecha y el número del asiento: si cambian,
        // lo recalculamos en sus subcuentas desde la fecha más antigua de las dos
        if ($this->isDirty('fecha') || $this->isDirty('numero')) {
            $oldDate = $this->getOriginal('fecha');
            $date = $oldDate && strtotime($oldDate) < strtotime($this->fecha) ? Tools::date($oldDate) : $this->fecha;

            $ids = [];
            foreach ($this->getLines() as $line) {
                $ids[$line->idsubcuenta] = $line->idsubcuenta;
            }
            $this->sendRecalculateEvents($ids, $date);
        }

        parent::onUpdate();
    }

    /**
     * Update accounting entry numbers.
     *
     * @param array $entries
     * @param int $number
     *
     * @return bool
     */
    protected function renumberAccEntries(array &$entries, int &$number): bool
    {
        $sql = '';
        foreach ($entries as $row) {
            if (self::db()->var2str($row['numero']) !== self::db()->var2str($number)) {
                $sql .= 'UPDATE ' . static::tableName()
                    . ' SET numero = ' . self::db()->var2str($number)
                    . ' WHERE idasiento = ' . self::db()->var2str($row['idasiento']) . ';';
            }
            ++$number;
        }
        return empty($sql) || self::db()->exec($sql);
    }

    protected function saveInsert(): bool
    {
        $this->numero = $this->newCode('numero');

        return parent::saveInsert();
    }

    /**
     * Envía a la cola de trabajos el recálculo de los saldos de las partidas de las subcuentas indicadas,
     * desde la fecha indicada.
     */
    protected function sendRecalculateEvents(array $idsubcuentas, string $date): void
    {
        foreach ($idsubcuentas as $idsubcuenta) {
            if (empty($idsubcuenta)) {
                continue;
            }

            WorkQueue::send(self::RECALCULATE_EVENT, (string)$idsubcuenta, [
                'fecha' => $date,
                'idsubcuenta' => (int)$idsubcuenta
            ]);
        }
    }
}
