<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2021-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Lib\AjaxForms;

use FacturaScripts\Core\DataSrc\Fabricantes;
use FacturaScripts\Core\DataSrc\Familias;
use FacturaScripts\Core\DataSrc\Impuestos;
use FacturaScripts\Core\DataSrc\Paises;
use FacturaScripts\Core\DataSrc\Series;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Lib\ExtendedController\BaseView;
use FacturaScripts\Core\Lib\ExtendedController\DocFilesTrait;
use FacturaScripts\Core\Lib\ExtendedController\LogAuditTrait;
use FacturaScripts\Core\Lib\ExtendedController\PanelController;
use FacturaScripts\Core\Model\Base\SalesDocument;
use FacturaScripts\Core\Model\Base\SalesDocumentLine;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Lib\AssetManager;
use FacturaScripts\Dinamic\Model\Ciudad;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\CodigoPostal;
use FacturaScripts\Dinamic\Model\Contacto;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\RoleAccess;
use FacturaScripts\Dinamic\Model\Variante;
use Throwable;

/**
 * Description of SalesController
 *
 * @author Carlos Garcia Gomez <carlos@facturascripts.com>
 */
abstract class SalesController extends PanelController
{
    use DocFilesTrait;
    use LogAuditTrait;

    const MAIN_VIEW_NAME = 'main';
    const MAIN_VIEW_TEMPLATE = 'Tab/SalesDocument';

    /** @var array */
    private $logLevels = ['critical', 'error', 'info', 'notice', 'warning'];

    abstract public function getModelClassName();

    public function getModel(bool $reload = false): SalesDocument
    {
        if ($reload) {
            $this->views[static::MAIN_VIEW_NAME]->model->clear();
        }

        // loaded record? just return it
        if ($this->views[static::MAIN_VIEW_NAME]->model->id()) {
            return $this->views[static::MAIN_VIEW_NAME]->model;
        }

        // get the record identifier
        $code = $this->request->queryOrInput('code');
        if (empty($code)) {
            // empty identifier? Then sets initial parameters to the new record and return it
            $formData = $this->request->query->all();
            if (false === $this->subjectAllowed($this->views[static::MAIN_VIEW_NAME]->model, $formData)) {
                // no se inicia el documento con un cliente o contacto ajeno
                Tools::log()->warning('access-denied');
                unset($formData['codcliente'], $formData['idcontactofact'], $formData['idcontactoenv']);
            }
            SalesHeaderHTML::apply($this->views[static::MAIN_VIEW_NAME]->model, $formData);
            SalesFooterHTML::apply($this->views[static::MAIN_VIEW_NAME]->model, $formData);
            return $this->views[static::MAIN_VIEW_NAME]->model;
        }

        // existing record
        $this->views[static::MAIN_VIEW_NAME]->model->load($code);
        return $this->views[static::MAIN_VIEW_NAME]->model;
    }

    /**
     * @param SalesDocument $model
     * @param SalesDocumentLine[] $lines
     *
     * @return string
     */
    public function renderSalesForm(SalesDocument $model, array $lines): string
    {
        $url = empty($model->id()) ? $this->url() : $model->url();

        return '<div id="salesFormHeader">' . SalesHeaderHTML::render($model) . '</div>'
            . '<div id="salesFormLines">' . SalesLineHTML::render($lines, $model) . '</div>'
            . '<div id="salesFormFooter">' . SalesFooterHTML::render($model) . '</div>'
            . SalesModalHTML::render($model, $url);
    }

    public function series(string $type = ''): array
    {
        if (empty($type)) {
            return Series::all();
        }

        $list = [];
        foreach (Series::all() as $serie) {
            if ($serie->tipo == $type) {
                $list[] = $serie;
            }
        }

        return $list;
    }

    protected function autocompleteProductAction(): bool
    {
        $this->setTemplate(false);

        $list = [];
        $variante = new Variante();
        $query = (string)$this->request->queryOrInput('term');
        $where = [
            Where::eq('p.bloqueado', 0),
            Where::eq('p.sevende', 1)
        ];
        foreach ($variante->codeModelSearch($query, 'referencia', $where) as $value) {
            $list[] = [
                'key' => Tools::fixHtml($value->code),
                'value' => Tools::fixHtml($value->description)
            ];
        }

        if (empty($list)) {
            $list[] = ['key' => null, 'value' => Tools::trans('no-data')];
        }

        $this->response->json($list);
        return false;
    }

    protected function createViews()
    {
        $this->setTabsPosition('top');
        $this->createViewsDoc();
        $this->createViewDocFiles();
        $this->createViewLogAudit();
    }

    protected function createViewsDoc(): void
    {
        $pageData = $this->getPageData();
        $this->addHtmlView(static::MAIN_VIEW_NAME, static::MAIN_VIEW_TEMPLATE, $this->getModelClassName(), $pageData['title'], 'fa-solid fa-file');

        $route = Tools::config('route');
        AssetManager::addCss($route . '/node_modules/jquery-ui-dist/jquery-ui.min.css', 2);
        AssetManager::addJs($route . '/node_modules/jquery-ui-dist/jquery-ui.min.js', 2);
        AssetManager::addJs($route . '/Dinamic/Assets/JS/WidgetAutocomplete.js');
        AssetManager::addJs($route . '/Dinamic/Assets/JS/ModalListSearch.js');

        // sugerencias del campo ciudad
        AssetManager::addJs($route . '/Dinamic/Assets/JS/DocumentCitySearch.js');

        SalesHeaderHTML::assets();
        SalesLineHTML::assets();
        SalesFooterHTML::assets();
        SalesModalHTML::assets();
    }

    protected function deleteDocAction(): bool
    {
        $this->setTemplate(false);

        // comprobamos los permisos
        if (false === $this->permissions->allowDelete) {
            Tools::log()->warning('not-allowed-delete');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        // comprobamos el token del formulario para evitar CSRF
        if (false === $this->validateFormToken()) {
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        $model = $this->getModel();
        if (false === $model->delete()) {
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        $this->sendJsonWithLogs(['ok' => true, 'newurl' => $model->url('list')]);
        return false;
    }

    /**
     * @param string $action
     *
     * @return bool
     */
    protected function execPreviousAction($action)
    {
        // control de acceso: si se opera (o exporta) sobre un documento existente
        // que no pertenece al usuario, denegamos. Evita el acceso por código directo.
        $code = $this->request->queryOrInput('code');
        if (
            false === empty($action) && false === empty($code)
            && false === $this->checkOwnerData($this->getModel())
        ) {
            $this->setTemplate(false);
            Tools::log()->warning('access-denied');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        // control de acceso: el cliente y las direcciones llegan en los datos del formulario,
        // y un usuario limitado a sus clientes no puede elegir los de otro agente
        $formData = json_decode((string)$this->request->input('data', ''), true);
        if (
            false === empty($action) && is_array($formData)
            && false === $this->subjectAllowed($this->getModel(), $formData)
        ) {
            $this->setTemplate(false);
            Tools::log()->warning('access-denied');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        switch ($action) {
            case 'add-file':
                return $this->addFileAction();

            case 'autocomplete-product':
                return $this->autocompleteProductAction();

            case 'add-product':
            case 'fast-line':
            case 'fast-product':
            case 'new-line':
            case 'recalculate':
            case 'rm-line':
            case 'set-customer':
                return $this->recalculateAction(true);

            case 'delete-doc':
                return $this->deleteDocAction();

            case 'create-customer':
                return $this->createCustomerAction();

            case 'create-product':
                return $this->createProductAction();

            case 'delete-file':
                return $this->deleteFileAction();

            case 'edit-file':
                return $this->editFileAction();

            case 'find-city':
                return $this->findCityAction();

            case 'find-customer':
                return $this->findCustomerAction();

            case 'find-customer-list':
                return $this->findCustomerListAction();

            case 'find-product':
                return $this->findProductAction();

            case 'find-zip-code':
                return $this->findZipCodeAction();

            case 'recalculate-line':
                return $this->recalculateAction(false);

            case 'save-doc':
                if ($this->validateDocFormToken()) {
                    $this->saveDocAction();
                }
                return false;

            case 'save-paid':
                return $this->validateDocFormToken() && $this->savePaidAction();

            case 'save-status':
                return $this->validateDocFormToken() && $this->saveStatusAction();

            case 'sort-files':
                return $this->sortFilesAction();

            case 'unlink-file':
                return $this->unlinkFileAction();
        }

        return parent::execPreviousAction($action);
    }

    protected function createCustomerAction(): bool
    {
        $this->setTemplate(false);

        if (false === $this->canCreateCustomer()) {
            Tools::log()->warning('not-allowed-modify');
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        if (false === $this->validateFormToken()) {
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        $formData = json_decode($this->request->input('data'), true);
        if (false === is_array($formData)) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        foreach (['newcustomer_nombre', 'newcustomer_direccion', 'newcustomer_ciudad', 'newcustomer_provincia'] as $field) {
            if (false === is_string($formData[$field] ?? null) || trim($formData[$field]) === '') {
                Tools::log()->warning('invalid-request');
                $this->sendJsonWithLogs($this->emptySalesResponse());
                return false;
            }

            $formData[$field] = trim($formData[$field]);
        }

        $countryCode = is_string($formData['newcustomer_codpais'] ?? null) ? $formData['newcustomer_codpais'] : '';
        if (empty($countryCode) || false === Paises::get($countryCode)->exists()) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        // si el cifnif ya existe en otro cliente avisamos, pero permitimos crearlo igualmente
        $cifnif = trim($formData['newcustomer_cifnif'] ?? '');
        $confirmed = ($formData['newcustomer_cifnif_confirmed'] ?? '') === '1';
        if ($cifnif !== '' && false === $confirmed) {
            $duplicated = $this->findCustomersByCifnif($cifnif);
            if (false === empty($duplicated)) {
                $response = $this->emptySalesResponse();
                $response['duplicatedCifnif'] = true;
                $response['duplicatedCifnifMessage'] = Tools::trans('duplicated-cifnif-customer', [
                    '%cifnif%' => $cifnif,
                    '%customers%' => implode(', ', $duplicated)
                ]);
                $this->sendJsonWithLogs($response);
                return false;
            }
        }

        $customer = new Cliente();
        $customer->cifnif = $cifnif;
        $customer->codagente = $this->user->codagente;
        $customer->email = $formData['newcustomer_email'] ?? '';
        $customer->nombre = $formData['newcustomer_nombre'] ?? '';
        $customer->telefono1 = $formData['newcustomer_telefono'] ?? '';

        $this->db()->beginTransaction();
        try {
            if (false === $customer->save()) {
                $this->db()->rollback();
                $this->sendJsonWithLogs($this->emptySalesResponse());
                return false;
            }

            $address = $customer->getDefaultAddress();
            $address->cifnif = $customer->cifnif;
            $address->ciudad = $formData['newcustomer_ciudad'] ?? '';
            $address->codpais = $countryCode;
            $address->codpostal = $formData['newcustomer_codpostal'] ?? '';
            $address->direccion = $formData['newcustomer_direccion'] ?? '';
            $address->provincia = $formData['newcustomer_provincia'] ?? '';
            if (false === $address->save()) {
                $this->db()->rollback();
                $this->sendJsonWithLogs($this->emptySalesResponse());
                return false;
            }

            $this->db()->commit();
        } catch (Throwable $e) {
            $this->db()->rollback();
            Tools::log()->error($e->getMessage());
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        $formData['action'] = 'set-customer';
        $formData['codcliente'] = $customer->codcliente;

        $model = $this->getModel();
        $lines = $model->getLines();
        SalesHeaderHTML::apply($model, $formData);
        SalesFooterHTML::apply($model, $formData);
        SalesLineHTML::apply($model, $lines, $formData);
        Calculator::calculate($model, $lines, false);

        $this->sendJsonWithLogs([
            'customerCreated' => true,
            'footer' => SalesFooterHTML::render($model),
            'header' => SalesHeaderHTML::render($model),
            'lines' => SalesLineHTML::render($lines, $model),
            'linesMap' => [],
            'multireqtoken' => $this->multiRequestProtection->newToken(),
            'products' => '',
        ]);
        return false;
    }

    /**
     * Crea un producto desde el modal de productos y lo añade como nueva línea del documento.
     */
    protected function createProductAction(): bool
    {
        $this->setTemplate(false);

        if (false === $this->user->can('EditProducto', 'update')) {
            Tools::log()->warning('not-allowed-modify');
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        if (false === $this->validateFormToken()) {
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        $formData = json_decode($this->request->input('data'), true);
        if (false === is_array($formData)) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        $fields = [];
        foreach (['descripcion', 'referencia', 'codimpuesto', 'codfamilia', 'codfabricante'] as $field) {
            $value = $formData['newproduct_' . $field] ?? '';
            if (false === is_string($value)) {
                Tools::log()->warning('invalid-request');
                $this->sendJsonWithLogs($this->emptySalesResponse());
                return false;
            }

            $fields[$field] = trim($value);
        }

        $prices = [];
        foreach (['coste', 'precio'] as $field) {
            $value = $formData['newproduct_' . $field] ?? '';
            if ($value === '' || $value === null) {
                $prices[$field] = 0.0;
                continue;
            }

            if (false === is_numeric($value) || (float)$value < 0) {
                Tools::log()->warning('invalid-request');
                $this->sendJsonWithLogs($this->emptySalesResponse());
                return false;
            }

            $prices[$field] = (float)$value;
        }

        if (
            $fields['descripcion'] === ''
            || $fields['codimpuesto'] === '' || false === Impuestos::get($fields['codimpuesto'])->exists()
            || ($fields['codfamilia'] !== '' && false === Familias::get($fields['codfamilia'])->exists())
            || ($fields['codfabricante'] !== '' && false === Fabricantes::get($fields['codfabricante'])->exists())
        ) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        $product = new Producto();
        $product->codfabricante = $fields['codfabricante'] === '' ? null : $fields['codfabricante'];
        $product->codfamilia = $fields['codfamilia'] === '' ? null : $fields['codfamilia'];
        $product->codimpuesto = $fields['codimpuesto'];
        $product->descripcion = $fields['descripcion'];
        $product->precio = $prices['precio'];
        $product->referencia = $fields['referencia'];

        $this->db()->beginTransaction();
        try {
            if (false === $product->save() || false === $this->saveNewProductCost($product, $prices['coste'])) {
                $this->db()->rollback();
                $this->sendJsonWithLogs($this->emptySalesResponse());
                return false;
            }

            $this->db()->commit();
        } catch (Throwable $e) {
            $this->db()->rollback();
            Tools::log()->error($e->getMessage());
            $this->sendJsonWithLogs($this->emptySalesResponse());
            return false;
        }

        // añadimos el nuevo producto al documento
        $formData['action'] = 'add-product';
        $formData['selectedLine'] = $product->referencia;

        $model = $this->getModel();
        $lines = $model->getLines();
        SalesHeaderHTML::apply($model, $formData);
        SalesFooterHTML::apply($model, $formData);
        SalesLineHTML::apply($model, $lines, $formData);
        Calculator::calculate($model, $lines, false);

        $this->sendJsonWithLogs([
            'productCreated' => true,
            'footer' => SalesFooterHTML::render($model),
            'header' => SalesHeaderHTML::render($model),
            'lines' => SalesLineHTML::render($lines, $model),
            'linesMap' => [],
            'multireqtoken' => $this->multiRequestProtection->newToken(),
            'products' => '',
        ]);
        return false;
    }

    private function canCreateCustomer(): bool
    {
        if (false === $this->user->can('EditCliente', 'update')) {
            return false;
        }

        if ($this->user->admin || false === empty($this->user->codagente)) {
            return true;
        }

        foreach (RoleAccess::allFromUser($this->user->nick, 'EditCliente') as $access) {
            if (false === $access->onlyownerdata) {
                return true;
            }
        }

        return false;
    }

    /** Devuelve los clientes que ya tienen este cifnif, como 'código - nombre'. */
    private function findCustomersByCifnif(string $cifnif): array
    {
        $names = [];
        $where = [Where::eq('cifnif', $cifnif)];
        foreach (Cliente::all($where, ['LOWER(nombre)' => 'ASC'], 0, 5) as $customer) {
            $names[] = $customer->codcliente . ' - ' . $customer->nombre;
        }

        return $names;
    }

    protected function exportAction()
    {
        if (false === $this->permissions->allowExport) {
            Tools::log()->warning('no-print-permission');
            return;
        }

        // sin documento no hay nada que exportar
        $model = $this->views[static::MAIN_VIEW_NAME]->model;
        if (empty($model->id())) {
            Tools::log()->warning('record-not-found');
            return;
        }

        $this->setTemplate(false);

        $subjectLang = $model->getSubject()->langcode;
        $requestLang = $this->request->input('langcode');
        $langCode = $requestLang ?? $subjectLang ?? '';

        $this->exportManager->newDoc(
            $this->request->queryOrInput('option', ''),
            $this->title,
            (int)$this->request->input('idformat', ''),
            $langCode
        );
        $this->exportManager->addBusinessDocPage($model);
        $this->exportManager->show($this->response);
    }

    /**
     * Devuelve las ciudades que coinciden con el texto indicado,
     * para sugerirlas en el campo ciudad del documento.
     */
    protected function findCityAction(): bool
    {
        $this->setTemplate(false);
        $this->response->json(Ciudad::findNames((string)$this->request->queryOrInput('query', '')));
        return false;
    }

    protected function findCustomerAction(): bool
    {
        $this->setTemplate(false);

        $where = [];
        if ($this->onlyOwnCustomers()) {
            // Mantener alineado con OwnerDataTrait/getOwnerFilter si Cliente añade más criterios de propiedad.
            $where[] = Where::eq('codagente', $this->user->codagente);
            $where[] = Where::isNotNull('codagente');
        }

        $list = [];
        $customer = new Cliente();
        $term = $this->request->queryOrInput('term');
        foreach ($customer->codeModelSearch($term, '', $where) as $item) {
            $list[$item->code] = $item->code . ' | ' . Tools::fixHtml($item->description);
        }
        $this->response->json($list);
        return false;
    }

    /**
     * Devuelve las filas del modal de clientes que coinciden con la búsqueda.
     */
    protected function findCustomerListAction(): bool
    {
        $this->setTemplate(false);
        $query = (string)$this->request->queryOrInput('query', '');
        $this->response->json(['html' => SalesModalHTML::renderCustomerList($query)]);
        return false;
    }

    protected function findProductAction(): bool
    {
        $this->setTemplate(false);
        $model = $this->getModel();
        $formData = json_decode($this->request->input('data'), true) ?? [];
        SalesHeaderHTML::apply($model, $formData);
        SalesFooterHTML::apply($model, $formData);
        SalesModalHTML::apply($model, $formData);
        $content = [
            'header' => '',
            'lines' => '',
            'linesMap' => [],
            'footer' => '',
            'products' => SalesModalHTML::renderProductList()
        ];
        $this->sendJsonWithLogs($content);
        return false;
    }

    /**
     * Devuelve las ciudades y provincias del código postal indicado,
     * para rellenar la dirección al crear un cliente.
     */
    protected function findZipCodeAction(): bool
    {
        $this->setTemplate(false);
        $this->response->json(CodigoPostal::findPlaces(
            (string)$this->request->queryOrInput('codpostal', ''),
            (string)$this->request->queryOrInput('codpais', '')
        ));
        return false;
    }

    /**
     * @param string $viewName
     * @param BaseView $view
     */
    protected function loadData($viewName, $view)
    {
        $code = $this->request->queryOrInput('code');

        switch ($viewName) {
            case 'docfiles':
                $this->loadDataDocFiles($view, $this->getModelClassName(), $code);
                break;

            case 'ListLogMessage':
                $this->loadDataLogAudit($view, $this->getModelClassName(), $code);
                break;

            case static::MAIN_VIEW_NAME:
                if (empty($code)) {
                    $this->getModel(true);
                    break;
                }

                $view->loadData($code);

                // ¿el usuario puede acceder a este documento? si no, se interrumpe la petición
                $this->assertOwnerData($view->model);

                // data not found?
                $action = $this->request->input('action', '');
                if ('' === $action && empty($view->model->primaryColumnValue())) {
                    Tools::log()->warning('record-not-found');
                    break;
                }

                $this->title .= ' ' . $view->model->primaryDescription();
                $view->settings['btnPrint'] = true;
                $view->addButton([
                    'action' => 'CopyModel?model=' . $this->getModelClassName() . '&code=' . $view->model->primaryColumnValue(),
                    'icon' => 'fa-solid fa-cut',
                    'label' => 'copy',
                    'type' => 'link'
                ]);
                break;
        }
    }

    protected function recalculateAction(bool $renderLines): bool
    {
        $this->setTemplate(false);
        $model = $this->getModel();
        $lines = $model->getLines();
        $formData = json_decode($this->request->input('data'), true) ?? [];
        SalesHeaderHTML::apply($model, $formData);
        SalesFooterHTML::apply($model, $formData);
        SalesLineHTML::apply($model, $lines, $formData);
        Calculator::calculate($model, $lines, false);

        $content = [
            'header' => SalesHeaderHTML::render($model),
            'lines' => $renderLines ? SalesLineHTML::render($lines, $model) : '',
            'linesMap' => $renderLines ? [] : SalesLineHTML::map($lines, $model),
            'footer' => SalesFooterHTML::render($model),
            'products' => '',
        ];
        $this->sendJsonWithLogs($content);
        return false;
    }

    protected function saveDocAction(bool $sendOk = true): bool
    {
        $this->setTemplate(false);

        // comprobamos los permisos
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-modify');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        $model = $this->getModel();

        // si los datos del formulario no llegan o no son JSON válido (petición truncada,
        // límites post_max_size / max_input_vars), rechazamos en lugar de guardar en blanco
        $formData = json_decode($this->request->input('data'), true);
        if (false === is_array($formData)) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        // bloqueo optimista: si el estado del documento ha cambiado desde que se cargó el formulario,
        // rechazamos para no borrar líneas a partir de un formulario obsoleto (tarea 4673)
        if (isset($formData['idestado']) && (int)$formData['idestado'] !== (int)$model->idestado) {
            Tools::log()->warning('document-state-changed');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        $this->db()->beginTransaction();

        SalesHeaderHTML::apply($model, $formData);
        SalesFooterHTML::apply($model, $formData);

        if (false === $model->save()) {
            $this->db()->rollback();
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        $lines = $model->getLines();
        SalesLineHTML::apply($model, $lines, $formData);
        Calculator::calculate($model, $lines, false);

        foreach ($lines as $line) {
            if (false === $line->save()) {
                $this->db()->rollback();
                $this->sendJsonWithLogs(['ok' => false]);
                return false;
            }
        }

        // remove missing lines
        foreach ($model->getLines() as $oldLine) {
            if (in_array($oldLine->idlinea, SalesLineHTML::getDeletedLines()) && false === $oldLine->delete()) {
                $this->db()->rollback();
                $this->sendJsonWithLogs(['ok' => false]);
                return false;
            }
        }

        $lines = $model->getLines();
        if (false === Calculator::calculate($model, $lines, true)) {
            $this->db()->rollback();
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        $this->db()->commit();

        if ($sendOk) {
            $this->sendJsonWithLogs(['ok' => true, 'newurl' => $model->url() . '&action=save-ok']);
        }
        return true;
    }

    /**
     * Guarda el precio de coste del producto recién creado en sus variantes.
     */
    protected function saveNewProductCost(Producto $product, float $cost): bool
    {
        if ($cost <= 0) {
            return true;
        }

        foreach ($product->getVariants() as $variant) {
            $variant->coste = $cost;
            if (false === $variant->save()) {
                return false;
            }
        }

        return true;
    }

    protected function savePaidAction(): bool
    {
        $this->setTemplate(false);

        // comprobamos los permisos
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-modify');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        // guardamos el documento
        if ($this->getModel()->editable && false === $this->saveDocAction()) {
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        // cargamos el modelo actualizado y los datos del form
        $model = $this->getModel();
        $formData = json_decode($this->request->input('data'), true);
        if (false === is_array($formData)) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        // si la factura es de 0 €, la marcamos como pagada
        if (empty($model->total) && $model->hasColumn('pagada')) {
            $model->pagada = (bool)$formData['paid-status'];
            $model->save();
            $this->sendJsonWithLogs(['ok' => true, 'newurl' => $model->url() . '&action=save-ok']);
            return false;
        }

        // comprobamos si tiene recibos
        $receipts = $model->getReceipts();
        if (empty($receipts)) {
            Tools::log()->warning('invoice-has-no-receipts');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        // marcamos los recibos como pagados, eso marca la factura como pagada
        foreach ($receipts as $receipt) {
            $receipt->nick = $this->user->nick;
            // si no está pagado, actualizamos fechapago y codpago
            if (false == $receipt->pagado) {
                $receipt->fechapago = $formData['paid-date-modal'] ?? Tools::date();
                $receipt->codpago = $formData['paid-payment-modal'] ?? $model->codpago;
            }
            $receipt->pagado = (bool)$formData['paid-status'];
            if (false === $receipt->save()) {
                $this->sendJsonWithLogs(['ok' => false]);
                return false;
            }
        }

        $this->sendJsonWithLogs(['ok' => true, 'newurl' => $model->url() . '&action=save-ok']);
        return false;
    }

    protected function saveStatusAction(): bool
    {
        $this->setTemplate(false);

        // comprobamos los permisos
        if (false === $this->permissions->allowUpdate) {
            Tools::log()->warning('not-allowed-modify');
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        if ($this->getModel()->editable && false === $this->saveDocAction(false)) {
            return false;
        }

        $this->db()->beginTransaction();

        $model = $this->getModel();
        $model->idestado = (int)$this->request->input('selectedLine');

        try {
            if (false === $model->save()) {
                $this->db()->rollback();
                $this->sendJsonWithLogs(['ok' => false]);
                return false;
            }
        } catch (Throwable $e) {
            $this->db()->rollback();
            Tools::log()->error($e->getMessage());
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        $this->db()->commit();
        $this->sendJsonWithLogs(['ok' => true, 'newurl' => $model->url() . '&action=save-ok']);
        return false;
    }

    /**
     * Indica si el cliente o el contacto es del agente del usuario.
     *
     * @param Cliente|Contacto $subject
     */
    private function isOwnSubject($subject): bool
    {
        return false === empty($this->user->codagente) && $subject->codagente === $this->user->codagente;
    }

    /**
     * Indica si el usuario solo puede usar los clientes de su agente: tiene "solo datos propios"
     * en esta página y ningún rol le deja ver todos los clientes.
     */
    private function onlyOwnCustomers(): bool
    {
        if (false === $this->permissions->onlyOwnerData) {
            return false;
        }

        foreach (RoleAccess::allFromUser($this->user->nick, 'EditCliente') as $access) {
            if (false === $access->onlyownerdata) {
                return false;
            }
        }

        return true;
    }

    /**
     * Comprueba que el cliente y las direcciones que llegan del formulario son del usuario,
     * si está limitado a sus clientes. Los que ya tiene el documento no se comprueban:
     * el acceso al documento se controla aparte.
     */
    private function subjectAllowed(SalesDocument $model, array $formData): bool
    {
        if (false === $this->onlyOwnCustomers()) {
            return true;
        }

        $codcliente = (string)($formData['codcliente'] ?? '');
        if ('' !== $codcliente && $codcliente !== (string)$model->codcliente) {
            $cliente = new Cliente();
            if ($cliente->load($codcliente) && false === $this->isOwnSubject($cliente)) {
                return false;
            }
        }

        // clientes ya validados: el del documento y el del formulario
        $allowed = array_filter([(string)$model->codcliente, $codcliente]);
        foreach (['idcontactofact', 'idcontactoenv'] as $field) {
            $idcontacto = (string)($formData[$field] ?? '');
            $contacto = new Contacto();
            if ('' === $idcontacto || $idcontacto === (string)$model->{$field} || false === $contacto->load($idcontacto)) {
                continue;
            }

            // una dirección de un cliente ya validado
            if (in_array((string)$contacto->codcliente, $allowed, true)) {
                continue;
            }

            // si la dirección es de otro cliente, manda el cliente; si no tiene, el contacto
            $owner = $contacto;
            $cliente = new Cliente();
            if (false === empty($contacto->codcliente) && $cliente->load($contacto->codcliente)) {
                $owner = $cliente;
            }
            if (false === $this->isOwnSubject($owner)) {
                return false;
            }
        }

        return true;
    }

    private function emptySalesResponse(): array
    {
        return [
            'customerCreated' => false,
            'productCreated' => false,
            'footer' => '',
            'header' => '',
            'lines' => '',
            'linesMap' => [],
            'multireqtoken' => $this->multiRequestProtection->newToken(),
            'products' => '',
        ];
    }

    /**
     * Comprueba el token del formulario antes de guardar el documento, para evitar CSRF
     * y peticiones duplicadas. Si no es válido, responde con el error en JSON.
     *
     * Se comprueba aquí y no dentro de saveDocAction() porque savePaidAction() y
     * saveStatusAction() también llaman a saveDocAction() y el token solo se puede usar una vez.
     *
     * @return bool
     */
    private function validateDocFormToken(): bool
    {
        if ($this->validateFormToken()) {
            return true;
        }

        $this->setTemplate(false);
        $this->sendJsonWithLogs(['ok' => false]);
        return false;
    }

    private function sendJsonWithLogs(array $data): void
    {
        $messages = array_merge(
            Tools::log()::read('master', $this->logLevels),
            $this->humanizeDatabaseMessages(Tools::log()::read('database', $this->logLevels))
        );

        if (($data['ok'] ?? null) === false && empty($messages)) {
            Tools::log()->error('record-save-error');
            $messages = Tools::log()::read('master', $this->logLevels);
        }

        $data['messages'] = $messages;
        $this->response->json($data);
    }

    private function humanizeDatabaseMessages(array $messages): array
    {
        $model = $this->getModel();
        foreach ($messages as &$item) {
            // la consulta SQL puede contener datos del documento y no es necesaria en la interfaz
            unset($item['context']);

            $message = $item['message'] ?? '';
            if (false !== stripos($message, 'uniq_codigo_')) {
                $item['message'] = $this->translateDuplicateMessage(
                    'document-code-already-exists',
                    '%code%',
                    $model->codigo
                );
            } elseif (preg_match('/uniq_(number|numero)_/i', $message)) {
                $item['message'] = $this->translateDuplicateMessage(
                    'document-number-already-exists',
                    '%number%',
                    $model->numero
                );
            } elseif (
                preg_match('/duplicate (entry|key value)/i', $message)
                || false !== stripos($message, 'SQLSTATE[23505]')
            ) {
                $item['message'] = Tools::trans('record-already-exists');
            }
        }
        unset($item);

        return $messages;
    }

    private function translateDuplicateMessage(string $key, string $parameter, $value): string
    {
        $message = Tools::trans($key, [$parameter => $value]);
        return $message === $key ? Tools::trans('record-already-exists') . ': ' . $value : $message;
    }
}
