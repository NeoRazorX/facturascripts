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

use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\User;

/**
 * Controlador que muestra los datos repartidos en varias pestañas alrededor de
 * un registro principal. La primera pestaña contiene el registro que se edita y
 * el resto muestra la información relacionada, que solo se activa cuando la
 * pestaña principal tiene datos. Las pestañas pueden colocarse a la izquierda,
 * arriba o abajo con setTabsPosition(), y es la clase de la que parten los
 * EditController.
 *
 * @author Carlos García Gómez           <carlos@facturascripts.com>
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 */
abstract class PanelController extends BaseController
{
    /**
     * Indicates if the main view has data or is empty.
     *
     * @var bool
     */
    public $hasData = false;

    /**
     * Tabs position in page: left, bottom.
     *
     * @var string
     */
    public $tabsPosition;

    /**
     * Starts all the objects and properties.
     *
     * @param string $className
     * @param string $uri
     */
    public function __construct(string $className, string $uri = '')
    {
        parent::__construct($className, $uri);
        $this->setTabsPosition('left');
    }

    public function getImageUrl(): string
    {
        return '';
    }

    /**
     * Returns the data to navigate between the records in the source list.
     *   - Array: When accessed from a row link with a navigation token.
     *   - Empty: When no token, the seed has expired or the current record is not in it.
     *
     * @return array
     */
    public function getNavigation(): array
    {
        $token = $this->request->query->getAlnum('navfrom');
        if (empty($token)) {
            return [];
        }

        // search the seed of this controller codes for user
        $data = Cache::get('nav-' . $this->user->nick . '-' . $token);
        $codes = is_array($data) ? ($data['targets'][$this->url()] ?? []) : [];
        if (empty($codes)) {
            return [];
        }

        // locate the record into the seed
        $model = $this->tab($this->getMainViewName())->model;
        $code = method_exists($model, 'id') ? $model->id() : $model->primaryColumnValue();
        $position = array_search((string)$code, $codes, true);
        if (false === $position) {
            return [];
        }

        // count and position are null when the seed can not locate the record in the whole list
        $url = $this->url() . '?code=%s&navfrom=' . $token;
        return [
            'count' => $data['count'] ?? null,
            'next' => isset($codes[$position + 1]) ? sprintf($url, rawurlencode($codes[$position + 1])) : '',
            'position' => isset($data['start']) ? $data['start'] + $position + 1 : null,
            'prev' => $position > 0 ? sprintf($url, rawurlencode($codes[$position - 1])) : '',
        ];
    }

    /**
     * Runs the controller's private logic.
     *
     * @param Response $response
     * @param User $user
     * @param ControllerPermissions $permissions
     */
    public function privateCore(&$response, $user, $permissions)
    {
        parent::privateCore($response, $user, $permissions);

        // Get any operations that have to be performed
        $action = $this->request->inputOrQuery('action', '');

        // el usuario debe poder acceder al registro antes de ejecutar ninguna acción sobre él
        $this->assertActionOwnerData((string)$action);

        // Runs operations before reading data
        if ($this->execPreviousAction($action) === false || $this->pipeFalse('execPreviousAction', $action) === false) {
            return;
        }

        // Load the data for each view
        $mainViewName = $this->mainTabName();
        foreach ($this->views as $viewName => $view) {
            // disable views if main view has no data
            if ($viewName != $mainViewName && false === $this->hasData) {
                $this->setSettings($viewName, 'active', false);
            }

            if (false === $view->settings['active']) {
                // exclude inactive views
                continue;
            } elseif ($this->active == $viewName) {
                $view->processFormData($this->request, 'load');
            } else {
                $view->processFormData($this->request, 'preload');
            }

            // con solo datos propios, los listados de las pestañas muestran lo mismo que
            // su listado principal: los registros del usuario o de su agente
            if ($this->permissions->onlyOwnerData && $view instanceof ListView && $view->model) {
                $view->where = array_merge($view->where, $this->getOwnerFilter($view->model));
            }

            $this->loadData($viewName, $view);
            $this->pipeFalse('loadData', $viewName, $view);

            if ($viewName === $mainViewName && $view->model->exists()) {
                $this->hasData = true;
            }

            // save the navigation snapshot of list tabs, except on actions without page render
            if ('export' !== $action && $view instanceof ListView) {
                $view->saveNavigation();
            }
        }

        // sin permiso para modificar, los selectores de la biblioteca no listan los archivos
        $this->lockLibraryWidgets();

        // General operations with the loaded data
        $this->execAfterAction($action);
        $this->pipeFalse('execAfterAction', $action);
    }

    /**
     * Devuelve las vistas agrupadas por la clave de grupo de sus settings, en el orden en que
     * se añadieron. Las vistas sin grupo van primero, bajo la clave vacía.
     *
     * @return array<string, BaseView[]>
     */
    public function getTabGroups(): array
    {
        $groups = ['' => []];
        foreach ($this->views as $viewName => $view) {
            $group = (string)($view->settings['group'] ?? '');
            $groups[$group][$viewName] = $view;
        }

        return array_filter($groups);
    }

    /**
     * Sets the tabs position, by default is set to 'left', also supported 'bottom', 'top' and 'left-bottom'.
     *
     * @param string $position
     */
    public function setTabsPosition(string $position): void
    {
        $this->tabsPosition = $position;
        switch ($this->tabsPosition) {
            case 'bottom':
                $this->setTemplate('Master/PanelControllerBottom');
                break;

            case 'left-bottom':
                $this->setTemplate('Master/PanelControllerLeftBottom');
                break;

            case 'top':
                $this->setTemplate('Master/PanelControllerTop');
                break;

            default:
                $this->tabsPosition = 'left';
                $this->setTemplate('Master/PanelController');
        }

        foreach (array_keys($this->views) as $viewName) {
            $this->views[$viewName]->settings['card'] = $this->tabsPosition !== 'top';
        }
    }

    /**
     * Asigna la pestaña a un grupo. La clave se traduce al pintar las pestañas, por ejemplo 'sales'.
     * Solo se muestra agrupada en la posición de pestañas 'left'.
     */
    public function setTabGroup(string $viewName, string $group): BaseView
    {
        return $this->setSettings($viewName, 'group', $group);
    }

    /**
     * Adds a EditList type view to the controller.
     *
     * @param string $viewName
     * @param string $modelName
     * @param string $viewTitle
     * @param string $viewIcon
     * @return EditListView
     */
    protected function addEditListView(string $viewName, string $modelName, string $viewTitle, string $viewIcon = 'fa-solid fa-bars'): EditListView
    {
        $view = new EditListView($viewName, $viewTitle, self::MODEL_NAMESPACE . $modelName, $viewIcon);
        $view->settings['card'] = $this->tabsPosition !== 'top';
        $this->addCustomView($viewName, $view);

        return $view;
    }

    /**
     * Adds an Edit type view to the controller.
     *
     * @param string $viewName
     * @param string $modelName
     * @param string $viewTitle
     * @param string $viewIcon
     * @return EditView
     */
    protected function addEditView(string $viewName, string $modelName, string $viewTitle, string $viewIcon = 'fa-solid fa-edit'): EditView
    {
        $view = new EditView($viewName, $viewTitle, self::MODEL_NAMESPACE . $modelName, $viewIcon);
        $view->settings['card'] = $this->tabsPosition !== 'top';
        $this->addCustomView($viewName, $view);

        return $view;
    }

    /**
     * Adds an HTML type view to the controller.
     *
     * @param string $viewName
     * @param string $fileName
     * @param string $modelName
     * @param string $viewTitle
     * @param string $viewIcon
     * @return HtmlView
     */
    protected function addHtmlView(string $viewName, string $fileName, string $modelName, string $viewTitle, string $viewIcon = 'fa-brands fa-html5'): HtmlView
    {
        $view = new HtmlView($viewName, $viewTitle, self::MODEL_NAMESPACE . $modelName, $fileName, $viewIcon);
        $this->addCustomView($viewName, $view);

        return $view;
    }

    /**
     * Adds a List type view to the controller.
     *
     * @param string $viewName
     * @param string $modelName
     * @param string $viewTitle
     * @param string $viewIcon
     * @return ListView
     */
    protected function addListView(string $viewName, string $modelName, string $viewTitle, string $viewIcon = 'fa-solid fa-list'): ListView
    {
        $view = new ListView($viewName, $viewTitle, self::MODEL_NAMESPACE . $modelName, $viewIcon);
        $view->settings['card'] = $this->tabsPosition !== 'top';
        $this->addCustomView($viewName, $view);

        return $view;
    }

    /**
     * Se ejecuta antes de cualquier acción para comprobar que el usuario puede acceder
     * al registro sobre el que se ejecuta. Debe lanzar una KernelException si no puede.
     * Por defecto no comprueba nada; EditController comprueba el registro principal.
     *
     * @param string $action
     */
    protected function assertActionOwnerData(string $action): void
    {
    }

    /**
     * Runs the data edit action.
     *
     * @return bool
     */
    protected function editAction()
    {
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-modify');
            return false;
        } elseif (false === $this->validateFormToken()) {
            return false;
        }

        // loads model data
        $code = $this->request->input('code', '');
        if (!$this->activeTab()->model->loadFromCode($code)) {
            Tools::log()->error('record-not-found');
            return false;
        }

        // User can modify this record?
        if (false === $this->checkOwnerData($this->activeTab()->model)) {
            Tools::log()->warning('not-allowed-modify');
            return false;
        }

        // loads form data
        $this->activeTab()->processFormData($this->request, 'edit');

        // has PK value been changed?
        $this->activeTab()->newCode = (string)$this->activeTab()->model->primaryColumnValue();
        if ($code !== $this->activeTab()->newCode && $this->activeTab()->model->test()) {
            $pkColumn = $this->activeTab()->model->primaryColumn();
            $this->activeTab()->model->{$pkColumn} = $code;
            // change in database
            if (!$this->activeTab()->model->changePrimaryColumnValue($this->activeTab()->newCode)) {
                Tools::log()->error('record-save-error');
                return false;
            }
        }

        // save in database
        if ($this->activeTab()->model->save()) {
            Tools::log()->notice('record-updated-correctly');
            return true;
        }

        Tools::log()->error('record-save-error');
        return false;
    }

    /**
     * Run the controller after actions.
     *
     * @param string $action
     */
    protected function execAfterAction($action)
    {
        switch ($action) {
            case 'export':
                $this->exportAction();
                break;

            case 'save-ok':
                Tools::log()->notice('record-updated-correctly');
                break;

            case 'widget-library-search':
                $this->setTemplate(false);
                $results = $this->widgetLibrarySearchAction();
                $this->response->json($results);
                break;

            case 'widget-library-upload':
                $this->setTemplate(false);
                $results = $this->widgetLibraryUploadAction();
                $this->response->json($results);
                break;

            case 'widget-variante-search':
                $this->setTemplate(false);
                $results = $this->widgetVarianteSearchAction();
                $this->response->json($results);
                break;

            case 'widget-subcuenta-search':
                $this->setTemplate(false);
                $results = $this->widgetSubcuentaSearchAction();
                $this->response->json($results);
                break;
        }
    }

    /**
     * Run the actions that alter data before reading it.
     *
     * @param string $action
     *
     * @return bool
     */
    protected function execPreviousAction($action)
    {
        switch ($action) {
            case 'autocomplete':
                $this->setTemplate(false);
                $results = $this->autocompleteAction();
                $this->response->json($results);
                return false;

            case 'datalist':
                $this->setTemplate(false);
                $results = $this->datalistAction();
                $this->response->json($results);
                return false;

            case 'delete':
            case 'delete-document':
                if ($this->deleteAction() && $this->active === $this->mainTabName()) {
                    // al eliminar el registro principal, redirigimos al listado para mostrar ahí el mensaje de éxito
                    $listUrl = $this->activeTab()->model->url('list');
                    $redirect = strpos($listUrl, '?') === false ?
                        $listUrl . '?action=delete-ok' :
                        $listUrl . '&action=delete-ok';
                    $this->redirect($redirect);
                }
                break;

            case 'edit':
                if ($this->editAction()) {
                    $this->activeTab()->model->clear();
                }
                break;

            case 'insert':
                if ($this->insertAction() || !empty($this->activeTab()->model->primaryColumnValue())) {
                    // we need to clear model in these scenarios
                    $this->activeTab()->model->clear();
                }
                break;

            case 'select':
                $this->setTemplate(false);
                $results = $this->selectAction();
                $this->response->json($results);
                return false;
        }

        return true;
    }

    /**
     * Runs data insert action.
     *
     * @return bool
     */
    protected function insertAction()
    {
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-modify');
            return false;
        } elseif (false === $this->validateFormToken()) {
            return false;
        }

        // loads form data
        $this->activeTab()->processFormData($this->request, 'edit');
        if ($this->activeTab()->model->exists()) {
            Tools::log()->error('duplicate-record');
            return false;
        }

        // save in database
        if (false === $this->activeTab()->model->save()) {
            Tools::log()->error('record-save-error');
            return false;
        }

        // redirect to new model url only if this is the first view
        if ($this->active === $this->mainTabName()) {
            $this->redirect($this->activeTab()->model->url() . '&action=save-ok');
        }

        $this->activeTab()->newCode = $this->activeTab()->model->primaryColumnValue();
        Tools::log()->notice('record-updated-correctly');
        return true;
    }

    /**
     * Pone en solo lectura los selectores de la biblioteca cuando el usuario no puede
     * modificar, para que la página no incluya el listado de archivos adjuntos.
     */
    protected function lockLibraryWidgets(): void
    {
        if ($this->permissions->allowUpdate) {
            return;
        }

        foreach ($this->views as $view) {
            foreach ($view->getColumns() as $group) {
                // las pestañas de listado tienen las columnas sin agrupar
                foreach ($group->columns ?? [$group] as $column) {
                    if (isset($column->widget) && strtolower($column->widget->getType()) === 'library') {
                        $column->widget->readonly = 'true';
                    }
                }
            }
        }
    }

    protected function widgetLibrarySearchAction(): array
    {
        // el selector de la biblioteca solo sirve para modificar el registro
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-modify');
            return ['records' => 0, 'html' => ''];
        }

        // localizamos la pestaña y el nombre de la columna
        $activeTab = $this->request->input('active_tab', '');
        $colName = $this->request->input('col_name', '');
        $widgetId = $this->request->input('widget_id', '');

        // si está vacío, no hacemos nada
        if (empty($activeTab) || empty($colName)) {
            return ['records' => 0, 'html' => ''];
        }

        // buscamos la columna
        $column = $this->tab($activeTab)->columnForField($colName);
        if (empty($column) || strtolower($column->widget->getType()) !== 'library') {
            return ['records' => 0, 'html' => ''];
        }

        $files = $column->widget->files(
            $this->request->input('query', ''),
            $this->request->input('sort', '')
        );

        $selectedValue = (int)$column->widget->plainText($this->tab($activeTab)->model);
        return [
            'html' => $column->widget->renderFileList($files, $selectedValue, $widgetId),
            'records' => count($files),
        ];
    }

    protected function widgetLibraryUploadAction(): array
    {
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-modify');
            return [];
        }

        // el token es el del formulario, que se vuelve a usar al guardar: no lo damos por consumido
        $token = $this->request->input('multireqtoken', '');
        if (empty($token) || false === $this->multiRequestProtection->validate($token)) {
            Tools::log()->warning('invalid-request');
            return [];
        }

        // localizamos la pestaña y el nombre de la columna
        $activeTab = $this->request->input('active_tab', '');
        $colName = $this->request->input('col_name', '');
        $widgetId = $this->request->input('widget_id', '');

        // si está vacío, no hacemos nada
        if (empty($activeTab) || empty($colName)) {
            return [];
        }

        // buscamos la columna
        $column = $this->tab($activeTab)->columnForField($colName);
        if (empty($column) || strtolower($column->widget->getType()) !== 'library') {
            return [];
        }

        $file = $this->request->file('file');
        if (empty($file)) {
            return [];
        }

        $attachedFile = $column->widget->uploadFile($file);
        if (false === $attachedFile->exists()) {
            return [];
        }

        $files = $column->widget->files();
        return [
            'html' => $column->widget->renderFileList($files, $attachedFile->idfile, $widgetId),
            'records' => count($files),
            'new_file' => $attachedFile->idfile,
            'new_filename' => $attachedFile->shortFileName(),
        ];
    }

    protected function widgetVarianteSearchAction(): array
    {
        // localizamos la pestaña y el nombre de la columna
        $activeTab = $this->request->input('active_tab', '');
        $colName = $this->request->input('col_name', '');

        // si está vacío, no hacemos nada
        if (empty($activeTab) || empty($colName)) {
            return [];
        }

        // buscamos la columna
        $column = $this->tab($activeTab)->columnForField($colName);
        if (empty($column) || strtolower($column->widget->getType()) !== 'variante') {
            return [];
        }

        // la variante seleccionada se muestra la primera en la carga inicial del modal
        $selected = (string)$this->request->input('selected', '');
        if ('' !== $selected) {
            $column->widget->setCustomValue($selected);
        }

        $variantes = $column->widget->variantes(
            $this->request->input('query', ''),
            $this->request->input('codfabricante', ''),
            $this->request->input('codfamilia', ''),
            $this->request->input('sort', '')
        );

        // cargamos los productos en una sola consulta para obtener sus urls
        $productIds = [];
        foreach ($variantes as $variante) {
            $productIds[$variante->idproducto] = $variante->idproducto;
        }
        $productos = [];
        if (!empty($productIds)) {
            $where = [Where::in('idproducto', array_values($productIds))];
            foreach (Producto::all($where, [], 0, 0) as $producto) {
                $productos[$producto->idproducto] = $producto;
            }
        }

        $results = [];
        foreach ($variantes as $variante) {
            $url = isset($productos[$variante->idproducto]) ?
                $productos[$variante->idproducto]->url() :
                $variante->url();

            $results[] = [
                'id_variante' => $variante->idvariante,
                'id_producto' => $variante->idproducto,
                'referencia' => $variante->referencia,
                'descripcion' => $variante->description(),
                'precio' => $variante->precio,
                'precio_str' => Tools::money($variante->precio),
                'stock' => $variante->stockfis,
                'stock_str' => Tools::number($variante->stockfis, 0),
                'match' => $variante->{$column->widget->match},
                'url' => $url
            ];
        }
        return $results;
    }

    protected function widgetSubcuentaSearchAction(): array
    {
        // localizamos la pestaña y el nombre de la columna
        $activeTab = $this->request->input('active_tab', '');
        $colName = $this->request->input('col_name', '');

        // si está vacío, no hacemos nada
        if (empty($activeTab) || empty($colName)) {
            return [];
        }

        // buscamos la columna
        $column = $this->tab($activeTab)->columnForField($colName);
        if (empty($column) || strtolower($column->widget->getType()) !== 'subcuenta') {
            return [];
        }

        // la subcuenta seleccionada se muestra la primera en la carga inicial del modal
        $selected = (string)$this->request->input('selected', '');
        if ('' !== $selected) {
            $column->widget->setCustomValue($selected);
        }

        $subcuentas = $column->widget->subcuentas(
            $this->request->input('query', ''),
            $this->request->request->get('codejercicio', ''),
            $this->request->request->get('sort', '')
        );

        $results = [];
        foreach ($subcuentas as $subcuenta) {
            $results[] = [
                'codsubcuenta' => $subcuenta->codsubcuenta,
                'descripcion' => $subcuenta->descripcion,
                'match' => $subcuenta->{$column->widget->match},
                'saldo' => $subcuenta->saldo,
                'url' => $subcuenta->url()
            ];
        }

        return $results;
    }
}
