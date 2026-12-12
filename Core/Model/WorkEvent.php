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

namespace FacturaScripts\Core\Model;

use FacturaScripts\Core\Session;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;
use FacturaScripts\Core\Tools;

class WorkEvent extends ModelClass
{
    use ModelTrait;

    /** @var int Número de veces que se ha empezado a procesar el evento. */
    public $attempts;

    /** @var string Fecha y hora de creación del evento de trabajo. */
    public $creation_date;

    /** @var bool Indica si el evento ha terminado de procesarse. */
    public $done;

    /** @var string Fecha y hora en la que finalizó el evento. */
    public $done_date;

    /** @var float Tiempo total de ejecución del evento, en segundos. */
    public $execution_time;

    /** @var int Identificador único del evento de trabajo. */
    public $id;

    /** @var string Nombre identificativo del evento. */
    public $name;

    /** @var string Nombre del usuario que creó el evento. */
    public $nick;

    /** @var string Parámetros del evento codificados en JSON o referenciados desde un archivo. */
    protected $params;

    /** @var string Valor asociado al evento de trabajo. */
    public $value;

    /** @var int Número de workers ejecutados para procesar el evento. */
    public $workers;

    /** @var string Lista de nombres de los workers que procesaron el evento. */
    public $worker_list;

    public function clear(): void
    {
        parent::clear();
        $this->attempts = 0;
        $this->creation_date = Tools::dateTime();
        $this->done = false;
        $this->nick = Session::user()->nick;
        $this->workers = 0;
        $this->worker_list = '';
    }

    public function getHash(): string
    {
        return md5($this->name . $this->value . json_encode($this->params()));
    }

    public function param(string $key, $default = null)
    {
        $params = $this->params();
        return $params[$key] ?? $default;
    }

    public function params(): array
    {
        // si los parámetros están guardados en un archivo, los leemos sin sustituir la referencia,
        // para que al volver a guardar el evento se mantenga el mismo archivo
        if (strpos($this->params, 'file:') === 0) {
            $filePath = substr($this->params, 5);
            if (false === file_exists($filePath)) {
                Tools::log()->error('Error reading params from file');
                return [];
            }

            $json = file_get_contents($filePath);
            return empty($json) ? [] : json_decode($json, true);
        }

        return empty($this->params) ? [] : json_decode($this->params, true);
    }

    public function save(): bool
    {
        // si los parámetros son muy grandes, los guardamos en un archivo
        if (strlen($this->params) > 5000 && !$this->saveParamsToFile()) {
            Tools::log()->error('Error saving params on file');
            return false;
        }

        return parent::save();
    }

    public function setParams(array $params): void
    {
        $this->params = json_encode($params);
    }

    public static function tableName(): string
    {
        return 'work_events';
    }

    public function test(): bool
    {
        $this->name = Tools::noHtml($this->name);
        $this->value = Tools::noHtml($this->value);
        $this->worker_list = Tools::noHtml($this->worker_list);

        // si los parámetros no son un string, devolvemos false
        if (!is_string($this->params)) {
            return false;
        }

        return parent::test();
    }

    public function url(string $type = 'auto', string $list = 'ListLogMessage?activetab=List'): string
    {
        return parent::url($type, $list);
    }

    protected function onDelete(): void
    {
        // si existe un archivo con los parámetros, lo eliminamos una vez eliminado el registro
        $filePath = $this->paramsFilePath();
        if ($filePath && file_exists($filePath)) {
            unlink($filePath);
        }

        parent::onDelete();
    }

    /**
     * Devuelve la ruta del archivo de parámetros del evento, solo si está en MyFiles/Tmp.
     */
    private function paramsFilePath(): string
    {
        if (strpos((string)$this->params, 'file:') !== 0) {
            return '';
        }

        $filePath = substr($this->params, 5);
        $folder = realpath(Tools::folder('MyFiles', 'Tmp'));
        return $folder && realpath(dirname($filePath)) === $folder ? $filePath : '';
    }

    private function saveParamsToFile(): bool
    {
        // un evento nuevo aún no tiene id, así que usamos un nombre único para no pisar el archivo de otro evento
        $name = empty($this->id) ?
            'work-event-' . date('YmdHis') . '-' . Tools::randomString(12) . '-params.json' :
            'work-event-' . $this->id . '-params.json';
        $filePath = Tools::folder('MyFiles', 'Tmp', $name);
        if (file_put_contents($filePath, $this->params) === false) {
            return false;
        }

        $this->params = 'file:' . $filePath;
        return true;
    }
}
