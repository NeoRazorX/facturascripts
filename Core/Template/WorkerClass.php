<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2023-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Template;

use FacturaScripts\Core\Model\WorkEvent;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Core\WorkQueue;

/**
 * Clase base de los workers de la cola de trabajos (WorkQueue).
 */
abstract class WorkerClass
{
    /** @var int Número de eventos pendientes que se leen en cada bloque al agruparlos. */
    const MERGE_BLOCK_SIZE = 500;

    /**
     * Procesa el evento. Devuelve false para que no se ejecuten los siguientes workers del evento.
     *
     * @param WorkEvent $event evento que se está procesando.
     *
     * @return bool
     */
    abstract public function run(WorkEvent $event): bool;

    /**
     * Termina el trabajo: vuelve a permitir todos los eventos y deja continuar al siguiente worker.
     *
     * @return bool
     */
    protected function done(): bool
    {
        $this->preventNewEvents([]);

        return true;
    }

    /**
     * Devuelve el valor que identifica el registro del evento: el del primer parámetro que no sea nulo.
     *
     * @param WorkEvent $event
     * @param string[] $paramNames
     *
     * @return string|null
     */
    private function eventKey(WorkEvent $event, array $paramNames): ?string
    {
        foreach ($paramNames as $paramName) {
            $value = $event->param($paramName);
            if (null !== $value) {
                return (string)$value;
            }
        }

        return null;
    }

    /**
     * Devuelve los nombres de evento que solo escucha este worker.
     *
     * Si otro worker (de un plugin, por ejemplo) escucha también el evento, no se puede marcar como
     * realizado sin ejecutarlo, así que se excluye.
     *
     * @param string[] $eventNames
     *
     * @return string[]
     */
    private function exclusiveEventNames(array $eventNames): array
    {
        $names = [];
        foreach ($eventNames as $eventName) {
            $exclusive = false;
            foreach (WorkQueue::getWorkersList() as $info) {
                if (false === WorkQueue::matchEvent($info['event'], $eventName)) {
                    continue;
                }

                if (ltrim($info['class'], '\\') !== static::class) {
                    $exclusive = false;
                    break;
                }

                $exclusive = true;
            }

            if ($exclusive) {
                $names[] = $eventName;
            }
        }

        return $names;
    }

    /**
     * Marca como realizados los eventos pendientes que el trabajo actual ya cubre.
     *
     * Sirve a los workers que recalculan un registro completo (los saldos de una subcuenta, los totales
     * de una cuenta...): si hay varios eventos pendientes del mismo registro, con procesar uno basta.
     * Solo se agrupan los eventos que escucha este worker y ningún otro, para no saltarse los workers
     * de los plugins. Hay que llamarlo antes de leer los datos que se van a recalcular: así el recálculo
     * incluye los cambios de todos los eventos agrupados.
     *
     * @param WorkEvent $event evento que se está procesando.
     * @param string[] $eventNames nombres de los eventos que se pueden agrupar.
     * @param string[] $paramNames parámetros que identifican el registro; se usa el primero que no sea nulo.
     *
     * @return int número de eventos marcados como realizados.
     */
    protected function mergePendingEvents(WorkEvent $event, array $eventNames, array $paramNames): int
    {
        $key = $this->eventKey($event, $paramNames);
        $names = $this->exclusiveEventNames($eventNames);
        if (null === $key || empty($names)) {
            return 0;
        }

        // filtramos antes en la base de datos los eventos cuyos parámetros contienen el valor buscado
        // (los parámetros guardados en archivo no coinciden y se procesarán de forma normal)
        $likes = [];
        foreach ($paramNames as $paramName) {
            $likes[] = Where::orLike('params', '"' . $paramName . '":' . $key);
            $likes[] = Where::orLike('params', '"' . $paramName . '":"' . $key . '"');
        }

        $count = 0;
        $lastId = 0;
        do {
            $where = [
                Where::eq('done', false),
                Where::in('name', $names),
                Where::gt('id', $lastId),
                Where::sub($likes),
            ];
            $pending = WorkEvent::all($where, ['id' => 'ASC'], 0, self::MERGE_BLOCK_SIZE);
            foreach ($pending as $item) {
                $lastId = $item->id;

                // comprobamos que el registro es exactamente el mismo
                if ($item->id == $event->id || $this->eventKey($item, $paramNames) !== $key) {
                    continue;
                }

                $item->done = true;
                $item->done_date = Tools::dateTime();
                $item->execution_time = 0.0;
                $item->workers = 1;
                $item->worker_list = substr(strrchr('\\' . static::class, '\\'), 1);
                if ($item->save()) {
                    $count++;
                }
            }
        } while (count($pending) === self::MERGE_BLOCK_SIZE);

        return $count;
    }

    /**
     * Impide que se generen los eventos indicados mientras se ejecuta el worker.
     *
     * @param string[] $eventNames
     */
    protected function preventNewEvents(array $eventNames): void
    {
        WorkQueue::preventNewEvents($eventNames);
    }

    /**
     * Termina el trabajo y detiene la ejecución del resto de workers del evento.
     *
     * @return bool
     */
    protected function stopPropagation(): bool
    {
        $this->preventNewEvents([]);

        return false;
    }
}
