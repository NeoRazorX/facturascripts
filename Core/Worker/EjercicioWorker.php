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

namespace FacturaScripts\Core\Worker;

use FacturaScripts\Core\Model\WorkEvent;
use FacturaScripts\Core\Template\WorkerClass;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Lib\Accounting\AccountingPlanCopy;
use FacturaScripts\Dinamic\Lib\Accounting\InvoiceToAccounting;
use FacturaScripts\Dinamic\Model\Cuenta;
use FacturaScripts\Dinamic\Model\Ejercicio;
use FacturaScripts\Dinamic\Model\FacturaCliente;
use FacturaScripts\Dinamic\Model\FacturaProveedor;

/**
 * Cuando se crea un ejercicio automáticamente, copia el plan contable del ejercicio anterior
 * y genera los asientos de las facturas que se guardaron antes de que hubiera plan.
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
class EjercicioWorker extends WorkerClass
{
    public function run(WorkEvent $event): bool
    {
        $exercise = new Ejercicio();
        if (false === $exercise->load($event->value) || false === $exercise->isOpened()) {
            return $this->done();
        }

        // si ya tiene cuentas no copiamos nada, pero sí revisamos las facturas: puede ser
        // un reintento de un evento que se interrumpió después de copiar el plan
        if (false === $this->hasAccounts($exercise) && false === $this->copyPlan($exercise)) {
            return $this->done();
        }

        $this->generatePendingEntries($exercise);

        return $this->done();
    }

    protected function copyPlan(Ejercicio $exercise): bool
    {
        // si el anterior está cerrado no copiamos: al cerrarlo ya se eligió si copiar o no el plan
        $previous = $this->getPreviousExercise($exercise);
        if (false === $previous->exists() || false === $previous->isOpened() || false === $this->hasAccounts($previous)) {
            return false;
        }

        // evitamos lanzar varios eventos por cada cuenta y subcuenta
        $this->preventNewEvents(['Model.Cuenta.*', 'Model.Subcuenta.*']);
        try {
            $copied = (new AccountingPlanCopy())->copy($previous, $exercise);
        } finally {
            $this->preventNewEvents([]);
        }

        if (false === $copied) {
            Tools::log('work-queue')->error('record-save-error', [
                'codejercicio' => $exercise->codejercicio,
                'model-class' => 'Ejercicio',
                'model-code' => $exercise->codejercicio,
            ]);
        }

        return $copied;
    }

    protected function generatePendingEntries(Ejercicio $exercise): void
    {
        $where = [
            Where::eq('codejercicio', $exercise->codejercicio),
            Where::isNull('idasiento'),
            Where::notEq('total', 0),
        ];
        foreach ([new FacturaCliente(), new FacturaProveedor()] as $model) {
            foreach ($model->all($where, ['fecha' => 'ASC', 'idfactura' => 'ASC'], 0, 0) as $invoice) {
                $generator = new InvoiceToAccounting();
                $generator->generate($invoice);
                if (false === empty($invoice->idasiento)) {
                    $invoice->save();
                }
            }
        }
    }

    /** Devuelve el ejercicio de la misma empresa que incluye el día anterior al inicio del indicado. */
    protected function getPreviousExercise(Ejercicio $exercise): Ejercicio
    {
        $date = Tools::date($exercise->fechainicio . ' -1 day');

        $previous = new Ejercicio();
        $previous->loadWhere([
            Where::eq('idempresa', $exercise->idempresa),
            Where::lte('fechainicio', $date),
            Where::gte('fechafin', $date),
        ]);

        return $previous;
    }

    private function hasAccounts(Ejercicio $exercise): bool
    {
        return Cuenta::count([Where::eq('codejercicio', $exercise->codejercicio)]) > 0;
    }
}
