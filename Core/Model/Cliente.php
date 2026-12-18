<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2013-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use FacturaScripts\Core\DataSrc\Paises;
use FacturaScripts\Core\Lib\Vies;
use FacturaScripts\Core\Model\Base\EmailAndPhonesTrait;
use FacturaScripts\Core\Model\Base\FiscalNumberTrait;
use FacturaScripts\Core\Model\Base\GravatarTrait;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Core\Validator;
use FacturaScripts\Dinamic\Lib\RegimenIVA;
use FacturaScripts\Core\Lib\TaxExceptions;
use FacturaScripts\Dinamic\Model\Contacto as DinContacto;
use FacturaScripts\Dinamic\Model\CuentaBancoCliente as DinCuentaBancoCliente;
use FacturaScripts\Dinamic\Model\CuentaEspecial as DinCuentaEspecial;
use FacturaScripts\Dinamic\Model\FormaPago;
use FacturaScripts\Dinamic\Model\GrupoClientes as DinGrupoClientes;
use FacturaScripts\Dinamic\Model\Retencion;
use FacturaScripts\Dinamic\Model\Serie;
use FacturaScripts\Dinamic\Model\Subcuenta as DinSubcuenta;

/**
 * The client. You can have one or more associated addresses and accounts.
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
class Cliente extends ModelClass
{
    use ModelTrait;
    use EmailAndPhonesTrait;
    use FiscalNumberTrait;
    use GravatarTrait;

    const SPECIAL_ACCOUNT = 'CLIENT';

    /** @var string Código del agente comercial asignado al cliente. */
    public $codagente;

    /** @var string Código identificativo del cliente. */
    public $codcliente;

    /** @var string Código del grupo al que pertenece el cliente. */
    public $codgrupo;

    /** @var string Código de la forma de pago habitual del cliente. */
    public $codpago;

    /** @var string Código del proveedor vinculado al cliente. */
    public $codproveedor;

    /** @var string Código de la retención aplicable al cliente. */
    public $codretencion;

    /** @var string Código de la serie predeterminada para el cliente. */
    public $codserie;

    /** @var string Código de la subcuenta contable del cliente. */
    public $codsubcuenta;

    /** @var string Código de la tarifa de precios aplicada al cliente. */
    public $codtarifa;

    /** @var bool Indica si el cliente está dado de baja. */
    public $debaja;

    /** @var string Días preferidos de pago del cliente. */
    public $diaspago;

    /** @var string Código de la excepción de IVA aplicable al cliente. */
    public $excepcioniva;

    /** @var string Número de fax del cliente. */
    public $fax;

    /** @var string Fecha de alta del cliente. */
    public $fechaalta;

    /** @var string Fecha de baja del cliente. */
    public $fechabaja;

    /** @var integer Identificador del contacto predeterminado para envíos. */
    public $idcontactoenv;

    /** @var integer Identificador del contacto predeterminado para facturación. */
    public $idcontactofact;

    /** @var string Código del idioma preferido del cliente. */
    public $langcode;

    /** @var string Nombre comercial o nombre completo del cliente. */
    public $nombre;

    /** @var string Clave de operación de IVA aplicable al cliente. */
    public $operacion;

    /** @var string Observaciones internas sobre el cliente. */
    public $observaciones;

    /** @var bool Indica si el cliente es una persona física. */
    public $personafisica;

    /** @var string Razón social del cliente. */
    public $razonsocial;

    /** @var string Régimen de IVA aplicable al cliente. */
    public $regimeniva;

    /** @var float Riesgo comercial actualmente alcanzado por el cliente. */
    public $riesgoalcanzado;

    /** @var float Riesgo comercial máximo autorizado para el cliente. */
    public $riesgomax;

    /** @var string Sitio web del cliente. */
    public $web;

    public function checkVies(bool $msg = true): bool
    {
        $codiso = Paises::get($this->getDefaultAddress()->codpais)->codiso ?? '';
        return Vies::check($this->cifnif ?? '', $codiso, $msg) === 1;
    }

    public function clear(): void
    {
        parent::clear();
        $this->codretencion = Tools::settings('default', 'codretencion');
        $this->debaja = false;
        $this->fechaalta = Tools::date();
        $this->personafisica = true;
        $this->regimeniva = RegimenIVA::defaultValue();
        $this->tipoidfiscal = Tools::settings('default', 'tipoidfiscal');
    }

    /**
     * @param string $query
     * @param string $fieldCode
     * @param Where[] $where
     *
     * @return CodeModel[]
     */
    public function codeModelSearch(string $query, string $fieldCode = '', array $where = []): array
    {
        $field = empty($fieldCode) ? $this->primaryColumn() : $fieldCode;
        $fields = 'cifnif|codcliente|email|nombre|observaciones|razonsocial|telefono1|telefono2';
        $where[] = Where::like($fields, mb_strtolower($query, 'UTF8'));
        $where[] = Where::isNull('fechabaja');
        return CodeModel::all($this->tableName(), $field, $this->primaryDescriptionColumn(), false, $where);
    }

    /**
     * Returns an array with the addresses associated with this customer.
     *
     * @return DinContacto[]
     */
    public function getAddresses(): array
    {
        return DinContacto::allWhereEq($this->primaryColumn(), $this->id());
    }

    /**
     * Returns the bank accounts associated with this customer.
     *
     * @return DinCuentaBancoCliente[]
     */
    public function getBankAccounts(): array
    {
        return DinCuentaBancoCliente::allWhereEq($this->primaryColumn(), $this->id());
    }

    /**
     * Return the default billing or shipping address.
     *
     * @return DinContacto
     */
    public function getDefaultAddress(string $type = 'billing'): Contacto
    {
        $contact = new DinContacto();
        $id = $type === 'shipping' ? $this->idcontactoenv : $this->idcontactofact;
        $contact->load($id);
        return $contact;
    }

    public function getGroup(): GrupoClientes
    {
        $group = new DinGrupoClientes();
        $group->load($this->codgrupo);
        return $group;
    }

    /**
     * Returns the preferred payment days for this customer.
     *
     * @return array
     */
    public function getPaymentDays(): array
    {
        $days = [];
        foreach (explode(',', $this->diaspago . ',') as $str) {
            if (is_numeric(trim($str))) {
                $days[] = trim($str);
            }
        }

        return $days;
    }

    public function getSubcuenta(string $codejercicio, bool $crear): Subcuenta
    {
        // ya tiene una subcuenta asignada
        if ($this->codsubcuenta) {
            // buscamos la subcuenta para el ejercicio
            $subAccount = new DinSubcuenta();
            $where = [
                Where::eq('codsubcuenta', $this->codsubcuenta),
                Where::eq('codejercicio', $codejercicio),
            ];
            if ($subAccount->loadWhere($where)) {
                return $subAccount;
            }

            // no hemos encontrado la subcuenta
            // si no queremos crearla, devolvemos una vacía
            if (false === $crear) {
                return new DinSubcuenta();
            }

            // buscamos la cuenta especial
            $special = new DinCuentaEspecial();
            if (false === $special->load(static::SPECIAL_ACCOUNT)) {
                return new DinSubcuenta();
            }

            // ahora creamos la subcuenta
            return $special->getCuenta($codejercicio)->createSubcuenta($this->codsubcuenta, $this->razonsocial);
        }

        // ¿El grupo tiene subcuenta?
        $group = $this->getGroup();
        if ($group->codsubcuenta) {
            return $group->getSubcuenta($codejercicio, $crear);
        }

        // si no creamos la subcuenta, devolvemos una vacía
        return $crear ?
            $this->createSubcuenta($codejercicio) :
            new DinSubcuenta();
    }

    public function install(): string
    {
        // we need exits Contacto before, but we can't check it because it would create a cyclic check
        // we need to check Agente and GrupoClientes models before
        new Agente();
        new FormaPago();
        new GrupoClientes();
        new Retencion();
        new Serie();

        return parent::install();
    }

    public function irpf(): float
    {
        if (empty($this->codretencion)) {
            return 0.0;
        }

        $retention = new Retencion();
        if ($retention->load($this->codretencion)) {
            return $retention->porcentaje;
        }

        return 0.0;
    }

    public static function primaryColumn(): string
    {
        return 'codcliente';
    }

    public function primaryDescriptionColumn(): string
    {
        return 'nombre';
    }

    public static function tableName(): string
    {
        return 'clientes';
    }

    public function test(): bool
    {
        $this->debaja = !empty($this->fechabaja);
        if (empty($this->fechaalta)) {
            $this->fechaalta = Tools::date();
        }
        $this->fax = Tools::noHtml($this->fax) ?? '';
        $this->langcode = Tools::noHtml($this->langcode);
        $this->nombre = Tools::noHtml($this->nombre);
        $this->observaciones = Tools::noHtml($this->observaciones) ?? '';
        $this->razonsocial = Tools::noHtml($this->razonsocial);
        $this->regimeniva = Tools::noHtml($this->regimeniva);
        $this->web = Tools::noHtml($this->web);

        if (!empty($this->codcliente) && 1 !== preg_match('/^[A-Z0-9_\+\.\-]{1,10}$/i', $this->codcliente)) {
            Tools::log()->error(
                'invalid-alphanumeric-code',
                ['%value%' => $this->codcliente, '%column%' => 'codcliente', '%min%' => '1', '%max%' => '10']
            );
            return false;
        }

        if (empty($this->nombre)) {
            Tools::log()->warning(
                'field-can-not-be-null',
                ['%fieldName%' => 'nombre', '%tableName%' => static::tableName()]
            );
            return false;
        }

        if (empty($this->razonsocial)) {
            $this->razonsocial = $this->nombre;
        }

        // check if the web is a valid url
        if (!empty($this->web) && false === Validator::url($this->web)) {
            Tools::log()->warning('invalid-web', ['%web%' => $this->web]);
            return false;
        }

        if (false === TaxExceptions::isValidCombination($this->operacion, $this->excepcioniva, 'sales')) {
            Tools::log()->warning('invalid-operation-exception-combination');
            return false;
        }

        return parent::test() && $this->testFiscalNumber() && $this->testEmailAndPhones() && $this->testDiasPago();
    }

    protected function createSubcuenta(string $codejercicio): Subcuenta
    {
        // buscamos la cuenta especial
        $special = new DinCuentaEspecial();
        if (false === $special->load(static::SPECIAL_ACCOUNT)) {
            return new DinSubcuenta();
        }

        // buscamos la cuenta
        $cuenta = $special->getCuenta($codejercicio);
        if (empty($cuenta->codcuenta)) {
            return new DinSubcuenta();
        }

        // obtenemos un código de subcuenta libre
        $code = $cuenta->getFreeSubjectAccountCode($this);
        if (empty($code)) {
            return new DinSubcuenta();
        }

        // creamos la subcuenta
        $subAccount = $cuenta->createSubcuenta($code, $this->razonsocial);
        if (false === $subAccount->save()) {
            return new DinSubcuenta();
        }

        // guardamos el código de subcuenta
        $this->codsubcuenta = $subAccount->codsubcuenta;
        $this->save();

        return $subAccount;
    }

    /**
     * Crea el contacto por defecto, si no tiene uno asignado.
     */
    protected function onInsert(): void
    {
        if (empty($this->idcontactofact)) {
            $parts = explode(' ', $this->nombre);

            // creates new contact
            $contact = new DinContacto();
            $contact->apellidos = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '';
            $contact->cifnif = $this->cifnif;
            $contact->codagente = $this->codagente;
            $contact->codcliente = $this->codcliente;
            $contact->descripcion = $this->nombre;
            $contact->email = $this->email;
            $contact->empresa = $this->razonsocial;
            $contact->nombre = $parts[0];
            $contact->personafisica = $this->personafisica;
            $contact->telefono1 = $this->telefono1;
            $contact->telefono2 = $this->telefono2;
            $contact->tipoidfiscal = $this->tipoidfiscal;
            if ($contact->save()) {
                $this->idcontactofact = $contact->idcontacto;
                $this->save();
            }
        }

        parent::onInsert();
    }

    /**
     * Traslada al contacto por defecto (idcontactofact) los cambios de email y teléfonos,
     * porque SendMail usa el email de ese contacto antes que el del cliente.
     *
     * Solo se copian los campos modificados en los que el contacto conservaba el valor
     * anterior, para respetar los datos que se hayan cambiado a propósito en el contacto.
     *
     * El sentido contrario (del contacto al cliente) está en EditContacto::updateRelations()
     * y solo se ejecuta cuando el usuario edita el contacto desde esa pantalla. No hay
     * bucle: guardar el contacto desde aquí no guarda el cliente, y cuando EditContacto
     * guarda el cliente, el contacto ya tiene el valor nuevo y no se vuelve a escribir.
     */
    protected function onUpdate(): void
    {
        $contact = new DinContacto();
        $update = false;
        foreach (['email', 'telefono1', 'telefono2'] as $field) {
            $oldValue = (string)$this->getOriginal($field);
            if (false === $this->isDirty($field) || (string)$this->{$field} === $oldValue) {
                continue;
            }

            // cargamos el contacto solamente si hay cambios
            if (empty($contact->idcontacto) && false === $contact->load($this->idcontactofact)) {
                break;
            }

            if ((string)$contact->{$field} === $oldValue) {
                $contact->{$field} = $this->{$field};
                $update = true;
            }
        }

        if ($update) {
            $contact->save();
        }

        parent::onUpdate();
    }

    protected function saveInsert(): bool
    {
        if (empty($this->codcliente)) {
            $this->codcliente = (string)$this->newCode();
        }

        return parent::saveInsert();
    }

    protected function testDiasPago(): bool
    {
        $arrayDias = [];
        foreach (explode(',', $this->diaspago ?? '') as $day) {
            if ((int)$day >= 1 && (int)$day <= 31) {
                $arrayDias[] = (int)$day;
            }
        }
        $this->diaspago = empty($arrayDias) ? null : implode(',', $arrayDias);

        return true;
    }
}
