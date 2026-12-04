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

namespace FacturaScripts\Core\Lib\ExtendedController;

use FacturaScripts\Core\KernelException;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;

/**
 * Comprueba si el usuario activo es propietario de un registro, según la
 * restricción onlyOwnerData y las columnas de propiedad (codagente / nick)
 * del modelo. El host debe disponer de $this->user y $this->permissions.
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
trait OwnerDataTrait
{
    /**
     * Interrumpe la petición con acceso denegado si el usuario activo no puede
     * acceder al registro. A diferencia de cambiar la plantilla, ninguna acción
     * posterior (exportar, json, etc.) llega a ejecutarse.
     *
     * @param ModelClass $model
     *
     * @throws KernelException
     */
    protected function assertOwnerData($model): void
    {
        if (false === $this->checkOwnerData($model)) {
            throw new KernelException('AccessDenied', Tools::trans('access-denied'));
        }
    }

    /**
     * Returns true if the active user has permission to view the information
     * of the active record in the informed model.
     *
     * @param ModelClass $model
     *
     * @return bool
     */
    protected function checkOwnerData($model): bool
    {
        if (false === $this->permissions->onlyOwnerData || empty($model->id())) {
            return true;
        }

        // si el modelo no tiene ninguna columna de propiedad, permitimos
        if (false === $model->hasColumn('codagente') && false === $model->hasColumn('nick')) {
            return true;
        }

        // criterios de propiedad que el usuario puede cumplir en este modelo
        $checkAgente = $model->hasColumn('codagente') && false === empty($this->user->codagente);
        $checkNick = $model->hasColumn('nick');

        // permitimos si coincide el agente o el nick
        if ($checkAgente && $model->codagente === $this->user->codagente) {
            return true;
        }
        if ($checkNick && $model->nick === $this->user->nick) {
            return true;
        }

        return false;
    }

    /**
     * Returns the where filter to apply to obtain the data created by the active user.
     *
     * @param ModelClass $model
     *
     * @return Where[]
     */
    protected function getOwnerFilter($model): array
    {
        // criterios de propiedad que el usuario puede cumplir en este modelo
        $owner = [];

        // si el modelo y el usuario tienen agente, filtramos por agente
        if ($model->hasColumn('codagente') && false === empty($this->user->codagente)) {
            $owner[] = Where::eq('codagente', $this->user->codagente);
        }

        // si el modelo tiene nick, añadimos el nick (con OR si ya filtramos por agente)
        if ($model->hasColumn('nick')) {
            $owner[] = empty($owner)
                ? Where::eq('nick', $this->user->nick)
                : Where::orEq('nick', $this->user->nick);
        }

        // si el modelo tiene criterio de propiedad pero el usuario no puede cumplir
        // ninguno (tiene codagente pero el usuario no tiene agente, y no hay nick),
        // no posee nada: filtro imposible para no devolver filas
        if (empty($owner) && $model->hasColumn('codagente')) {
            return [Where::isNull($model->primaryColumn())];
        }

        // agrupamos los criterios entre paréntesis para que el OR no se mezcle con
        // los filtros (AND) que se añaden después:
        // result: (`codagente` = 'agent' OR `nick` = 'username') AND [... user filters]
        return empty($owner) ? [] : [Where::sub($owner)];
    }
}
