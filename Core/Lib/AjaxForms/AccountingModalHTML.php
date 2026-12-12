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

use FacturaScripts\Core\Model\User;
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Asiento;
use FacturaScripts\Dinamic\Model\Cuenta;
use FacturaScripts\Dinamic\Model\Subcuenta;

/**
 * Genera el HTML del modal de búsqueda de subcuentas del formulario de asientos
 * contables. Filtra las subcuentas por el ejercicio del asiento y por el texto
 * introducido, permitiendo ordenar los resultados por código, descripción o
 * saldo. Al pulsar sobre una fila se añade una nueva partida al asiento con esa
 * subcuenta.
 *
 * @author Carlos Garcia Gomez           <carlos@facturascripts.com>
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 */
class AccountingModalHTML
{
    /** @var string */
    protected static $orden;

    /** @var string */
    protected static $query;

    public static function apply(Asiento &$model, array $formData): void
    {
        self::$orden = $formData['fp_orden'] ?? 'ref_asc';
        self::$query = isset($formData['fp_query']) ? Tools::noHtml(mb_strtolower($formData['fp_query'], 'UTF8')) : '';
    }

    /**
     * Indica si el usuario puede crear subcuentas desde el buscador del asiento.
     */
    public static function canCreateSubaccount(Asiento $model, ?User $user = null): bool
    {
        $user = $user ?? Session::user();
        return $model->editable && $user->can('EditSubcuenta', 'update');
    }

    /**
     * Crea en el ejercicio del asiento la subcuenta indicada en el formulario de nueva subcuenta.
     * Devuelve null si no se ha podido crear.
     */
    public static function createSubaccount(Asiento $model, array $formData): ?Subcuenta
    {
        $code = $formData['newsubaccount_codsubcuenta'] ?? '';
        $description = $formData['newsubaccount_descripcion'] ?? '';
        if (false === is_string($code) || false === is_string($description)) {
            Tools::log()->warning('invalid-request');
            return null;
        }

        if (empty($model->codejercicio)) {
            $model->setDate($model->fecha);
        }

        $subaccount = new Subcuenta();
        $subaccount->codejercicio = $model->codejercicio;
        $subaccount->codsubcuenta = $subaccount->transformCodsubcuenta($code, $model->codejercicio);
        $subaccount->descripcion = trim($description);
        if ($subaccount->codsubcuenta === '') {
            Tools::log()->warning('field-required', ['%field%' => Tools::trans('code')]);
            return null;
        }

        // ¿ya existe en el ejercicio?
        $where = [
            Where::eq('codejercicio', $subaccount->codejercicio),
            Where::eq('codsubcuenta', $subaccount->codsubcuenta),
        ];
        if (Subcuenta::count($where) > 0) {
            Tools::log()->warning('record-already-exists');
            return null;
        }

        // la cuenta padre es la de código más largo con el que empieza la subcuenta
        $account = static::findParentAccount($subaccount->codsubcuenta, $subaccount->codejercicio);
        if (false === $account->exists()) {
            Tools::log()->warning('account-parent-error');
            return null;
        }

        $subaccount->codcuenta = $account->codcuenta;
        $subaccount->idcuenta = $account->idcuenta;
        return $subaccount->save() ? $subaccount : null;
    }

    public static function render(Asiento $model): string
    {
        return static::modalSubaccount($model);
    }

    public static function renderSubaccountList(Asiento $model): string
    {
        $tbody = '';
        foreach (static::getSubaccounts($model) as $subaccount) {
            $cssClass = $subaccount->saldo > 0 ? 'table-success clickableRow' : 'clickableRow';
            $code = static::html($subaccount->codsubcuenta);
            $description = static::html($subaccount->descripcion);
            $onclick = '$(\'#findSubaccountModal\').modal(\'hide\');'
                . ' return newLineAction(this.dataset.subaccount);';

            $tbody .= '<tr class="' . $cssClass . '" data-subaccount="' . $code . '" onclick="' . $onclick . '">'
                . '<td><b>' . $code . '</b> ' . $description . '</td>'
                . '<td class="text-end text-nowrap">' . Tools::money($subaccount->saldo) . '</td>'
                . '</tr>';
        }

        if (empty($tbody)) {
            $tbody .= '<tr class="table-warning"><td colspan="3">' . Tools::trans('no-data') . '</td></tr>';
        }

        return '<table class="table table-hover mb-0">'
            . '<thead>'
            . '<tr>'
            . '<th>' . Tools::trans('subaccount') . '</th>'
            . '<th class="text-end">' . Tools::trans('balance') . '</th>'
            . '</tr>'
            . '</thead>'
            . '<tbody>' . $tbody . '</tbody>'
            . '</table>';
    }

    protected static function findParentAccount(string $code, string $codejercicio): Cuenta
    {
        $account = new Cuenta();
        for ($length = strlen($code) - 1; $length > 0; $length--) {
            $where = [
                Where::eq('codejercicio', $codejercicio),
                Where::eq('codcuenta', substr($code, 0, $length)),
            ];
            if ($account->loadWhere($where)) {
                break;
            }
        }

        return $account;
    }

    protected static function getSubaccounts(Asiento $model): array
    {
        if (empty($model->codejercicio)) {
            $model->setDate($model->fecha);
        }
        $where = [Where::eq('codejercicio', $model->codejercicio)];
        if (self::$query) {
            $where[] = Where::xlike('descripcion|codsubcuenta', self::$query);
        }

        switch (self::$orden) {
            case 'desc_asc':
                $order = ['descripcion' => 'ASC'];
                break;

            case 'saldo_desc':
                $order = ['saldo' => 'DESC'];
                break;

            default:
                $order = ['codsubcuenta' => 'ASC'];
                break;
        }

        return Subcuenta::all($where, $order, 0, 50);
    }

    protected static function html(?string $text): string
    {
        $decoded = html_entity_decode($text ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return htmlspecialchars($decoded, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected static function modalNewSubaccount(): string
    {
        return '<div class="modal" id="newSubaccountModal" tabindex="-1" aria-hidden="true">'
            . '<div class="modal-dialog">'
            . '<div class="modal-content">'
            . '<div class="modal-header">'
            . '<h5 class="modal-title"><i class="fa-solid fa-book fa-fw me-1"></i> ' . Tools::trans('new-subaccount') . '</h5>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>'
            . '</div>'
            . '<div class="modal-body" onkeydown="return newSubaccountKeyDown(event);">'
            . '<div class="mb-3">'
            . '<label for="newSubaccountCode" class="form-label">' . Tools::trans('code') . '</label>'
            . '<input type="text" name="newsubaccount_codsubcuenta" id="newSubaccountCode" class="form-control"'
            . ' maxlength="15" autocomplete="off" required>'
            . '<div class="form-text">' . Tools::trans('account-dot-code') . '</div>'
            . '</div>'
            . '<div>'
            . '<label for="newSubaccountDescription" class="form-label">' . Tools::trans('description') . '</label>'
            . '<input type="text" name="newsubaccount_descripcion" id="newSubaccountDescription" class="form-control"'
            . ' maxlength="255" autocomplete="off" required>'
            . '</div>'
            . '</div>'
            . '<div class="modal-footer bg-light">'
            . '<button type="button" class="btn btn-secondary" onclick="return showSubaccountModal();">'
            . '<i class="fa-solid fa-arrow-left fa-fw"></i> ' . Tools::trans('back') . '</button>'
            . '<button type="button" class="btn btn-success btn-spin-action" onclick="return createSubaccountFromModal();">'
            . '<i class="fa-solid fa-save fa-fw"></i> ' . Tools::trans('save') . '</button>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>';
    }

    protected static function modalSubaccount(Asiento $model): string
    {
        $footer = '';
        $newSubaccountModal = '';
        if (static::canCreateSubaccount($model)) {
            $footer = '<div class="modal-footer bg-light justify-content-start">'
                . '<button type="button" class="btn btn-success" onclick="return showNewSubaccountModal();">'
                . '<i class="fa-solid fa-plus fa-fw"></i> ' . Tools::trans('new')
                . '</button>'
                . '</div>';
            $newSubaccountModal = static::modalNewSubaccount();
        }

        return '<div class="modal" id="findSubaccountModal" tabindex="-1" aria-hidden="true">'
            . '<div class="modal-dialog modal-xl">'
            . '<div class="modal-content">'
            . '<div class="modal-header">'
            . '<h5 class="modal-title"><i class="fa-solid fa-book fa-fw"></i> ' . Tools::trans('subaccounts') . '</h5>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close">'
            . ''
            . '</button>'
            . '</div>'
            . '<div class="modal-body">'
            . '<div class="row g-2">'
            . '<div class="col-sm">'
            . '<div class="input-group">'
            . '<input type="text" name="fp_query" class="form-control" id="findSubaccountInput" placeholder="' . Tools::trans('search')
            . '" oninput="return findSubaccountSearch(\'find-subaccount\', \'0\', this);"/>'
            . '<button class="btn btn-secondary" type="button" onclick="return accEntryFormAction(\'find-subaccount\', \'0\');"'
            . ' data-loading-text="<span class=\'spinner-border spinner-border-sm\' role=\'status\' aria-hidden=\'true\'></span>"><i class="fa-solid fa-search"></i></button>'
            . '</div>'
            . '</div>'
            . static::orden()
            . '</div>'
            . '</div>'
            . '<div class="table-responsive" id="findSubaccountList">' . static::renderSubaccountList($model) . '</div>'
            . $footer
            . '</div>'
            . '</div>'
            . '</div>'
            . $newSubaccountModal;
    }

    protected static function orden(): string
    {
        return '<div class="col-sm">'
            . '<div class="input-group">'
            . '<span class="input-group-text"><i class="fa-solid fa-sort-amount-down-alt"></i></span>'
            . '<select name="fp_orden" class="form-select" onchange="return accEntryFormAction(\'find-subaccount\', \'0\');">'
            . '<option value="code_asc">' . Tools::trans('code') . '</option>'
            . '<option value="desc_asc">' . Tools::trans('description') . '</option>'
            . '<option value="saldo_desc">' . Tools::trans('balance') . '</option>'
            . '</select>'
            . '</div>'
            . '</div>';
    }
}
