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

use FacturaScripts\Core\DataSrc\Almacenes;
use FacturaScripts\Core\Lib\ExtendedController\BaseView;
use FacturaScripts\Core\Lib\ExtendedController\DocFilesTrait;
use FacturaScripts\Core\Lib\ExtendedController\EditController;
use FacturaScripts\Core\Lib\ExtendedController\ProductImagesTrait;
use FacturaScripts\Core\Lib\ProductType;
use FacturaScripts\Core\Model\ProductoImagen;
use FacturaScripts\Core\Lib\TaxExceptions;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Lib\VariantGenerator;
use FacturaScripts\Dinamic\Model\Atributo;
use FacturaScripts\Dinamic\Model\AtributoValor;
use FacturaScripts\Dinamic\Model\CodeModel;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\Variante;

/**
 * Controlador para editar un único elemento del modelo Producto
 *
 * @author Carlos García Gómez           <carlos@facturascripts.com>
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 * @author Fco. Antonio Moreno Pérez     <famphuelva@gmail.com>
 */
class EditProducto extends EditController
{
    use DocFilesTrait;
    use ProductImagesTrait;

    /** @var array */
    private $logLevels = ['critical', 'error', 'info', 'notice', 'warning'];

    public function getModelClassName(): string
    {
        return 'Producto';
    }

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'warehouse';
        $data['title'] = 'product';
        $data['icon'] = 'fa-solid fa-cube';
        return $data;
    }

    /**
     * Devuelve true si el usuario puede acceder a la página sin estar limitado a sus propios datos.
     */
    protected function canViewAll(string $pageName): bool
    {
        return $this->user->can($pageName) && false === $this->user->can($pageName, 'only-owner-data');
    }

    /**
     * Load views
     */
    protected function createViews()
    {
        parent::createViews();

        // establecemos el límite de registros a 9999, para el select de atributos
        CodeModel::setLimit(9999);

        $this->createViewsVariants();
        $this->createViewsProductImages();
        $this->createViewDocFiles();
        $this->createViewsStock();

        // las líneas no tienen propietario: solo se muestran a quien puede ver todos los pedidos
        if ($this->canViewAll('EditPedidoCliente')) {
            $this->createViewsPedidosClientes();
        }
        if ($this->canViewAll('EditPedidoProveedor')) {
            $this->createViewsPedidosProveedores();
        }

        $this->createViewsSuppliers();
    }

    protected function createViewsPedidosClientes(string $viewName = 'ListLineaPedidoCliente'): void
    {
        $this->addListView($viewName, 'LineaPedidoCliente', 'reserved', 'fa-solid fa-lock')
            ->addSearchFields(['referencia', 'descripcion'])
            ->addOrderBy(['referencia'], 'reference')
            ->addOrderBy(['cantidad'], 'quantity')
            ->addOrderBy(['servido'], 'quantity-served')
            ->addOrderBy(['descripcion'], 'description')
            ->addOrderBy(['pvptotal'], 'amount')
            ->addOrderBy(['idlinea'], 'code', 2)
            ->addFilterSelect('referencia', 'reference', 'referencia', [])
            ->addFilterNumber('cantidad-gt', 'quantity', 'cantidad', '>=')
            ->addFilterNumber('cantidad-lt', 'quantity', 'cantidad', '<=')
            // ocultamos la columna product y desactivamos los botones de nuevo, eliminar y checkbox
            ->disableColumn('product')
            ->setSettings('btnDelete', false)
            ->setSettings('btnNew', false)
            ->setSettings('checkBoxes', false)
            ->setSettings('group', 'warehouse');
    }

    protected function createViewsPedidosProveedores(string $viewName = 'ListLineaPedidoProveedor'): void
    {
        $this->addListView($viewName, 'LineaPedidoProveedor', 'pending-reception', 'fa-solid fa-ship')
            ->addSearchFields(['referencia', 'descripcion'])
            ->addOrderBy(['referencia'], 'reference')
            ->addOrderBy(['cantidad'], 'quantity')
            ->addOrderBy(['servido'], 'quantity-served')
            ->addOrderBy(['descripcion'], 'description')
            ->addOrderBy(['pvptotal'], 'amount')
            ->addOrderBy(['idlinea'], 'code', 2)
            ->addFilterSelect('referencia', 'reference', 'referencia', [])
            ->addFilterNumber('cantidad-gt', 'quantity', 'cantidad', '>=')
            ->addFilterNumber('cantidad-lt', 'quantity', 'cantidad', '<=')
            // ocultamos la columna product y desactivamos los botones de nuevo, eliminar y checkbox
            ->disableColumn('product')
            ->setSettings('btnDelete', false)
            ->setSettings('btnNew', false)
            ->setSettings('checkBoxes', false)
            ->setSettings('group', 'warehouse');
    }

    protected function createViewsStock(string $viewName = 'EditStock'): void
    {
        $this->addEditListView($viewName, 'Stock', 'stock', 'fa-solid fa-dolly')
            ->setSettings('group', 'warehouse');

        // si solamente hay un almacén, ocultamos la columna
        if (Almacenes::count() <= 1) {
            $this->tab($viewName)->disableColumn('warehouse');
        }
    }

    protected function createViewsSuppliers(string $viewName = 'EditProductoProveedor'): void
    {
        $this->addEditListView($viewName, 'ProductoProveedor', 'suppliers', 'fa-solid fa-users');
    }

    protected function createViewsVariants(string $viewName = 'EditVariante'): void
    {
        $this->addEditListView($viewName, 'Variante', 'variants', 'fa-solid fa-project-diagram');

        $view = $this->tab($viewName);
        $view->template = 'Tab/EditVariante.html.twig';

        $attribute = new Atributo();
        $attCount = $attribute->count();
        if ($attCount < 4) {
            $view->disableColumn('attribute-value-4');
        }
        if ($attCount < 3) {
            $view->disableColumn('attribute-value-3');
        }
        if ($attCount < 2) {
            $view->disableColumn('attribute-value-2');
        }
        if ($attCount < 1) {
            $view->disableColumn('attribute-value-1');
        }
    }

    /**
     * Run the actions that alter data before reading it.
     *
     * @param string $action
     * @return bool
     */
    protected function execPreviousAction($action)
    {
        switch ($action) {
            case 'add-file':
                return $this->addFileAction();

            case 'add-image':
                return $this->addImageAction();

            case 'delete-file':
                return $this->deleteFileAction();

            case 'delete-image':
                return $this->deleteImageAction();

            case 'edit-file':
                return $this->editFileAction();

            case 'generate-variants':
            case 'variant-attributes':
            case 'variant-combinations':
                return $this->variantGeneratorAction($action);

            case 'sort-images':
                return $this->sortImagesAction();

            case 'unlink-file':
                return $this->unlinkFileAction();

            case 'sort-files':
                return $this->sortFilesAction();
        }

        return parent::execPreviousAction($action);
    }

    protected function insertAction(): bool
    {
        if (parent::insertAction()) {
            return true;
        }

        if ($this->active === 'EditProducto') {
            $this->tab('EditProducto')->disableColumn('reference', false, 'false');
        }

        return false;
    }

    protected function loadCustomAttributeWidgets(string $viewName): void
    {
        $columnsName = ['attribute-value-1', 'attribute-value-2', 'attribute-value-3', 'attribute-value-4'];
        foreach ($columnsName as $key => $colName) {
            $column = $this->tab($viewName)->columnForName($colName);
            if (empty($column) || $column->widget->getType() !== 'select') {
                continue;
            }

            // Cargamos los atributos del selector concreto (num_selector = posición)
            // y también los genéricos (num_selector = 0), que aparecen en todos los selectores
            $atributos = Atributo::all([
                Where::eq('num_selector', $key + 1),
                Where::orEq('num_selector', 0),
            ], ['nombre' => 'ASC']);

            $valoresAtributos = [];
            foreach ($atributos as $atributo) {
                foreach ($atributo->getValues() as $valor) {
                    $valoresAtributos[] = [
                        'value' => $valor->id,
                        'title' => $valor->valor,
                        'group' => $atributo->nombre,
                    ];
                }
            }

            $column->widget->setValuesFromArray($valoresAtributos, false, true, 'value', 'title', 'group');
        }
    }

    protected function loadReferenceFilter(BaseView $view, $idproducto): void
    {
        if (!isset($view->filters['referencia'])) {
            return;
        }

        $values = [['code' => '', 'description' => '------']];
        $where = [Where::eq('idproducto', $idproducto)];
        foreach ($this->codeModel->all('variantes', 'referencia', 'referencia', false, $where) as $code) {
            $values[] = ['code' => $code->code, 'description' => $code->description];
        }
        $view->filters['referencia']->values = $values;
    }

    protected function loadCustomReferenceWidget(string $viewName): void
    {
        $references = [];
        $id = $this->tabModelValue('EditProducto', 'idproducto');
        $where = [Where::eq('idproducto', $id)];
        $values = $this->codeModel->all('variantes', 'referencia', 'referencia', false, $where);
        foreach ($values as $code) {
            $references[] = ['value' => $code->code, 'title' => $code->description];
        }

        $column = $this->tab($viewName)->columnForName('reference');
        if ($column && $column->widget->getType() === 'select') {
            $column->widget->setValuesFromArray($references, false);
        }
    }

    /**
     * Load view data procedure
     *
     * @param string $viewName
     * @param BaseView $view
     */
    protected function loadData($viewName, $view)
    {
        $id = $this->tabModelValue('EditProducto', 'idproducto');
        $where = [Where::eq('idproducto', $id)];

        switch ($viewName) {
            case 'docfiles':
                $this->loadDataDocFiles($view, $this->getModelClassName(), $this->getModel()->primaryColumnValue());
                break;

            case $this->mainTabName():
                parent::loadData($viewName, $view);
                $this->loadTypes($viewName);
                $this->loadExceptionVat($viewName);
                if (empty($view->model->primaryColumnValue())) {
                    $view->disableColumn('stock');
                }
                if ($view->model->nostock) {
                    $this->setSettings('EditStock', 'active', false);
                }
                $this->loadCustomReferenceWidget('EditProductoProveedor');
                $this->loadCustomReferenceWidget('EditStock');
                if (false === empty($view->model->primaryColumnValue())) {
                    $view->addButton([
                        'action' => 'CopyModel?model=' . $this->getModelClassName() . '&code=' . $view->model->primaryColumnValue(),
                        'icon' => 'fa-solid fa-cut',
                        'label' => 'copy',
                        'type' => 'link'
                    ]);
                }
                break;

            case 'EditProductoImagen':
                $orderBy = ['orden' => 'ASC'];
                $view->loadData('', $where, $orderBy, 0, 0);
                break;

            case 'EditVariante':
                $view->loadData('', $where, ['idvariante' => 'DESC']);
                $this->loadCustomAttributeWidgets($viewName);
                if ($this->permissions->allowUpdate && AtributoValor::count() > 0) {
                    $view->addTopButton([
                        'action' => 'variantGeneratorOpen();',
                        'color' => 'outline-success',
                        'icon' => 'fa-solid fa-wand-magic-sparkles',
                        'label' => 'generate-variants',
                        'type' => 'js'
                    ]);
                }
                break;

            case 'EditStock':
                $view->loadData('', $where, ['idstock' => 'DESC']);
                // si ya hay stock para todas las variantes y almacenes, ocultamos el formulario de nuevo
                $maxStocks = Variante::count($where) * Almacenes::count();
                if ($view->count >= $maxStocks) {
                    $this->setSettings($viewName, 'btnNew', false);
                }
                break;

            case 'EditProductoProveedor':
                $view->loadData('', $where, ['id' => 'DESC']);
                break;

            case 'ListLineaPedidoCliente':
                $this->loadReferenceFilter($view, $id);
                $where[] = Where::eq('actualizastock', -2);
                $view->loadData('', $where);
                $this->setSettings($viewName, 'active', $view->model->count($where) > 0);
                break;

            case 'ListLineaPedidoProveedor':
                $this->loadReferenceFilter($view, $id);
                $where[] = Where::eq('actualizastock', 2);
                $view->loadData('', $where);
                $this->setSettings($viewName, 'active', $view->model->count($where) > 0);
                break;
        }
    }

    protected function loadTypes(string $viewName): void
    {
        $column = $this->tab($viewName)->columnForName('type');
        if ($column && $column->widget->getType() === 'select') {
            $column->widget->setValuesFromArrayKeys(ProductType::all(), true, true);
        }
    }

    protected function loadExceptionVat(string $viewName): void
    {
        $column = $this->tab($viewName)->columnForName('vat-exception');
        if ($column && $column->widget->getType() === 'select') {
            $column->widget->setValuesFromArrayKeys(TaxExceptions::all(), true, true);
        }
    }

    protected function sortImagesAction(): bool
    {
        $this->setTemplate(false);

        if (false === $this->permissions->allowUpdate) {
            $this->response->json(['status' => 'error', 'message' => Tools::trans('not-allowed-modify')]);
            return false;
        }

        // el token es el del formulario, que se vuelve a usar en cada ordenación: no lo damos por consumido
        $token = $this->request->input('multireqtoken', '');
        if (empty($token) || false === $this->multiRequestProtection->validate($token)) {
            $this->response->json(['status' => 'error', 'message' => Tools::trans('invalid-request')]);
            return false;
        }

        $idproducto = $this->request->queryOrInput('code');
        $idsOrdenadas = $this->request->request->getArray('orden', false);
        if (!empty($idproducto) && !empty($idsOrdenadas) && is_array($idsOrdenadas)) {
            $orden = 1;
            foreach ($idsOrdenadas as $idImagen) {
                // solo se ordenan las imágenes del producto abierto
                $productoImagen = new ProductoImagen();
                if (false === $productoImagen->load($idImagen) || $productoImagen->idproducto != $idproducto) {
                    continue;
                }

                $productoImagen->orden = $orden;
                if ($productoImagen->save()) {
                    $orden++;
                }
            }
        }

        $this->response->json(['status' => 'ok']);

        return false;
    }

    /**
     * Atiende las peticiones del modal para generar variantes. Responde siempre en JSON.
     */
    protected function variantGeneratorAction(string $action): bool
    {
        $this->setTemplate(false);

        if (false === $this->permissions->allowUpdate) {
            $this->response->json(['status' => 'error', 'message' => Tools::trans('not-allowed-modify')]);
            return false;
        }

        // solo el producto de la url, que es el que comprueba assertActionOwnerData()
        $product = new Producto();
        if (false === $product->load($this->request->query('code'))) {
            $this->response->json(['status' => 'error', 'message' => Tools::trans('record-not-found')]);
            return false;
        }

        $generator = new VariantGenerator($product);
        $result = [];
        switch ($action) {
            case 'generate-variants':
                // no damos el token por consumido, para poder corregir los errores sin recargar.
                // Repetir la petición no duplica nada, ya que se omiten las combinaciones existentes
                $token = $this->request->input('multireqtoken', '');
                if (empty($token) || false === $this->multiRequestProtection->validate($token)) {
                    Tools::log()->warning('invalid-request');
                    break;
                }

                $variants = $generator->generate(
                    $this->variantGeneratorInput('rows'),
                    (float)$this->request->input('coste', '0'),
                    (float)$this->request->input('margen', '0'),
                    (float)$this->request->input('precio', '0')
                );
                if ($variants) {
                    $result = ['count' => count($variants)];
                }
                break;

            case 'variant-attributes':
                $main = $generator->getMainVariant();
                $result = [
                    'attributes' => $generator->getAttributes(),
                    'coste' => $main->coste ?? 0,
                    'margen' => $main->margen ?? 0,
                    'precio' => $main->precio ?? 0
                ];
                break;

            case 'variant-combinations':
                $rows = $generator->combinations($this->variantGeneratorInput('values'));
                if ($rows) {
                    $result = ['rows' => $rows];
                }
                break;
        }

        if ($result) {
            $this->response->json(array_merge(['status' => 'ok'], $result));
            return false;
        }

        $messages = array_column(Tools::log()::read('master', $this->logLevels), 'message');
        $this->response->json(['status' => 'error', 'message' => implode("\n", array_unique($messages))]);
        return false;
    }

    /**
     * Las listas llegan en JSON, en un solo campo, para no depender de max_input_vars.
     */
    protected function variantGeneratorInput(string $name): array
    {
        $data = json_decode($this->request->input($name, ''), true);
        return is_array($data) ? $data : [];
    }
}
