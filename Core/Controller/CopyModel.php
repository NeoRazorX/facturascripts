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

namespace FacturaScripts\Core\Controller;

use FacturaScripts\Core\Base\Controller;
use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Lib\ExtendedController\OwnerDataTrait;
use FacturaScripts\Core\Model\Base\BusinessDocument;
use FacturaScripts\Core\Model\Producto;
use FacturaScripts\Core\Model\Variante;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Asiento;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\CodeModel;
use FacturaScripts\Dinamic\Model\Contacto;
use FacturaScripts\Dinamic\Model\Page;
use FacturaScripts\Dinamic\Model\Proveedor;
use FacturaScripts\Dinamic\Model\User;

/**
 * Controlador para copiar un registro existente y crear uno nuevo a partir de sus datos.
 *
 * @author Carlos Garcia Gomez <carlos@facturascripts.com>
 */
class CopyModel extends Controller
{
    use OwnerDataTrait;

    const MODEL_NAMESPACE = '\\FacturaScripts\\Dinamic\\Model\\';
    const TEMPLATE_ASIENTO = 'CopyAsiento';
    const TEMPLATE_PRODUCTO = 'CopyProducto';

    /** @var CodeModel */
    public $codeModel;

    /** @var ModelClass */
    public $model;

    /** @var string */
    public $modelClass;

    /** @var string */
    public $modelCode;

    /** @var array */
    public $warehousesList = [];

    /** @var array */
    public $paymentMethodsList = [];

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'sales';
        $data['title'] = 'copy';
        $data['icon'] = 'fa-solid fa-cut';
        $data['showonmenu'] = false;
        return $data;
    }

    /**
     * @param Response $response
     * @param User $user
     * @param ControllerPermissions $permissions
     */
    public function privateCore(&$response, $user, $permissions)
    {
        parent::privateCore($response, $user, $permissions);

        $this->codeModel = new CodeModel();

        $action = $this->request->inputOrQuery('action');
        if ($action === 'autocomplete') {
            $this->autocompleteAction();
            return;
        } elseif (false === $this->pipeFalse('execAction', $action, $this->codeModel)) {
            return;
        } elseif (false === $this->loadModel()) {
            Tools::log()->warning('record-not-found');
            return;
        } elseif (false === $this->canUseModelPage() || false === $this->checkOwnerData($this->model)) {
            // no permitimos ver ni copiar registros de páginas sin acceso, ni registros ajenos
            Tools::log()->warning('access-denied');
            $this->model->clear();
            return;
        }

        // creamos el título de la página
        $this->title .= ' ' . $this->model->primaryDescription();

        // preparamos las listas con idempresa para documentos de compra/venta
        $this->prepareBusinessDocumentLists();

        // si no es un documento de compra o venta, cargamos su plantilla
        switch ($this->modelClass) {
            case 'Asiento':
                $this->setTemplate(self::TEMPLATE_ASIENTO);
                break;

            case 'Producto':
                $this->setTemplate(self::TEMPLATE_PRODUCTO);
                break;

            default:
                $this->pipe('before', $this->model);
                break;
        }

        if ($action === 'save') {
            // copiar es crear: hace falta permiso de modificación aquí y en la página del registro
            if (false === $this->permissions->allowUpdate || false === $this->canUseModelPage('update')) {
                Tools::log()->warning('not-allowed-modify');
                return;
            }

            switch ($this->modelClass) {
                case 'AlbaranCliente':
                case 'FacturaCliente':
                case 'PedidoCliente':
                case 'PresupuestoCliente':
                    $this->saveSalesDocument();
                    break;

                case 'AlbaranProveedor':
                case 'FacturaProveedor':
                case 'PedidoProveedor':
                case 'PresupuestoProveedor':
                    $this->savePurchaseDocument();
                    break;

                case 'Asiento':
                    $this->saveAccountingEntry();
                    break;

                case 'Producto':
                    $this->saveProduct();
                    break;

                default:
                    $this->pipe('saveAction', $this->model, $this->codeModel);
                    break;
            }
        }
    }

    protected function autocompleteAction(): void
    {
        $this->setTemplate(false);
        $results = [];

        // solo se busca en clientes, contactos y proveedores
        $sources = [
            'Cliente' => Cliente::class,
            'clientes' => Cliente::class,
            'Contacto' => Contacto::class,
            'contactos' => Contacto::class,
            'Proveedor' => Proveedor::class,
            'proveedores' => Proveedor::class,
        ];
        $source = (string)$this->request->input('source', '');
        if (false === isset($sources[$source])) {
            Tools::log()->error('invalid-autocomplete-source: ' . Tools::noHtml($source));
            $this->response->json($results);
            return;
        }

        // los campos no se eligen desde la petición: siempre el código y la descripción del modelo,
        // y si el usuario solo puede ver sus datos, solo sus registros
        $model = new $sources[$source]();
        $term = (string)$this->request->input('term', '');
        foreach ($model->codeModelSearch($term, '', $this->getOwnerFilter($model)) as $value) {
            $results[] = [
                'key' => Tools::fixHtml($value->code),
                'value' => Tools::fixHtml($value->description)
            ];
        }

        $this->response->json($results);
    }

    /**
     * Indica si el usuario tiene el permiso indicado en la página de edición del modelo.
     * Los modelos sin página de edición propia (por ejemplo, de plugins) no se restringen aquí.
     */
    protected function canUseModelPage(string $permission = 'access'): bool
    {
        $pageName = 'Edit' . $this->modelClass;
        return false === Page::nameExists($pageName) || $this->user->can($pageName, $permission);
    }

    /**
     * Devuelve el filtro para que un usuario que solo puede ver sus datos
     * no obtenga registros de otros agentes.
     *
     * @param ModelClass $model
     */
    protected function getOwnerFilter($model): array
    {
        if (false === $this->permissions->onlyOwnerData || false === $model->hasColumn('codagente')) {
            return [];
        }

        // mantener alineado con SalesController::findCustomerAction()
        return [
            Where::eq('codagente', $this->user->codagente),
            Where::isNotNull('codagente'),
        ];
    }

    protected function loadModel(): bool
    {
        $this->modelClass = $this->request->queryOrInput('model');
        $this->modelCode = $this->request->queryOrInput('code');
        if (empty($this->modelClass) || empty($this->modelCode)) {
            return false;
        }

        $className = self::MODEL_NAMESPACE . $this->modelClass;
        $this->model = new $className();
        return $this->model->load($this->modelCode);
    }

    protected function saveDocumentEnd(BusinessDocument $newDoc): void
    {
        $lines = $newDoc->getLines();
        if (false === Calculator::calculate($newDoc, $lines, true)) {
            Tools::log()->warning('record-save-error');
            $this->dataBase->rollback();
            return;
        }

        $this->dataBase->commit();
        Tools::log()->notice('record-updated-correctly');
        $this->redirect($newDoc->url() . '&action=save-ok');
    }

    protected function saveAccountingEntry(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $this->dataBase->beginTransaction();

        // creamos el nuevo asiento
        $newEntry = new Asiento();
        $newEntry->canal = $this->request->input('canal');
        $newEntry->concepto = $this->request->input('concepto');

        $company = $this->request->input('idempresa');
        $newEntry->idempresa = empty($company) ? $newEntry->idempresa : $company;

        $diario = $this->request->input('iddiario');
        $newEntry->iddiario = empty($diario) ? null : $diario;
        $newEntry->importe = $this->model->importe;

        $fecha = $this->request->input('fecha');
        if (false === $newEntry->setDate($fecha)) {
            Tools::log()->warning('error-set-date');
            $this->dataBase->rollback();
            return;
        }

        if (false === $this->pipeFalse('beforeSaveAccounting', $newEntry)) {
            $this->dataBase->rollback();
            return;
        }

        if (false === $newEntry->save()) {
            Tools::log()->warning('record-save-error');
            $this->dataBase->rollback();
            return;
        }

        // copiamos las líneas del asiento
        foreach ($this->model->getLines() as $line) {
            $newLine = $newEntry->getNewLine();
            $newLine->loadFromData($line->toArray(), ['idasiento', 'idpartida', 'idsubcuenta']);

            if (false === $this->pipeFalse('beforeSaveAccountingLine', $newLine)) {
                $this->dataBase->rollback();
                return;
            }

            if (false === $newLine->save()) {
                Tools::log()->warning('record-save-error');
                $this->dataBase->rollback();
                return;
            }
        }

        $this->dataBase->commit();
        Tools::log()->notice('record-updated-correctly');
        $this->redirect($newEntry->url() . '&action=save-ok');
    }

    protected function savePurchaseDocument(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        // buscamos el proveedor
        $subject = new Proveedor();
        if (false === $subject->load($this->request->input('codproveedor'))) {
            Tools::log()->warning('record-not-found');
            return;
        }

        $this->dataBase->beginTransaction();

        // creamos el nuevo documento
        $className = self::MODEL_NAMESPACE . $this->modelClass;
        $newDoc = new $className();
        $newDoc->setAuthor($this->user);
        $newDoc->setSubject($subject);

        $company = $this->request->input('idempresa');
        $newDoc->idempresa = empty($company) ? $newDoc->idempresa : $company;

        $newDoc->codalmacen = $this->request->input('codalmacen');
        $newDoc->setCurrency($this->model->coddivisa);
        $newDoc->codpago = $this->request->input('codpago');
        $newDoc->codserie = $this->request->input('codserie');
        $newDoc->dtopor1 = (float)$this->request->input('dtopor1', 0);
        $newDoc->dtopor2 = (float)$this->request->input('dtopor2', 0);
        $newDoc->setDate($this->request->input('fecha'), $this->request->input('hora'));
        $newDoc->numproveedor = $this->request->input('numproveedor');
        $newDoc->observaciones = $this->request->input('observaciones');

        if (false === $this->pipeFalse('beforeSavePurchase', $newDoc)) {
            $this->dataBase->rollback();
            return;
        }

        if (false === $newDoc->save()) {
            Tools::log()->warning('record-save-error');
            $this->dataBase->rollback();
            return;
        }

        // copiamos las líneas del documento
        foreach ($this->model->getLines() as $line) {
            $newLine = $newDoc->getNewLine($line->toArray());

            if (false === $this->pipeFalse('beforeSavePurchaseLine', $newLine)) {
                $this->dataBase->rollback();
                return;
            }

            if (false === $newLine->save()) {
                Tools::log()->warning('record-save-error');
                $this->dataBase->rollback();
                return;
            }
        }

        $this->saveDocumentEnd($newDoc);
    }

    protected function saveSalesDocument(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        // buscamos el cliente
        $subject = new Cliente();
        if (false === $subject->load($this->request->input('codcliente'))) {
            Tools::log()->warning('record-not-found');
            return;
        } elseif (false === $this->checkOwnerData($subject)) {
            // no permitimos crear documentos para clientes ajenos
            Tools::log()->warning('access-denied');
            return;
        }

        $this->dataBase->beginTransaction();

        // creamos el nuevo documento
        $className = self::MODEL_NAMESPACE . $this->modelClass;
        $newDoc = new $className();
        $newDoc->setAuthor($this->user);
        $newDoc->setSubject($subject);

        $company = $this->request->input('idempresa');
        $newDoc->idempresa = empty($company) ? $newDoc->idempresa : $company;

        $newDoc->codalmacen = $this->request->input('codalmacen');
        $newDoc->setCurrency($this->model->coddivisa);
        $newDoc->codpago = $this->request->input('codpago');
        $newDoc->codserie = $this->request->input('codserie');
        $newDoc->dtopor1 = (float)$this->request->input('dtopor1', 0);
        $newDoc->dtopor2 = (float)$this->request->input('dtopor2', 0);
        $newDoc->setDate($this->request->input('fecha'), $this->request->input('hora'));
        $newDoc->numero2 = $this->request->input('numero2');
        $newDoc->observaciones = $this->request->input('observaciones');

        if (false === $this->pipeFalse('beforeSaveSales', $newDoc)) {
            $this->dataBase->rollback();
            return;
        }

        if (false === $newDoc->save()) {
            Tools::log()->warning('record-save-error');
            $this->dataBase->rollback();
            return;
        }

        // copiamos las líneas del documento
        foreach ($this->model->getLines() as $line) {
            $newLine = $newDoc->getNewLine($line->toArray());

            if (false === $this->pipeFalse('beforeSaveSalesLine', $newLine)) {
                $this->dataBase->rollback();
                return;
            }

            if (false === $newLine->save()) {
                Tools::log()->warning('record-save-error');
                $this->dataBase->rollback();
                return;
            }
        }

        $this->saveDocumentEnd($newDoc);
    }

    protected function saveProduct(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $this->dataBase->beginTransaction();

        // obtenemos el producto origen
        /** @var Producto $productoOrigen */
        $productoOrigen = $this->model;

        // obtenemos las variantes del producto origen
        $variantesProductoOrigen = $productoOrigen->getVariants();

        // creamos el nuevo producto y copiamos los campos del producto origen
        $productoDestino = new Producto();

        $camposProducto = array_keys((new Producto())->getModelFields());
        $camposExcluidos = ['actualizado', 'descripcion', 'fechaalta', 'idproducto', 'referencia', 'stockfis'];

        foreach ($camposProducto as $campo) {
            if (false === in_array($campo, $camposExcluidos)) {
                $productoDestino->{$campo} = $productoOrigen->{$campo};
            }
        }

        $productoDestino->descripcion = $this->request->input('descripcion');
        $productoDestino->referencia = $this->request->input('referencia');

        if (false === $this->pipeFalse('beforeSaveProduct', $productoDestino)) {
            $this->dataBase->rollback();
            return;
        }

        if (false === $productoDestino->save()) {
            Tools::log()->warning('record-save-error');
            $this->dataBase->rollback();
            return;
        }

        // creamos las nuevas variantes
        $camposVariante = array_keys((new Variante())->getModelFields());
        $camposExcluidos = ['idvariante', 'idproducto', 'referencia', 'stockfis'];

        foreach ($variantesProductoOrigen as $variante) {
            // Como al crear un producto siempre se crea
            // una variante principal aprovechamos esta
            // y la modificamos para que el producto destino
            // no tenga una variante más que el producto origen
            if ($variante === reset($variantesProductoOrigen)) {
                // si es el primer elemento del array, modificamos la variante existente
                $varianteDestino = $productoDestino->getVariants()[0];
            } else {
                $varianteDestino = new Variante();
            }

            foreach ($camposVariante as $campo) {
                if (false === in_array($campo, $camposExcluidos)) {
                    $varianteDestino->{$campo} = $variante->{$campo};
                }
            }

            // asignamos variantes al producto nuevo
            $varianteDestino->idproducto = $productoDestino->idproducto;

            if (false === $this->pipeFalse('beforeSaveVariant', $varianteDestino)) {
                $this->dataBase->rollback();
                return;
            }

            if (false === $varianteDestino->save()) {
                Tools::log()->warning('record-save-error');
                $this->dataBase->rollback();
                return;
            }
        }

        $this->dataBase->commit();
        Tools::log()->notice('record-updated-correctly');
        $this->redirect($productoDestino->url() . '&action=save-ok');
    }

    protected function prepareBusinessDocumentLists(): void
    {
        // obtener almacenes con idempresa
        $sql = 'SELECT codalmacen, nombre, idempresa FROM almacenes ORDER BY nombre ASC';
        foreach ($this->dataBase->select($sql) as $row) {
            $this->warehousesList[] = [
                'code' => $row['codalmacen'],
                'description' => $row['nombre'],
                'idempresa' => $row['idempresa']
            ];
        }

        // obtener formas de pago con idempresa
        $sql = 'SELECT codpago, descripcion, idempresa FROM formaspago ORDER BY descripcion ASC';
        foreach ($this->dataBase->select($sql) as $row) {
            $this->paymentMethodsList[] = [
                'code' => $row['codpago'],
                'description' => $row['descripcion'],
                'idempresa' => $row['idempresa']
            ];
        }
    }
}
