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
use FacturaScripts\Core\Model\Base\BusinessDocumentLine;
use FacturaScripts\Core\Model\Base\PurchaseDocument;
use FacturaScripts\Core\Model\CodeModel;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Lib\AssetManager;
use FacturaScripts\Dinamic\Model\Ciudad;
use FacturaScripts\Dinamic\Model\CodigoPostal;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\ProductoProveedor;
use FacturaScripts\Dinamic\Model\Proveedor;
use FacturaScripts\Dinamic\Model\Variante;
use Throwable;

/**
 * Description of PurchasesController
 *
 * @author Carlos Garcia Gomez           <carlos@facturascripts.com>
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 */
abstract class PurchasesController extends PanelController
{
    use DocFilesTrait;
    use LogAuditTrait;

    const MAIN_VIEW_NAME = 'main';
    const MAIN_VIEW_TEMPLATE = 'Tab/PurchasesDocument';

    /** @var array */
    private $logLevels = ['critical', 'error', 'info', 'notice', 'warning'];

    abstract public function getModelClassName();

    public function getModel(bool $reload = false): PurchaseDocument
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
            PurchasesHeaderHTML::apply($this->views[static::MAIN_VIEW_NAME]->model, $formData);
            return $this->views[static::MAIN_VIEW_NAME]->model;
        }

        // existing record
        $this->views[static::MAIN_VIEW_NAME]->model->load($code);
        return $this->views[static::MAIN_VIEW_NAME]->model;
    }

    /**
     * @param PurchaseDocument $model
     * @param BusinessDocumentLine[] $lines
     *
     * @return string
     */
    public function renderPurchasesForm(PurchaseDocument $model, array $lines): string
    {
        $url = empty($model->id()) ? $this->url() : $model->url();

        return '<div id="purchasesFormHeader">' . PurchasesHeaderHTML::render($model) . '</div>'
            . '<div id="purchasesFormLines">' . PurchasesLineHTML::render($lines, $model) . '</div>'
            . '<div id="purchasesFormFooter">' . PurchasesFooterHTML::render($model) . '</div>'
            . PurchasesModalHTML::render($model, $url);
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

        $query = (string)$this->request->queryOrInput('term');
        $codproveedor = (string)$this->request->input('codproveedor', '');

        // primero las coincidencias con la referencia del proveedor
        $list = $this->autocompleteSupplierReference($query, $codproveedor);

        $variante = new Variante();
        $where = [
            Where::eq('p.bloqueado', 0),
            Where::eq('p.secompra', 1)
        ];
        foreach ($variante->codeModelSearch($query, 'referencia', $where) as $value) {
            $key = Tools::fixHtml($value->code);
            if (isset($list[$key])) {
                continue;
            }

            $list[$key] = [
                'key' => $key,
                'value' => Tools::fixHtml($value->description)
            ];
        }

        if (empty($list)) {
            $list[] = ['key' => null, 'value' => Tools::trans('no-data')];
        }

        $this->response->json(array_values($list));
        return false;
    }

    /**
     * Devuelve las variantes cuya referencia del proveedor coincide con la búsqueda,
     * indexadas por la referencia de la variante.
     */
    protected function autocompleteSupplierReference(string $query, string $codproveedor): array
    {
        $find = Tools::noHtml(mb_strtolower(trim($query), 'UTF8'));
        if ($find === '') {
            return [];
        }

        $where = [
            Where::like('LOWER(pp.refproveedor)', $find),
            Where::eq('p.bloqueado', 0),
            Where::eq('p.secompra', 1)
        ];
        if ($codproveedor !== '') {
            $where[] = Where::eq('pp.codproveedor', $codproveedor);
        }

        // traemos la descripción y los atributos en la misma consulta para no cargar cada variante
        $sql = 'SELECT DISTINCT pp.referencia, pp.refproveedor, p.descripcion,'
            . ' v.idatributovalor1, v.idatributovalor2, v.idatributovalor3, v.idatributovalor4'
            . ' FROM productosprov pp'
            . ' INNER JOIN variantes v ON v.referencia = pp.referencia'
            . ' INNER JOIN productos p ON p.idproducto = v.idproducto'
            . Where::multiSqlLegacy($where)
            . ' ORDER BY pp.refproveedor ASC';

        $list = [];
        foreach ($this->dataBase->selectLimit($sql, CodeModel::getLimit()) as $row) {
            $key = Tools::fixHtml($row['referencia']);
            if (isset($list[$key])) {
                continue;
            }

            // igual que Variante::description(), pero sin consultar el producto
            $variante = new Variante($row);
            $attributes = $variante->description(true);
            $description = Tools::fixHtml(empty($attributes) ? $row['descripcion'] : $row['descripcion'] . "\n" . $attributes);
            $list[$key] = ['key' => $key, 'value' => $description];

            // la referencia del proveedor va aparte, para mostrarla junto a la del producto
            if ($row['refproveedor'] !== $row['referencia']) {
                $list[$key]['refproveedor'] = Tools::fixHtml($row['refproveedor']);
            }
        }

        return $list;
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

        // avisa si el numproveedor ya lo usa otro documento del mismo proveedor
        AssetManager::addCss($route . '/Dinamic/Assets/CSS/TooltipWarning.css');
        AssetManager::addJs($route . '/Dinamic/Assets/JS/CheckDuplicatedNumProveedor.js');

        // sugerencias del campo ciudad
        AssetManager::addJs($route . '/Dinamic/Assets/JS/DocumentCitySearch.js');

        PurchasesHeaderHTML::assets();
        PurchasesLineHTML::assets();
        PurchasesFooterHTML::assets();
        PurchasesModalHTML::assets();
    }

    /**
     * Devuelve, en json, los documentos del mismo tipo y proveedor que ya usan
     * este numproveedor. Solo avisa, no impide guardar.
     */
    protected function checkNumProveedorAction(): bool
    {
        $this->setTemplate(false);

        $numproveedor = trim($this->request->input('numproveedor', ''));
        $codproveedor = $this->request->input('codproveedor', '');
        if (empty($numproveedor) || empty($codproveedor)) {
            $this->response->json(['duplicated' => false, 'message' => '']);
            return false;
        }

        $model = $this->getModel();
        $where = [
            Where::eq('codproveedor', $codproveedor),
            Where::eq('numproveedor', $numproveedor)
        ];

        // excluimos el propio documento, si ya está guardado
        $code = $this->request->input('code');
        if (false === empty($code)) {
            $where[] = Where::notEq($model->primaryColumn(), $code);
        }

        $codes = [];
        foreach ($model::all($where, ['fecha' => 'DESC'], 0, 5) as $doc) {
            $codes[] = $doc->codigo;
        }

        $this->response->json([
            'duplicated' => false === empty($codes),
            'message' => empty($codes) ? '' : Tools::trans('duplicated-numsupplier', [
                '%numsupplier%' => $numproveedor,
                '%documents%' => implode(', ', $codes)
            ])
        ]);

        return false;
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
            case 'set-supplier':
                return $this->recalculateAction(true);

            case 'check-numproveedor':
                return $this->checkNumProveedorAction();

            case 'create-product':
                return $this->createProductAction();

            case 'create-supplier':
                return $this->createSupplierAction();

            case 'delete-doc':
                return $this->deleteDocAction();

            case 'delete-file':
                return $this->deleteFileAction();

            case 'edit-file':
                return $this->editFileAction();

            case 'find-supplier':
                return $this->findSupplierAction();

            case 'find-supplier-list':
                return $this->findSupplierListAction();

            case 'find-city':
                return $this->findCityAction();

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

    /**
     * Crea un producto desde el modal de productos y lo añade como nueva línea del documento.
     * Si el documento tiene proveedor, guarda también su referencia y su precio para ese proveedor.
     */
    protected function createProductAction(): bool
    {
        $this->setTemplate(false);

        if (false === $this->user->can('EditProducto', 'update')) {
            Tools::log()->warning('not-allowed-modify');
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        if (false === $this->validateFormToken()) {
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        $formData = json_decode($this->request->input('data'), true);
        if (false === is_array($formData)) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        $fields = [];
        foreach (['descripcion', 'referencia', 'refproveedor', 'codimpuesto', 'codfamilia', 'codfabricante'] as $field) {
            $value = $formData['newproduct_' . $field] ?? '';
            if (false === is_string($value)) {
                Tools::log()->warning('invalid-request');
                $this->sendJsonWithLogs($this->emptyPurchasesResponse());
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
                $this->sendJsonWithLogs($this->emptyPurchasesResponse());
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
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        // aplicamos los datos del formulario para conocer el proveedor y la divisa del documento
        $model = $this->getModel();
        $lines = $model->getLines();
        PurchasesHeaderHTML::apply($model, $formData);
        PurchasesFooterHTML::apply($model, $formData);

        $product = new Producto();
        $product->codfabricante = $fields['codfabricante'] === '' ? null : $fields['codfabricante'];
        $product->codfamilia = $fields['codfamilia'] === '' ? null : $fields['codfamilia'];
        $product->codimpuesto = $fields['codimpuesto'];
        $product->descripcion = $fields['descripcion'];
        $product->precio = $prices['precio'];
        $product->referencia = $fields['referencia'];

        $this->db()->beginTransaction();
        try {
            if (false === $product->save() || false === $this->saveNewProductCost($product, $model, $fields, $prices)) {
                $this->db()->rollback();
                $this->sendJsonWithLogs($this->emptyPurchasesResponse());
                return false;
            }

            $this->db()->commit();
        } catch (Throwable $e) {
            $this->db()->rollback();
            Tools::log()->error($e->getMessage());
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        // añadimos el nuevo producto al documento
        $formData['action'] = 'add-product';
        $formData['selectedLine'] = $product->referencia;
        PurchasesLineHTML::apply($model, $lines, $formData);
        Calculator::calculate($model, $lines, false);

        $this->sendJsonWithLogs([
            'productCreated' => true,
            'footer' => PurchasesFooterHTML::render($model),
            'header' => PurchasesHeaderHTML::render($model),
            'lines' => PurchasesLineHTML::render($lines, $model),
            'linesMap' => [],
            'multireqtoken' => $this->multiRequestProtection->newToken(),
            'products' => '',
        ]);
        return false;
    }

    protected function createSupplierAction(): bool
    {
        $this->setTemplate(false);

        if (false === $this->user->can('EditProveedor', 'update')) {
            Tools::log()->warning('not-allowed-modify');
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        if (false === $this->validateFormToken()) {
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        $formData = json_decode($this->request->input('data'), true);
        if (false === is_array($formData)) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        foreach (['newsupplier_nombre', 'newsupplier_direccion', 'newsupplier_ciudad', 'newsupplier_provincia'] as $field) {
            if (false === is_string($formData[$field] ?? null) || trim($formData[$field]) === '') {
                Tools::log()->warning('invalid-request');
                $this->sendJsonWithLogs($this->emptyPurchasesResponse());
                return false;
            }

            $formData[$field] = trim($formData[$field]);
        }

        $countryCode = is_string($formData['newsupplier_codpais'] ?? null) ? $formData['newsupplier_codpais'] : '';
        if (empty($countryCode) || false === Paises::get($countryCode)->exists()) {
            Tools::log()->warning('invalid-request');
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        // si el cifnif ya existe en otro proveedor avisamos, pero permitimos crearlo igualmente
        $cifnif = trim($formData['newsupplier_cifnif'] ?? '');
        $confirmed = ($formData['newsupplier_cifnif_confirmed'] ?? '') === '1';
        if ($cifnif !== '' && false === $confirmed) {
            $duplicated = $this->findSuppliersByCifnif($cifnif);
            if (false === empty($duplicated)) {
                $response = $this->emptyPurchasesResponse();
                $response['duplicatedCifnif'] = true;
                $response['duplicatedCifnifMessage'] = Tools::trans('duplicated-cifnif-supplier', [
                    '%cifnif%' => $cifnif,
                    '%suppliers%' => implode(', ', $duplicated)
                ]);
                $this->sendJsonWithLogs($response);
                return false;
            }
        }

        $supplier = new Proveedor();
        $supplier->cifnif = $cifnif;
        $supplier->email = $formData['newsupplier_email'] ?? '';
        $supplier->nombre = $formData['newsupplier_nombre'] ?? '';
        $supplier->telefono1 = $formData['newsupplier_telefono'] ?? '';

        $this->db()->beginTransaction();
        try {
            if (false === $supplier->save()) {
                $this->db()->rollback();
                $this->sendJsonWithLogs($this->emptyPurchasesResponse());
                return false;
            }

            $address = $supplier->getDefaultAddress();
            $address->cifnif = $supplier->cifnif;
            $address->ciudad = $formData['newsupplier_ciudad'] ?? '';
            $address->codpais = $countryCode;
            $address->codpostal = $formData['newsupplier_codpostal'] ?? '';
            $address->direccion = $formData['newsupplier_direccion'] ?? '';
            $address->provincia = $formData['newsupplier_provincia'] ?? '';
            if (false === $address->save()) {
                $this->db()->rollback();
                $this->sendJsonWithLogs($this->emptyPurchasesResponse());
                return false;
            }

            $this->db()->commit();
        } catch (Throwable $e) {
            $this->db()->rollback();
            Tools::log()->error($e->getMessage());
            $this->sendJsonWithLogs($this->emptyPurchasesResponse());
            return false;
        }

        $formData['action'] = 'set-supplier';
        $formData['codproveedor'] = $supplier->codproveedor;

        $model = $this->getModel();
        $lines = $model->getLines();
        PurchasesHeaderHTML::apply($model, $formData);
        PurchasesFooterHTML::apply($model, $formData);
        PurchasesLineHTML::apply($model, $lines, $formData);
        Calculator::calculate($model, $lines, false);

        $this->sendJsonWithLogs([
            'supplierCreated' => true,
            'footer' => PurchasesFooterHTML::render($model),
            'header' => PurchasesHeaderHTML::render($model),
            'lines' => PurchasesLineHTML::render($lines, $model),
            'linesMap' => [],
            'multireqtoken' => $this->multiRequestProtection->newToken(),
            'products' => '',
        ]);
        return false;
    }

    /** Devuelve los proveedores que ya tienen este cifnif, como 'código - nombre'. */
    private function findSuppliersByCifnif(string $cifnif): array
    {
        $names = [];
        $where = [Where::eq('cifnif', $cifnif)];
        foreach (Proveedor::all($where, ['LOWER(nombre)' => 'ASC'], 0, 5) as $supplier) {
            $names[] = $supplier->codproveedor . ' - ' . $supplier->nombre;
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

    protected function findSupplierAction(): bool
    {
        $this->setTemplate(false);
        $supplier = new Proveedor();
        $list = [];
        $term = $this->request->queryOrInput('term');
        foreach ($supplier->codeModelSearch($term) as $item) {
            $list[$item->code] = $item->code . ' | ' . Tools::fixHtml($item->description);
        }
        $this->response->json($list);
        return false;
    }

    /**
     * Devuelve las filas del modal de proveedores que coinciden con la búsqueda.
     */
    protected function findSupplierListAction(): bool
    {
        $this->setTemplate(false);
        $query = (string)$this->request->queryOrInput('query', '');
        $this->response->json(['html' => PurchasesModalHTML::renderSupplierList($query)]);
        return false;
    }

    protected function findProductAction(): bool
    {
        $this->setTemplate(false);
        $model = $this->getModel();
        $formData = json_decode($this->request->input('data'), true) ?? [];
        PurchasesHeaderHTML::apply($model, $formData);
        PurchasesFooterHTML::apply($model, $formData);
        PurchasesModalHTML::apply($model, $formData);
        $content = [
            'header' => '',
            'lines' => '',
            'linesMap' => [],
            'footer' => '',
            'products' => PurchasesModalHTML::renderProductList()
        ];
        $this->sendJsonWithLogs($content);
        return false;
    }

    /**
     * Devuelve las ciudades y provincias del código postal indicado,
     * para rellenar la dirección al crear un proveedor.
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
        PurchasesHeaderHTML::apply($model, $formData);
        PurchasesFooterHTML::apply($model, $formData);
        PurchasesLineHTML::apply($model, $lines, $formData);
        Calculator::calculate($model, $lines, false);

        $content = [
            'header' => PurchasesHeaderHTML::render($model),
            'lines' => $renderLines ? PurchasesLineHTML::render($lines, $model) : '',
            'linesMap' => $renderLines ? [] : PurchasesLineHTML::map($lines, $model),
            'footer' => PurchasesFooterHTML::render($model),
            'products' => ''
        ];
        $this->sendJsonWithLogs($content);
        return false;
    }

    /**
     * Guarda el precio de compra del producto recién creado: como precio del proveedor del documento,
     * con su referencia, o como coste de la variante si el documento aún no tiene proveedor.
     */
    protected function saveNewProductCost(Producto $product, PurchaseDocument $model, array $fields, array $prices): bool
    {
        if (empty($model->codproveedor)) {
            foreach ($product->getVariants() as $variant) {
                $variant->coste = $prices['coste'];
                if (false === $variant->save()) {
                    return false;
                }
            }
            return true;
        }

        $supplierProduct = new ProductoProveedor();
        $supplierProduct->coddivisa = $model->coddivisa;
        $supplierProduct->codproveedor = $model->codproveedor;
        $supplierProduct->idproducto = $product->idproducto;
        $supplierProduct->precio = $prices['coste'];
        $supplierProduct->referencia = $product->referencia;
        $supplierProduct->refproveedor = $fields['refproveedor'];
        return $supplierProduct->save();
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

        PurchasesHeaderHTML::apply($model, $formData);
        PurchasesFooterHTML::apply($model, $formData);

        if (false === $model->save()) {
            $this->db()->rollback();
            $this->sendJsonWithLogs(['ok' => false]);
            return false;
        }

        $lines = $model->getLines();
        PurchasesLineHTML::apply($model, $lines, $formData);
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
            if (in_array($oldLine->idlinea, PurchasesLineHTML::getDeletedLines()) && false === $oldLine->delete()) {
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

        // marcamos los recibos como pagados, eso marcará la factura como pagada
        $formData = json_decode($this->request->input('data'), true);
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

    private function emptyPurchasesResponse(): array
    {
        return [
            'productCreated' => false,
            'supplierCreated' => false,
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
        $data['messages'] = Tools::log()::read('master', $this->logLevels);
        $this->response->json($data);
    }
}
