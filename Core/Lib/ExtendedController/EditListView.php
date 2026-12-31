<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2017-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Lib\AssetManager;
use FacturaScripts\Dinamic\Lib\ExportManager;
use FacturaScripts\Dinamic\Lib\Widget\RowButton;

/**
 * Vista que permite editar varios registros de un mismo modelo a la vez, cada
 * uno en su propio formulario, más una fila vacía para añadir uno nuevo. Se usa
 * en las pestañas de los PanelController para los datos dependientes del
 * registro principal, como direcciones o líneas relacionadas. Con setInLine()
 * se cambia a la plantilla compacta de edición en una sola línea.
 *
 * @author Carlos García Gómez           <carlos@facturascripts.com>
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 */
class EditListView extends BaseView
{
    const DEFAULT_TEMPLATE = 'Master/EditListView.html.twig';
    const INLINE_TEMPLATE = 'Master/EditListViewInLine.html.twig';

    /**
     * Indicates if the view has been selected by the user.
     *
     * @var bool
     */
    public $selected;

    /** @var RowButton[] */
    protected $topButtons = [];

    /**
     * Añade un botón general de la pestaña, que se muestra una sola vez junto al de añadir.
     * Los de addButton() se repiten en cada registro. Solo admite los tipos js y link, y no se
     * muestra en el modo de una línea.
     *
     * @param array $btnArray
     *
     * @return EditListView
     */
    public function addTopButton(array $btnArray): EditListView
    {
        $this->topButtons[] = new RowButton($btnArray);

        return $this;
    }

    /**
     * Method to export the view data.
     *
     * @param ExportManager $exportManager
     * @param mixed $codes
     *
     * @return bool
     */
    public function export(&$exportManager, $codes): bool
    {
        if ($this->count <= 0) {
            return true;
        }

        // siempre desde el primer registro, no desde la página actual
        return $exportManager->addListModelPage(
            $this->model, $this->where, $this->order, 0, $this->getColumns(), $this->title
        );
    }

    /**
     * @return RowButton[]
     */
    public function getTopButtons(): array
    {
        return $this->topButtons;
    }

    /**
     * Load the data in the cursor property, according to the where filter specified.
     * Adds an empty row/model at the end of the loaded data.
     *
     * @param string $code
     * @param DataBaseWhere[] $where
     * @param array $order
     * @param int $offset
     * @param int $limit Si es negativo se usa el límite de los ajustes; 0 significa sin límite.
     */
    public function loadData($code = '', $where = [], $order = [], $offset = -1, $limit = -1)
    {
        if ($limit < 0) {
            $limit = (int)Tools::settings('default', 'item_limit', 50);
        }

        $this->offset = $offset < 0 ? $this->offset : $offset;
        $this->order = empty($order) ? $this->order : $order;

        $finalWhere = empty($where) ? $this->where : $where;
        $this->count = is_null($this->model) ? 0 : $this->model->count($finalWhere);

        if ($this->count > 0) {
            $this->cursor = $this->model->all($finalWhere, $this->order, $this->offset, $limit);
        }

        $this->where = $finalWhere;
        if ($this->model !== null) {
            foreach (DataBaseWhere::getFieldsFilter($this->where) as $field => $value) {
                $this->model->{$field} = $value;
            }
        }
    }

    /**
     * Process form data needed.
     *
     * @param Request $request
     * @param string $case
     */
    public function processFormData($request, $case)
    {
        switch ($case) {
            case 'edit':
                foreach ($this->getColumns() as $group) {
                    $group->processFormData($this->model, $request);
                }
                $this->selected = $request->request->get('code');
                break;

            case 'load':
                $this->offset = (int)$request->request->get('offset', 0);
                break;
        }
    }

    /**
     * Sets edit mode to single line.
     *
     * @param bool $value
     * @return EditListView
     */
    public function setInLine(bool $value): EditListView
    {
        $this->template = $value ? static::INLINE_TEMPLATE : static::DEFAULT_TEMPLATE;

        return $this;
    }

    /**
     * Adds assets to the asset manager.
     */
    protected function assets(): void
    {
        $route = Tools::config('route');
        AssetManager::addJs($route . '/Dinamic/Assets/JS/EditListView.js');
    }
}
