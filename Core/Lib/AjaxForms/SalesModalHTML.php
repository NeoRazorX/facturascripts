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

use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Contract\SalesModalInterface;
use FacturaScripts\Core\DataSrc\Empresas;
use FacturaScripts\Core\DataSrc\Fabricantes;
use FacturaScripts\Core\DataSrc\Familias;
use FacturaScripts\Core\DataSrc\Impuestos;
use FacturaScripts\Core\DataSrc\Paises;
use FacturaScripts\Core\Model\Base\SalesDocument;
use FacturaScripts\Core\Model\User;
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Lib\ProductType;
use FacturaScripts\Dinamic\Model\AtributoValor;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\Familia;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\RoleAccess;

/**
 * Genera el HTML de las ventanas modales del formulario de los documentos de
 * venta: la búsqueda de clientes, la creación rápida de un cliente nuevo y la
 * búsqueda de productos con sus filtros de familia, fabricante, almacén y
 * atributos. En el listado de productos muestra stock, precio y, si procede, el
 * último precio de venta al cliente del documento.
 * Los plugins pueden añadir o modificar campos y filtros mediante mods que
 * implementen SalesModalInterface y se registren con addMod().
 *
 * @author Carlos Garcia Gomez <carlos@facturascripts.com>
 */
class SalesModalHTML
{
    /** @var string */
    protected static $codalmacen;

    /** @var string */
    protected static $codcliente;

    /** @var string */
    protected static $codfabricante;

    /** @var string */
    protected static $codfamilia;

    /** @var int */
    protected static $idempresa;

    /** @var array */
    protected static $idatributovalores = [];

    /** @var string */
    protected static $orden;

    /** @var string */
    protected static $query;

    /** @var bool */
    protected static $vendido;

    /** @var SalesModalInterface[] */
    private static $mods = [];

    public static function addMod(SalesModalInterface $mod): void
    {
        self::$mods[] = $mod;
    }

    public static function apply(SalesDocument &$model, array $formData): void
    {
        // mods
        foreach (self::$mods as $mod) {
            $mod->applyBefore($model, $formData);
        }

        self::$codalmacen = $model->codalmacen;
        self::$idempresa = $model->idempresa;
        self::$codcliente = $model->codcliente;
        self::$codfabricante = $formData['fp_codfabricante'] ?? '';
        self::$codfamilia = $formData['fp_codfamilia'] ?? '';
        self::$orden = $formData['fp_orden'] ?? 'ref_asc';
        self::$vendido = (bool)($formData['fp_vendido'] ?? false);
        self::$query = isset($formData['fp_query']) ?
            Tools::noHtml(mb_strtolower($formData['fp_query'], 'UTF8')) : '';

        // mods
        foreach (self::$mods as $mod) {
            $mod->apply($model, $formData);
        }
    }

    public static function assets(): void
    {
        // mods
        foreach (self::$mods as $mod) {
            $mod->assets();
        }
    }

    public static function render(SalesDocument $model, string $url): string
    {
        self::$codalmacen = $model->codalmacen;
        self::$idempresa = $model->idempresa;

        if (empty($model->id()) && !$model->editable) {
            return '<div class="alert alert-warning mt-4">'
                . '<i class="fa-solid fa-triangle-exclamation fa-fw"></i> ' . Tools::trans('default-status-non-editable')
                . '</div>';
        }

        return $model->editable ? static::modalClientes($url) . static::modalProductos() : '';
    }

    /**
     * Devuelve las filas del listado de clientes del modal: los que coinciden con la búsqueda
     * o, si no se busca nada, los más recientes.
     */
    public static function renderCustomerList(string $query = ''): string
    {
        $user = Session::user();
        $permissions = Session::permissions();
        $query = trim($query);
        $customers = '' === $query ?
            static::getClientes($user, $permissions) :
            static::findClientes($query, $user, $permissions);

        $trs = '';
        foreach ($customers as $cli) {
            $name = static::highlight($cli->nombre, $query);
            if ($cli->nombre !== $cli->razonsocial) {
                $name .= ' <small>(' . static::highlight($cli->razonsocial, $query) . ')</small>';
            }

            $trs .= '<tr class="clickableRow" onclick="document.forms[\'salesForm\'][\'codcliente\'].value = \''
                . $cli->codcliente . '\'; $(\'#findCustomerModal\').modal(\'hide\'); salesFormAction(\'set-customer\', \'0\'); return false;">'
                . '<td><i class="fa-solid fa-user fa-fw"></i> ' . $name . '</td>'
                . '<td class="text-end text-nowrap small text-muted">'
                . static::highlight($cli->cifnif, $query)
                . '<span class="ms-2">' . static::highlight($cli->codcliente, $query) . '</span>'
                . '</td>'
                . self::renderNewCustomer($cli)
                . '</tr>';
        }

        if ('' === $trs) {
            $colspan = 2 + count(self::newCustomerFields());
            return '<tr><td colspan="' . $colspan . '" class="text-muted">' . Tools::trans('no-data') . '</td></tr>';
        }

        return $trs;
    }

    public static function renderProductList(): string
    {
        $tbody = '';
        $rows = static::getProducts();
        static::loadAtributoValores($rows);
        foreach ($rows as $row) {
            $cssClass = $row['nostock'] ? 'table-info clickableRow' : ($row['disponible'] > 0 ? 'clickableRow' : 'table-warning clickableRow');
            $reference = static::html($row['referencia']);
            $description = Tools::textBreak($row['descripcion'], 120)
                . static::idatributovalor($row['idatributovalor1'])
                . static::idatributovalor($row['idatributovalor2'])
                . static::idatributovalor($row['idatributovalor3'])
                . static::idatributovalor($row['idatributovalor4']);
            $tbody .= '<tr class="' . $cssClass . '" data-reference="' . $reference
                . '" onclick="$(\'#findProductModal\').modal(\'hide\');'
                . ' return salesFormAction(\'add-product\', this.dataset.reference);">'
                . '<td><b>' . $reference . '</b> ' . $description . '</td>'
                . '<td class="text-end">' . str_replace(' ', '&nbsp;', Tools::money($row['precio'])) . '</td>'
                . '<td class="text-end">' . str_replace(' ', '&nbsp;', Tools::money(static::priceWithTax($row))) . '</td>'
                . self::renderNewProduct($row);

            if (self::$vendido) {
                $tbody .= '<td class="text-end">' . str_replace(' ', '&nbsp;', Tools::money($row['ultimo_precio'])) . '</td>';
            }

            $tbody .= '<td class="text-end">' . $row['disponible'] . '</td>'
                . '</tr>';
        }

        if (empty($tbody)) {
            $colspan = 4 + count(self::newProductFields()) + (self::$vendido ? 1 : 0);
            $tbody .= '<tr class="table-warning"><td colspan="' . $colspan . '">' . Tools::trans('no-data') . '</td></tr>';
        }

        $extraTh = self::$vendido ?
            '<th class="text-end">' . Tools::trans('last-price-sale') . '</th>' :
            '';
        return '<table class="table table-hover mb-0">'
            . '<thead>'
            . '<tr>'
            . '<th>' . Tools::trans('product') . '</th>'
            . '<th class="text-end">' . Tools::trans('price') . '</th>'
            . '<th class="text-end">' . Tools::trans('price-with-tax') . '</th>'
            . self::renderNewProductHeads()
            . $extraTh
            . '<th class="text-end">' . Tools::trans('stock') . '</th>'
            . '</tr>'
            . '</thead>'
            . '<tbody>' . $tbody . '</tbody>'
            . '</table>';
    }

    public static function fabricantes(): string
    {
        $options = '<option value="">' . Tools::trans('manufacturer') . '</option>'
            . '<option value="">------</option>';
        foreach (Fabricantes::all() as $man) {
            $options .= '<option value="' . $man->codfabricante . '">' . $man->nombre . '</option>';
        }

        return '<select name="fp_codfabricante" class="form-select" onchange="return salesFormAction(\'find-product\', \'0\');">'
            . $options . '</select>';
    }

    protected static function familias(): string
    {
        $options = '<option value="">' . Tools::trans('family') . '</option>'
            . '<option value="">------</option>';

        foreach (Familias::children() as $fam) {
            $options .= '<option value="' . $fam->codfamilia . '">' . $fam->descripcion . '</option>';

            // añadimos las subfamilias de forma recursiva
            $options .= static::subfamilias($fam);
        }

        return '<select name="fp_codfamilia" class="form-select" onchange="return salesFormAction(\'find-product\', \'0\');">'
            . $options . '</select>';
    }

    /**
     * Devuelve los clientes que coinciden con la búsqueda, con los mismos campos que Cliente::codeModelSearch().
     *
     * @return Cliente[]
     */
    protected static function findClientes(string $query, User $user, ControllerPermissions $permissions): array
    {
        $fields = 'cifnif|codcliente|email|nombre|observaciones|razonsocial|telefono1|telefono2';
        $where = array_merge(
            [Where::like($fields, Tools::noHtml(mb_strtolower($query, 'UTF8')))],
            self::customerWhere($user, $permissions)
        );
        return Cliente::all($where, ['LOWER(nombre)' => 'ASC'], 0, 50);
    }

    protected static function getClientes(User $user, ControllerPermissions $permissions): array
    {
        $cacheKey = 'model-Cliente-sales-modal-' . $user->nick;

        return Cache::remember($cacheKey, function () use ($user, $permissions) {
            $where = self::customerWhere($user, $permissions);
            return Cliente::all($where, ['fechaalta' => 'DESC', 'LOWER(nombre)' => 'ASC'], 0, 50);
        });
    }

    /**
     * Devuelve el texto escapado, con las coincidencias con la búsqueda en negrita.
     */
    protected static function highlight(?string $text, string $query): string
    {
        $decoded = html_entity_decode($text ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $parts = '' === $query ?
            false :
            preg_split('/(' . preg_quote($query, '/') . ')/iu', $decoded, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (false === $parts) {
            return htmlspecialchars($decoded, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $html = '';
        foreach ($parts as $num => $part) {
            $escaped = htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= $num % 2 === 1 ? '<strong>' . $escaped . '</strong>' : $escaped;
        }
        return $html;
    }

    protected static function html(?string $text): string
    {
        $decoded = html_entity_decode($text ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return htmlspecialchars($decoded, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected static function getProducts(): array
    {
        $dataBase = new DataBase();
        $dataBase->connect();

        // Los mods pueden añadir columnas con cualquier campo de variantes o productos.
        // Listamos primero p.* y después v.*, de forma que en los campos comunes
        // (referencia, precio, idproducto, stockfis) prevalezca el valor de la variante.
        $sql = 'SELECT p.*, v.*, COALESCE(s.disponible, 0) as disponible'
            . ' FROM variantes v'
            . ' LEFT JOIN productos p ON v.idproducto = p.idproducto'
            . ' LEFT JOIN stocks s ON v.referencia = s.referencia AND s.codalmacen = ' . $dataBase->var2str(self::$codalmacen)
            . ' WHERE p.sevende = true AND p.bloqueado = false';

        if (self::$codfabricante) {
            $sql .= ' AND p.codfabricante = ' . $dataBase->var2str(self::$codfabricante);
        }

        if (self::$codfamilia) {
            $codFamilias = [$dataBase->var2str(self::$codfamilia)];

            // buscamos las subfamilias
            $familia = new Familia();
            if ($familia->load(self::$codfamilia)) {
                foreach ($familia->getSubfamilias() as $fam) {
                    $codFamilias[] = $dataBase->var2str($fam->codfamilia);
                }
            }

            $sql .= ' AND p.codfamilia IN (' . implode(',', $codFamilias) . ')';
        }

        if (self::$vendido) {
            $sql .= ' AND v.referencia IN (SELECT referencia FROM lineasfacturascli'
                . ' LEFT JOIN facturascli ON lineasfacturascli.idfactura = facturascli.idfactura'
                . ' WHERE codcliente = ' . $dataBase->var2str(self::$codcliente) . ')';
        }

        if (self::$query) {
            // descartamos las palabras vacías (espacios repetidos): no filtran nada
            // y obligarían a buscar todos los valores de atributo
            $words = preg_split('/\s+/', self::$query, -1, PREG_SPLIT_NO_EMPTY);
            if (count($words) === 1) {
                $sql .= " AND (LOWER(v.codbarras) = " . $dataBase->var2str(self::$query)
                    . " OR LOWER(v.referencia) LIKE '%" . self::$query . "%'"
                    . " OR " . static::wordFilter(self::$query) . ")";
            } elseif (count($words) > 1) {
                $sql .= " AND (LOWER(v.referencia) LIKE '%" . self::$query . "%' OR (";
                foreach ($words as $wc => $word) {
                    $sql .= $wc > 0 ? ' AND ' . static::wordFilter($word) : static::wordFilter($word);
                }
                $sql .= "))";
            }
        }

        switch (self::$orden) {
            case 'desc_asc':
                $sql .= " ORDER BY p.descripcion ASC";
                break;

            case 'price_desc':
                $sql .= " ORDER BY v.precio DESC";
                break;

            case 'ref_asc':
                $sql .= " ORDER BY v.referencia ASC";
                break;

            case 'stock_desc':
                $sql .= " ORDER BY disponible DESC";
                break;
        }

        $results = $dataBase->selectLimit($sql);
        if (self::$vendido) {
            static::setProductsLastPrice($dataBase, $results);
        }

        return $results;
    }

    protected static function idatributovalor(?int $id): string
    {
        if (empty($id)) {
            return '';
        }

        if (!isset(self::$idatributovalores[$id])) {
            $attValor = new AtributoValor();
            $attValor->load($id);
            self::$idatributovalores[$id] = $attValor->descripcion;
        }

        return ', ' . self::$idatributovalores[$id];
    }

    /**
     * Carga en una sola consulta las descripciones de los valores de atributo de las filas,
     * para que idatributovalor() no tenga que consultar cada valor por separado.
     *
     * @param array $rows Filas de productos, con las columnas idatributovalor1 a idatributovalor4.
     */
    protected static function loadAtributoValores(array $rows): void
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach ([1, 2, 3, 4] as $num) {
                $id = (int)($row['idatributovalor' . $num] ?? 0);
                if ($id > 0 && !isset(self::$idatributovalores[$id])) {
                    $ids[$id] = $id;
                }
            }
        }

        if (empty($ids)) {
            return;
        }

        $dataBase = new DataBase();
        $sql = 'SELECT id, descripcion FROM atributos_valores WHERE id IN (' . implode(',', $ids) . ')';
        foreach ($dataBase->select($sql) as $row) {
            self::$idatributovalores[(int)$row['id']] = (string)$row['descripcion'];
        }
    }

    protected static function modalClientes(string $url): string
    {
        $user = Session::user();

        $newCustomerButton = '';
        $newCustomerModal = '';
        if (static::canCreateCustomer($user)) {
            $newCustomerButton = '<button type="button" class="btn w-100 btn-success" onclick="return showNewCustomerModal();">'
                . '<i class="fa-solid fa-plus fa-fw"></i> ' . Tools::trans('new')
                . '</button>';
            $newCustomerModal = static::modalNewCustomer();
        }

        return '<div class="modal" id="findCustomerModal" tabindex="-1" aria-hidden="true">'
            . '<div class="modal-dialog modal-dialog-scrollable">'
            . '<div class="modal-content">'
            . '<div class="modal-header">'
            . '<h5 class="modal-title"><i class="fa-solid fa-users fa-fw me-1"></i> ' . Tools::trans('customers') . '</h5>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close">'
            . '</button>'
            . '</div>'
            . '<div class="modal-body p-0">'
            . '<div class="p-3">'
            . '<div class="input-group">'
            . '<input type="text" id="findCustomerInput" class="form-control" placeholder="' . Tools::trans('search') . '" autocomplete="off" />'
            . '<button type="button" id="findCustomerBtn" class="btn btn-secondary"><i class="fa-solid fa-search"></i></button>'
            . '</div>'
            . '</div>'
            . '<table class="table table-hover mb-0"><tbody id="findCustomerList">' . static::renderCustomerList() . '</tbody></table></div>'
            . '<div class="modal-footer bg-light">'
            . $newCustomerButton
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>'
            . $newCustomerModal;
    }

    protected static function modalNewCustomer(): string
    {
        $company = Empresas::get(self::$idempresa);
        $countryOptions = '';
        $defaultCountry = Tools::settings('default', 'codpais');
        foreach (Paises::all() as $country) {
            $selected = $country->codpais === $defaultCountry ? ' selected' : '';
            $countryOptions .= '<option value="' . static::html($country->codpais) . '"' . $selected . '>'
                . static::html($country->nombre) . '</option>';
        }

        return '<div class="modal" id="newCustomerModal" tabindex="-1" aria-hidden="true">'
            . '<div class="modal-dialog modal-lg modal-dialog-scrollable">'
            . '<div class="modal-content">'
            . '<div class="modal-header">'
            . '<h5 class="modal-title"><i class="fa-solid fa-user-plus fa-fw me-1"></i> '
            . Tools::trans('new-customer') . '</h5>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>'
            . '</div>'
            . '<div class="modal-body" onkeydown="return newCustomerKeyDown(event);">'
            . '<div class="row g-2">'
            . '<div class="col-sm-8"><label for="newCustomerName" class="form-label">' . Tools::trans('name') . '</label>'
            . '<input type="text" name="newcustomer_nombre" id="newCustomerName" class="form-control" maxlength="100" required></div>'
            . '<div class="col-sm-4"><label for="newCustomerCifnif" class="form-label">' . Tools::trans('cifnif') . '</label>'
            . '<input type="text" name="newcustomer_cifnif" id="newCustomerCifnif" class="form-control" maxlength="30"'
            . ' oninput="document.forms[\'salesForm\'][\'newcustomer_cifnif_confirmed\'].value = \'0\';">'
            . '<input type="hidden" name="newcustomer_cifnif_confirmed" value="0"></div>'
            . '<div class="col-sm-4"><label for="newCustomerPhone" class="form-label">' . Tools::trans('phone') . '</label>'
            . '<input type="tel" name="newcustomer_telefono" id="newCustomerPhone" class="form-control" maxlength="30"></div>'
            . '<div class="col-sm-8"><label for="newCustomerEmail" class="form-label">' . Tools::trans('email') . '</label>'
            . '<input type="email" name="newcustomer_email" id="newCustomerEmail" class="form-control" maxlength="100"></div>'
            . '<div class="col-sm-9"><label for="newCustomerAddress" class="form-label">' . Tools::trans('address') . '</label>'
            . '<input type="text" name="newcustomer_direccion" id="newCustomerAddress" class="form-control" maxlength="200" required></div>'
            . '<div class="col-sm-3"><label for="newCustomerPostalCode" class="form-label">' . Tools::trans('zip-code') . '</label>'
            . '<input type="text" name="newcustomer_codpostal" id="newCustomerPostalCode" class="form-control" maxlength="10"'
            . ' oninput="this.dataset.pending = \'1\';" onchange="return newCustomerZipCode();" value="'
            . static::html($company->codpostal) . '"></div>'
            . '<div class="col-sm-4"><label for="newCustomerCity" class="form-label">' . Tools::trans('city') . '</label>'
            . '<input type="text" name="newcustomer_ciudad" id="newCustomerCity" class="form-control" maxlength="100"'
            . ' list="newCustomerCityList" value="' . static::html($company->ciudad) . '" required>'
            . '<datalist id="newCustomerCityList"></datalist></div>'
            . '<div class="col-sm-4"><label for="newCustomerProvince" class="form-label">' . Tools::trans('province') . '</label>'
            . '<input type="text" name="newcustomer_provincia" id="newCustomerProvince" class="form-control" maxlength="100" value="'
            . static::html($company->provincia) . '" required></div>'
            . '<div class="col-sm-4"><label for="newCustomerCountry" class="form-label">' . Tools::trans('country') . '</label>'
            . '<select name="newcustomer_codpais" id="newCustomerCountry" class="form-select"'
            . ' onchange="return newCustomerZipCode();" required>' . $countryOptions . '</select></div>'
            . '</div>'
            . '</div>'
            . '<div class="modal-footer bg-light">'
            . '<button type="button" class="btn btn-secondary" onclick="return showCustomerModal();">'
            . '<i class="fa-solid fa-arrow-left fa-fw"></i> ' . Tools::trans('back') . '</button>'
            . '<button type="button" class="btn btn-success btn-spin-action" onclick="return createCustomerFromSales();">'
            . '<i class="fa-solid fa-save fa-fw"></i> ' . Tools::trans('save') . '</button>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>';
    }

    protected static function canCreateCustomer(User $user): bool
    {
        if (false === $user->can('EditCliente', 'update')) {
            return false;
        }

        if ($user->admin || false === empty($user->codagente)) {
            return true;
        }

        foreach (RoleAccess::allFromUser($user->nick, 'EditCliente') as $access) {
            if (false === $access->onlyownerdata) {
                return true;
            }
        }

        return false;
    }

    protected static function canCreateProduct(User $user): bool
    {
        return $user->can('EditProducto', 'update');
    }

    protected static function modalNewProduct(): string
    {
        $taxOptions = '';
        $defaultTax = Tools::settings('default', 'codimpuesto');
        foreach (Impuestos::all() as $tax) {
            $selected = $tax->codimpuesto === $defaultTax ? ' selected' : '';
            $taxOptions .= '<option value="' . static::html($tax->codimpuesto) . '"' . $selected . '>'
                . static::html($tax->descripcion) . '</option>';
        }

        $familyOptions = '<option value="">------</option>';
        foreach (Familias::children() as $fam) {
            $familyOptions .= '<option value="' . static::html($fam->codfamilia) . '">' . static::html($fam->descripcion) . '</option>'
                . static::subfamilias($fam);
        }

        $manufacturerOptions = '<option value="">------</option>';
        foreach (Fabricantes::all() as $man) {
            $manufacturerOptions .= '<option value="' . static::html($man->codfabricante) . '">'
                . static::html($man->nombre) . '</option>';
        }

        return '<div class="modal" id="newProductModal" tabindex="-1" aria-hidden="true">'
            . '<div class="modal-dialog modal-lg modal-dialog-scrollable">'
            . '<div class="modal-content">'
            . '<div class="modal-header">'
            . '<h5 class="modal-title"><i class="fa-solid fa-cube fa-fw me-1"></i> '
            . Tools::trans('new-product') . '</h5>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>'
            . '</div>'
            . '<div class="modal-body" onkeydown="return newProductKeyDown(event);">'
            . '<div class="row g-2">'
            . '<div class="col-sm-6"><label for="newProductReference" class="form-label">' . Tools::trans('reference') . '</label>'
            . '<input type="text" name="newproduct_referencia" id="newProductReference" class="form-control" maxlength="30"'
            . ' placeholder="' . Tools::trans('automatic') . '"></div>'
            . '<div class="col-sm-6"><label for="newProductTax" class="form-label">' . Tools::trans('tax') . '</label>'
            . '<select name="newproduct_codimpuesto" id="newProductTax" class="form-select" required>' . $taxOptions . '</select></div>'
            . '<div class="col-12"><label for="newProductDescription" class="form-label">' . Tools::trans('description') . '</label>'
            . '<textarea name="newproduct_descripcion" id="newProductDescription" class="form-control" rows="2" required></textarea></div>'
            . '<div class="col-sm-6"><label for="newProductSalePrice" class="form-label">' . Tools::trans('sale-price') . '</label>'
            . '<input type="number" name="newproduct_precio" id="newProductSalePrice" class="form-control" min="0" step="any"></div>'
            . '<div class="col-sm-6"><label for="newProductCostPrice" class="form-label">' . Tools::trans('cost-price') . '</label>'
            . '<input type="number" name="newproduct_coste" id="newProductCostPrice" class="form-control" min="0" step="any"'
            . ' placeholder="' . Tools::trans('optional') . '"></div>'
            . '<div class="col-sm-6"><label for="newProductFamily" class="form-label">' . Tools::trans('family') . '</label>'
            . '<select name="newproduct_codfamilia" id="newProductFamily" class="form-select">' . $familyOptions . '</select></div>'
            . '<div class="col-sm-6"><label for="newProductManufacturer" class="form-label">' . Tools::trans('manufacturer') . '</label>'
            . '<select name="newproduct_codfabricante" id="newProductManufacturer" class="form-select">'
            . $manufacturerOptions . '</select></div>'
            . '</div>'
            . '</div>'
            . '<div class="modal-footer bg-light">'
            . '<button type="button" class="btn btn-secondary" onclick="return showProductModal();">'
            . '<i class="fa-solid fa-arrow-left fa-fw"></i> ' . Tools::trans('back') . '</button>'
            . '<button type="button" class="btn btn-success btn-spin-action" onclick="return createProductFromSales();">'
            . '<i class="fa-solid fa-save fa-fw"></i> ' . Tools::trans('save') . '</button>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>';
    }

    protected static function modalProductos(): string
    {
        $newProductButton = '';
        $newProductModal = '';
        if (static::canCreateProduct(Session::user())) {
            $newProductButton = '<div class="modal-footer bg-light">'
                . '<button type="button" class="btn w-100 btn-success" onclick="return showNewProductModal();">'
                . '<i class="fa-solid fa-plus fa-fw"></i> ' . Tools::trans('new-product')
                . '</button>'
                . '</div>';
            $newProductModal = static::modalNewProduct();
        }

        return '<div class="modal" id="findProductModal" tabindex="-1" aria-hidden="true">'
            . '<div class="modal-dialog modal-xl">'
            . '<div class="modal-content">'
            . '<div class="modal-header">'
            . '<h5 class="modal-title"><i class="fa-solid fa-cubes fa-fw"></i> ' . Tools::trans('products') . '</h5>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close">'
            . ''
            . '</button>'
            . '</div>'
            . '<div class="modal-body">'
            . '<div class="row g-2">'
            . '<div class="col-sm-6 col-md-12 col-lg mb-2">'
            . '<div class="input-group">'
            . '<input type="text" name="fp_query" class="form-control" id="productModalInput" placeholder="' . Tools::trans('search')
            . '" onkeyup="return salesFormActionWait(\'find-product\', \'0\', event);"/>'
            . '<button class="btn btn-primary btn-spin-action" type="button" onclick="return salesFormAction(\'find-product\', \'0\');">'
            . '<i class="fa-solid fa-search"></i></button>'
            . '</div>'
            . '</div>'
            . '<div class="col-sm-6 col-md-4 col-lg mb-2">' . static::fabricantes() . '</div>'
            . '<div class="col-sm-6 col-md-4 col-lg mb-2">' . static::familias() . '</div>'
            . '<div class="col-sm-6 col-md-4 col-lg mb-2">' . static::orden() . '</div>'
            . '</div>'
            . '<div class="row g-2">'
            . '<div class="col-sm">'
            . '<div class="form-check">'
            . '<input type="checkbox" name="fp_vendido" value="1" class="form-check-input" id="vendido" onchange="return salesFormAction(\'find-product\', \'0\');">'
            . '<label class="form-check-label" for="vendido">' . Tools::trans('previously-sold-to-customer') . '</label>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '<div class="table-responsive" id="findProductList">' . static::renderProductList() . '</div>'
            . $newProductButton
            . '</div>'
            . '</div>'
            . '</div>'
            . $newProductModal;
    }

    protected static function orden(): string
    {
        return '<div class="input-group">'
            . '<span class="input-group-text"><i class="fa-solid fa-sort-amount-down-alt"></i></span>'
            . '<select name="fp_orden" class="form-select" onchange="return salesFormAction(\'find-product\', \'0\');">'
            . '<option value="">' . Tools::trans('sort') . '</option>'
            . '<option value="">------</option>'
            . '<option value="ref_asc">' . Tools::trans('reference') . '</option>'
            . '<option value="desc_asc">' . Tools::trans('description') . '</option>'
            . '<option value="price_desc">' . Tools::trans('price') . '</option>'
            . '<option value="stock_desc">' . Tools::trans('stock') . '</option>'
            . '</select>'
            . '</div>';
    }

    /**
     * Precio de venta con el impuesto del producto, igual que Variante::priceWithTax(),
     * pero a partir de los datos de la fila para no consultar cada producto.
     */
    protected static function priceWithTax(array $row): float
    {
        $iva = (float)Impuestos::get($row['codimpuesto'])->iva;

        // en los productos de segunda mano el impuesto se aplica solo sobre el margen
        if ($row['tipo'] === ProductType::SECOND_HAND) {
            $diff = $row['precio'] - $row['coste'];
            return round($row['precio'] + ($diff * $iva / 100), Producto::ROUND_DECIMALS);
        }

        return round($row['precio'] * (100 + $iva) / 100, Producto::ROUND_DECIMALS);
    }

    protected static function setProductsLastPrice(DataBase $db, array &$items): void
    {
        if (empty($items)) {
            return;
        }

        $references = [];
        foreach ($items as $item) {
            $references[] = $db->var2str($item['referencia']);
        }

        // obtenemos en una sola consulta los precios en facturas de este cliente, de la más reciente
        // a la más antigua: de cada referencia nos quedamos con la primera fila
        $sql = 'SELECT l.referencia, l.pvpunitario FROM lineasfacturascli l'
            . ' LEFT JOIN facturascli f ON f.idfactura = l.idfactura'
            . ' WHERE f.codcliente = ' . $db->var2str(self::$codcliente)
            . ' AND l.referencia IN (' . implode(',', $references) . ')'
            . ' ORDER BY f.fecha DESC, f.hora DESC, f.idfactura DESC';
        $prices = [];
        foreach ($db->select($sql) as $row) {
            $reference = mb_strtolower($row['referencia'], 'UTF8');
            if (!isset($prices[$reference])) {
                $prices[$reference] = $row['pvpunitario'];
            }
        }

        foreach ($items as $key => $item) {
            // si no hay facturas, asignamos el precio de venta
            $reference = mb_strtolower($item['referencia'], 'UTF8');
            $items[$key]['ultimo_precio'] = $prices[$reference] ?? $item['precio'];
        }
    }

    /**
     * Condición para que la palabra aparezca en la descripción del producto
     * o en alguno de los valores de atributo de la variante.
     *
     * Los valores de atributo que contienen la palabra se buscan antes, en una consulta aparte,
     * y se filtra la variante por sus identificadores. Una subconsulta correlacionada con la
     * variante obliga a la base de datos a recorrer toda la tabla de valores de atributo por
     * cada variante, y con catálogos grandes la búsqueda tarda minutos.
     *
     * @param string $word Palabra a buscar, ya en minúsculas.
     * @return string
     */
    protected static function wordFilter(string $word): string
    {
        $like = "LIKE '%" . $word . "%'";
        $filter = "LOWER(p.descripcion) " . $like;

        $ids = [];
        $dataBase = new DataBase();
        foreach ($dataBase->select("SELECT id FROM atributos_valores WHERE LOWER(descripcion) " . $like) as $row) {
            $ids[] = (int)$row['id'];
        }

        if (!empty($ids)) {
            $list = implode(',', $ids);
            foreach ([1, 2, 3, 4] as $num) {
                $filter .= " OR v.idatributovalor" . $num . " IN (" . $list . ")";
            }
        }

        return "(" . $filter . ")";
    }

    /**
     * Filtros comunes del listado de clientes: sin los dados de baja y, si el usuario
     * solo puede ver sus datos, únicamente los de su agente.
     *
     * @return Where[]
     */
    private static function customerWhere(User $user, ControllerPermissions $permissions): array
    {
        // ¿El usuario tiene permiso para ver todos los clientes?
        $showAll = false;
        foreach (RoleAccess::allFromUser($user->nick, 'EditCliente') as $access) {
            if (false === $access->onlyownerdata) {
                $showAll = true;
            }
        }

        $where = [Where::isNull('fechabaja')];
        if ($permissions->onlyOwnerData && !$showAll) {
            // Mantener alineado con OwnerDataTrait/getOwnerFilter si Cliente añade más criterios de propiedad.
            $where[] = Where::eq('codagente', $user->codagente);
            $where[] = Where::isNotNull('codagente');
        }
        return $where;
    }

    /**
     * Lista unificada (sin duplicados) de las columnas que los mods añaden al modal de clientes.
     *
     * @return string[]
     */
    private static function newCustomerFields(): array
    {
        $fields = [];
        foreach (self::$mods as $mod) {
            foreach ($mod->newCustomerFields() as $field) {
                if (false === in_array($field, $fields, true)) {
                    $fields[] = $field;
                }
            }
        }
        return $fields;
    }

    /**
     * Lista unificada (sin duplicados) de las columnas que los mods añaden al modal de productos.
     *
     * @return string[]
     */
    private static function newProductFields(): array
    {
        $fields = [];
        foreach (self::$mods as $mod) {
            foreach ($mod->newProductFields() as $field) {
                if (false === in_array($field, $fields, true)) {
                    $fields[] = $field;
                }
            }
        }
        return $fields;
    }

    /**
     * Renderiza las celdas añadidas por los mods a una fila del modal de clientes.
     * Recorre la misma lista de campos para todas las filas y emite una celda vacía
     * cuando ningún mod resuelve el campo, de forma que todas las filas tengan el mismo
     * número de columnas.
     *
     * @param Cliente $cli
     * @return string
     */
    private static function renderNewCustomer(Cliente $cli): string
    {
        $html = '';
        foreach (self::newCustomerFields() as $field) {
            $cell = null;
            foreach (self::$mods as $mod) {
                $cell = $mod->renderField($cli, $field);
                if ($cell !== null) {
                    break;
                }
            }
            $html .= $cell ?? '<td></td>';
        }
        return $html;
    }

    /**
     * Renderiza las celdas añadidas por los mods a una fila del modal de productos.
     *
     * @param array $row
     * @return string
     */
    private static function renderNewProduct(array $row): string
    {
        $html = '';
        foreach (self::newProductFields() as $field) {
            $cell = null;
            foreach (self::$mods as $mod) {
                $cell = $mod->renderField($row, $field);
                if ($cell !== null) {
                    break;
                }
            }
            $html .= $cell ?? '<td></td>';
        }
        return $html;
    }

    /**
     * Renderiza las cabeceras de las columnas añadidas por los mods al modal de productos.
     * Usa la misma lista de campos que renderNewProduct() para mantener alineadas cabecera y celdas.
     *
     * @return string
     */
    private static function renderNewProductHeads(): string
    {
        $html = '';
        foreach (self::newProductFields() as $field) {
            $cell = null;
            foreach (self::$mods as $mod) {
                $cell = $mod->renderFieldHead($field);
                if ($cell !== null) {
                    break;
                }
            }
            $html .= $cell ?? '<th></th>';
        }
        return $html;
    }

    private static function subfamilias(Familia $family, int $level = 1, array $visited = []): string
    {
        $visited[$family->codfamilia] = true;
        $options = '';
        foreach (Familias::children($family->codfamilia) as $fam) {
            if (isset($visited[$fam->codfamilia])) {
                continue;
            }

            $options .= '<option value="' . $fam->codfamilia . '">'
                . str_repeat('-', $level) . ' ' . $fam->descripcion
                . '</option>';

            // añadimos las subfamilias de forma recursiva
            $options .= static::subfamilias($fam, $level + 1, $visited);
        }

        return $options;
    }
}
