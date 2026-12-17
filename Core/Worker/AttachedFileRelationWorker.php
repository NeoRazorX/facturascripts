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
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\AttachedFileRelation;

/**
 * Elimina las relaciones con archivos adjuntos de un registro eliminado, para que no queden huérfanas.
 * Los archivos se conservan en la biblioteca.
 *
 * @author Carlos Garcia Gomez <carlos@facturascripts.com>
 */
class AttachedFileRelationWorker extends WorkerClass
{
    public function run(WorkEvent $event): bool
    {
        // el evento debe ser Model.NombreModelo.Delete
        $parts = explode('.', $event->name);
        if (count($parts) !== 3 || $parts[0] !== 'Model' || $parts[2] !== 'Delete' || empty($event->value)) {
            return $this->done();
        }

        $where = [Where::eq('model', $parts[1])];
        $where[] = is_numeric($event->value) ?
            Where::eq('modelid|modelcode', $event->value) :
            Where::eq('modelcode', $event->value);

        $deleted = strtotime($event->creation_date);
        foreach (AttachedFileRelation::all($where, [], 0, 0) as $relation) {
            // si la relación es posterior a la eliminación, pertenece a un registro nuevo
            // que reutiliza el mismo código: la conservamos
            if ($relation->creationdate && strtotime($relation->creationdate) > $deleted) {
                continue;
            }

            $relation->delete();
        }

        return $this->done();
    }
}
