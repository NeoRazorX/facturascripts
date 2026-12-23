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

namespace FacturaScripts\Core\Lib\Accounting;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Model\Ejercicio;
use FacturaScripts\Dinamic\Model\Cuenta;
use FacturaScripts\Dinamic\Model\Subcuenta;

/**
 * Copia el plan contable (cuentas y subcuentas) de un ejercicio a otro. Las cuentas
 * y subcuentas que ya existen en el ejercicio de destino se respetan.
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
class AccountingPlanCopy
{
    /**
     * Copia el plan contable dentro de una transacción: si algo falla, se revierte todo.
     * Si ya hay una transacción abierta, es quien la abrió el que debe revertirla.
     */
    public function copy(Ejercicio $source, Ejercicio $target): bool
    {
        // forzamos la comprobación de las tablas antes de abrir la transacción
        new Cuenta();
        new Subcuenta();

        $dataBase = new DataBase();
        $newTransaction = false === $dataBase->inTransaction() && $dataBase->beginTransaction();

        try {
            $done = $this->copyLength($source, $target)
                && $this->copyAccounts($source, $target)
                && $this->copySubaccounts($source, $target);
            if ($done && $newTransaction) {
                $done = $dataBase->commit();
            }
        } finally {
            if ($newTransaction && $dataBase->inTransaction()) {
                $dataBase->rollback();
            }
        }

        return $done;
    }

    protected function copyAccounts(Ejercicio $source, Ejercicio $target): bool
    {
        $creation = new AccountingCreation();
        $accounts = Cuenta::allWhereEq('codejercicio', $source->codejercicio, ['codcuenta' => 'ASC']);
        foreach ($accounts as $account) {
            if (false === $creation->copyAccountToExercise($account, $target->codejercicio)->exists()) {
                return false;
            }
        }

        return true;
    }

    protected function copyLength(Ejercicio $source, Ejercicio $target): bool
    {
        if ((int)$target->longsubcuenta === (int)$source->longsubcuenta) {
            return true;
        }

        $target->longsubcuenta = $source->longsubcuenta;
        return $target->save();
    }

    protected function copySubaccounts(Ejercicio $source, Ejercicio $target): bool
    {
        $creation = new AccountingCreation();
        $subaccounts = Subcuenta::allWhereEq('codejercicio', $source->codejercicio, ['codsubcuenta' => 'ASC']);
        foreach ($subaccounts as $subaccount) {
            if (false === $creation->copySubAccountToExercise($subaccount, $target->codejercicio)->exists()) {
                return false;
            }
        }

        return true;
    }
}
