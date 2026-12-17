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

namespace FacturaScripts\Core\Controller;

use FacturaScripts\Core\Lib\ExtendedController\BaseView;
use FacturaScripts\Core\Lib\ExtendedController\EditController;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\GrupoClientes;

/**
 * Controlador para editar un único elemento del modelo Tarifa
 *
 * @author Carlos García Gómez           <carlos@facturascripts.com>
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 * @author jhonsmall                     <juancarloschico0@gmail.com>
 */
class EditTarifa extends EditController
{
    public function getModelClassName(): string
    {
        return 'Tarifa';
    }

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'sales';
        $data['title'] = 'rate';
        $data['icon'] = 'fa-solid fa-percentage';
        return $data;
    }

    /**
     *
     * @param string $viewName
     */
    protected function createCustomerGroupView(string $viewName = 'ListGrupoClientes'): void
    {
        $this->addListView($viewName, 'GrupoClientes', 'customer-group', 'fa-solid fa-users-cog')
            ->addSearchFields(['nombre', 'codgrupo'])
            ->addOrderBy(['codgrupo'], 'code')
            ->addOrderBy(['nombre'], 'name', 1)
            ->disableColumn('rate')
            ->setSettings('btnDelete', false)
            ->setSettings('btnNew', false);

        // add custom buttons
        $this->tab($viewName)->addButton([
            'action' => 'setgrouprate',
            'color' => 'success',
            'icon' => 'fa-solid fa-folder-plus',
            'label' => 'add',
            'type' => 'modal'
        ]);
    }

    protected function createCustomerView(string $viewName = 'ListCliente'): void
    {
        $this->addListView($viewName, 'Cliente', 'customers', 'fa-solid fa-users')
            ->addSearchFields(['cifnif', 'codcliente', 'email', 'nombre', 'observaciones', 'razonsocial', 'telefono1', 'telefono2'])
            ->addOrderBy(['codcliente'], 'code')
            ->addOrderBy(['nombre'], 'name', 1)
            ->addOrderBy(['fechaalta', 'codcliente'], 'date')
            ->setSettings('btnDelete', false)
            ->setSettings('btnNew', false);

        $this->tab($viewName)->addButton([
            'action' => 'setcustomerrate',
            'color' => 'success',
            'icon' => 'fa-solid fa-folder-plus',
            'label' => 'add',
            'type' => 'modal'
        ]);
    }

    protected function createProductView(string $viewName = 'ListTarifaProducto'): void
    {
        $this->addListView($viewName, 'Join\TarifaProducto', 'products', 'fa-solid fa-cubes')
            ->addOrderBy(['coste'], 'cost-price')
            ->addOrderBy(['descripcion'], 'description')
            ->addOrderBy(['precio'], 'price')
            ->addOrderBy(['referencia'], 'reference', 1)
            ->addSearchFields(['variantes.referencia', 'descripcion'])
            ->setSettings('btnDelete', false)
            ->setSettings('btnNew', false)
            ->setSettings('checkBoxes', false);
    }

    /**
     * Creates tabs or views.
     */
    protected function createViews()
    {
        parent::createViews();

        $this->setTabsPosition('bottom');

        $this->createProductView();
        $this->createCustomerGroupView();
        $this->createCustomerView();
    }

    /**
     * @param string $viewName
     * @param BaseView $view
     */
    protected function loadData($viewName, $view)
    {
        switch ($viewName) {
            case 'ListCliente':
            case 'ListGrupoClientes':
            case 'ListTarifaProducto':
                $codtarifa = $this->mainTabModelValue('codtarifa');
                $where = [Where::eq('codtarifa', $codtarifa)];
                $view->loadData('', $where);

                // botón quitar de la lista, solamente si hay algún resultado
                $removeActions = ['ListCliente' => 'unsetcustomerrate', 'ListGrupoClientes' => 'unsetgrouprate'];
                if (isset($removeActions[$viewName]) && $view->count > 0) {
                    $this->tab($viewName)->addButton([
                        'action' => $removeActions[$viewName],
                        'color' => 'danger',
                        'confirm' => true,
                        'icon' => 'fa-solid fa-folder-minus',
                        'label' => 'remove-from-list'
                    ]);
                }
                break;

            default:
                parent::loadData($viewName, $view);
                break;
        }
    }

    /**
     * @param string $action
     *
     * @return bool
     */
    protected function execPreviousAction($action)
    {
        switch ($action) {
            case 'unsetcustomerrate':
                $this->unsetCustomerRate();
                break;

            case 'unsetgrouprate':
                $this->unsetGroupRate();
                break;

            case 'setcustomerrate':
                $this->setCustomerRate();
                break;

            case 'setgrouprate':
                $this->setGroupRate();
                break;
        }

        return parent::execPreviousAction($action);
    }

    protected function unsetCustomerRate(): void
    {
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (false === $this->validateFormToken()) {
            return;
        }

        $codes = $this->request->request->getArray('codes');
        if (empty($codes) || false === is_array($codes)) {
            Tools::log()->warning('no-selected-item');
            return;
        }

        $customer = new Cliente();
        foreach ($codes as $cod) {
            // con solo datos propios, no se cambian los clientes de otro agente
            if ($customer->load($cod) && $this->checkOwnerData($customer)) {
                $customer->codtarifa = null;
                $customer->save();
            }
        }

        Tools::log()->notice('record-updated-correctly');
    }

    protected function unsetGroupRate(): void
    {
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (false === $this->validateFormToken()) {
            return;
        }

        $codes = $this->request->request->getArray('codes');
        if (empty($codes) || false === is_array($codes)) {
            Tools::log()->warning('no-selected-item');
            return;
        }

        $group = new GrupoClientes();
        foreach ($codes as $cod) {
            if ($group->load($cod)) {
                $group->codtarifa = null;
                $group->save();
            }
        }

        Tools::log()->notice('record-updated-correctly');
    }

    protected function setCustomerRate(): void
    {
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (false === $this->validateFormToken()) {
            return;
        }

        $customer = new Cliente();
        $code = $this->request->input('setcustomerrate');
        if (empty($code) || false === $customer->load($code)) {
            Tools::log()->warning('customer-not-found', ['%customer%' => $code]);
            return;
        } elseif (false === $this->checkOwnerData($customer)) {
            // con solo datos propios, no se cambian los clientes de otro agente
            Tools::log()->warning('not-allowed-modify');
            return;
        }

        $customer->codtarifa = $this->request->queryOrInput('code');
        if ($customer->save()) {
            Tools::log()->notice('record-updated-correctly');
            return;
        }

        Tools::log()->warning('record-save-error');
    }

    protected function setGroupRate(): void
    {
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-update');
            return;
        } elseif (false === $this->validateFormToken()) {
            return;
        }

        $group = new GrupoClientes();
        $code = $this->request->input('setgrouprate');
        if (empty($code) || false === $group->load($code)) {
            Tools::log()->warning('group-not-found');
            return;
        }

        $group->codtarifa = $this->request->queryOrInput('code');
        if ($group->save()) {
            Tools::log()->notice('record-updated-correctly');
            return;
        }

        Tools::log()->warning('record-save-error');
    }
}
