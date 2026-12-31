<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2015-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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
use FacturaScripts\Dinamic\Model\Cliente as DinCliente;
use FacturaScripts\Dinamic\Model\Proveedor as DinProveedor;

/**
 * Un contacto o dirección. Puede estar vinculado a un cliente (codcliente)
 * o a un proveedor (codproveedor), y ser su contacto por defecto.
 *
 * Sincronización de email, telefono1 y telefono2 con el cliente o proveedor:
 * - Del cliente o proveedor al contacto por defecto: automática. Cliente::onUpdate()
 *   y Proveedor::onUpdate() trasladan los cambios, solo en los campos donde el
 *   contacto conservaba el valor anterior.
 * - Del contacto al cliente o proveedor: este modelo no la hace. Guardar un contacto
 *   nunca modifica su cliente o proveedor; si tu código lo necesita, debe hacerlo él,
 *   como EditContacto::updateRelations() cuando el usuario edita el contacto.
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
class Contacto extends ModelClass
{
    use ModelTrait;
    use EmailAndPhonesTrait;
    use FiscalNumberTrait;
    use GravatarTrait;

    /** @var bool Indica si el contacto ha aceptado la política de privacidad. */
    public $aceptaprivacidad;

    /** @var bool Indica si el contacto acepta comunicaciones de marketing. */
    public $admitemarketing;

    /** @var string Apartado de correos del contacto. */
    public $apartado;

    /** @var string Apellidos del contacto. */
    public $apellidos;

    /** @var string Cargo o puesto del contacto. */
    public $cargo;

    /** @var string Ciudad de la dirección del contacto. */
    public $ciudad;

    /** @var string Código del agente comercial vinculado al contacto. */
    public $codagente;

    /** @var string Código del cliente vinculado al contacto. */
    public $codcliente;

    /** @var string Código del país de la dirección del contacto. */
    public $codpais;

    /** @var string Código postal de la dirección del contacto. */
    public $codpostal;

    /** @var string Código del proveedor vinculado al contacto. */
    public $codproveedor;

    /** @var string Descripción identificativa del contacto. */
    public $descripcion;

    /** @var string Dirección postal del contacto. */
    public $direccion;

    /** @var string Empresa a la que pertenece el contacto. */
    public $empresa;

    /** @var string Fecha de alta del contacto. */
    public $fechaalta;

    /** @var int Identificador único del contacto. */
    public $idcontacto;

    /** @var string Código del idioma preferido del contacto. */
    public $langcode;

    /** @var string Nombre del contacto. */
    public $nombre;

    /** @var string Observaciones internas sobre el contacto. */
    public $observaciones;

    /** @var bool Indica si el contacto es una persona física. */
    public $personafisica;

    /** @var string Provincia de la dirección del contacto. */
    public $provincia;

    /** @var bool Indica si los datos del contacto han sido verificados. */
    public $verificado;

    /** @var string Sitio web del contacto. */
    public $web;

    public function checkVies(bool $msg = true): bool
    {
        $codiso = Paises::get($this->codpais)->codiso ?? '';
        return Vies::check($this->cifnif ?? '', $codiso, $msg) === 1;
    }

    public function clear(): void
    {
        parent::clear();
        $this->aceptaprivacidad = false;
        $this->admitemarketing = false;
        $this->codpais = Tools::settings('default', 'codpais');
        $this->fechaalta = Tools::date();
        $this->personafisica = true;
        $this->tipoidfiscal = Tools::settings('default', 'tipoidfiscal');
        $this->verificado = false;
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
        $results = [];
        $field = empty($fieldCode) ? $this->primaryColumn() : $fieldCode;
        $fields = 'apellidos|cifnif|descripcion|email|empresa|nombre|observaciones|telefono1|telefono2';
        $where[] = Where::like($fields, mb_strtolower($query, 'UTF8'));
        foreach ($this->all($where) as $item) {
            $results[] = new CodeModel(['code' => $item->{$field}, 'description' => $item->fullName()]);
        }
        return $results;
    }

    public function country(): string
    {
        return Tools::fixHtml(Paises::get($this->codpais)->nombre) ?? $this->codpais ?? '';
    }

    /**
     * Returns full name.
     *
     * @return string
     */
    public function fullName(): string
    {
        return $this->nombre . ' ' . $this->apellidos;
    }

    public function getCustomer(bool $create = true): Cliente
    {
        $cliente = new DinCliente();
        if ($this->codcliente && $cliente->load($this->codcliente)) {
            return $cliente;
        }

        if ($create) {
            // creates a new customer
            $cliente->cifnif = $this->cifnif ?? '';
            $cliente->codagente = $this->codagente;
            $cliente->codproveedor = $this->codproveedor;
            $cliente->email = $this->email;
            $cliente->idcontactoenv = $this->idcontacto;
            $cliente->idcontactofact = $this->idcontacto;
            $cliente->langcode = $this->langcode;
            $cliente->nombre = $this->fullName();
            $cliente->observaciones = $this->observaciones;
            $cliente->personafisica = $this->personafisica;
            $cliente->razonsocial = empty($this->empresa) ? $this->fullName() : $this->empresa;
            $cliente->telefono1 = $this->telefono1;
            $cliente->telefono2 = $this->telefono2;
            $cliente->tipoidfiscal = $this->tipoidfiscal;
            $cliente->web = $this->web;
            if ($cliente->save()) {
                $this->codcliente = $cliente->codcliente;
                $this->save();
            }
        }

        return $cliente;
    }

    public function getSupplier(bool $create = true): Proveedor
    {
        $proveedor = new DinProveedor();
        if ($this->codproveedor && $proveedor->load($this->codproveedor)) {
            return $proveedor;
        }

        if ($create) {
            // creates a new supplier
            $proveedor->cifnif = $this->cifnif ?? '';
            $proveedor->codcliente = $this->codcliente;
            $proveedor->email = $this->email;
            $proveedor->idcontacto = $this->idcontacto;
            $proveedor->langcode = $this->langcode;
            $proveedor->nombre = $this->fullName();
            $proveedor->observaciones = $this->observaciones;
            $proveedor->personafisica = $this->personafisica;
            $proveedor->razonsocial = empty($this->empresa) ? $this->fullName() : $this->empresa;
            $proveedor->telefono1 = $this->telefono1;
            $proveedor->telefono2 = $this->telefono2;
            $proveedor->tipoidfiscal = $this->tipoidfiscal;
            $proveedor->web = $this->web;
            if ($proveedor->save()) {
                $this->codproveedor = $proveedor->codproveedor;
                $this->save();
            }
        }

        return $proveedor;
    }

    public function install(): string
    {
        // we need this models to be checked before
        new Agente();
        new Cliente();
        new Pais();
        new Proveedor();

        return parent::install();
    }

    /**
     * Indica si es el contacto predeterminado de facturación o de envío de algún cliente.
     * Los controladores lo usan para impedir que el usuario lo elimine por error;
     * delete() no lo comprueba: desvincula el contacto de sus clientes y lo elimina.
     */
    public function isCustomerDefault(): bool
    {
        if (empty($this->idcontacto)) {
            return false;
        }

        return DinCliente::table()->whereEq('idcontactofact', $this->idcontacto)->count() > 0
            || DinCliente::table()->whereEq('idcontactoenv', $this->idcontacto)->count() > 0;
    }

    /**
     * Indica si es el contacto predeterminado de algún proveedor. Igual que con
     * isCustomerDefault(), solo los controladores impiden eliminarlo.
     */
    public function isSupplierDefault(): bool
    {
        if (empty($this->idcontacto)) {
            return false;
        }

        return DinProveedor::table()->whereEq('idcontacto', $this->idcontacto)->count() > 0;
    }

    protected function onDelete(): void
    {
        // desvinculamos el contacto de los clientes y proveedores
        DinCliente::table()
            ->whereEq('idcontactoenv', $this->idcontacto)
            ->update(['idcontactoenv' => null]);

        DinCliente::table()
            ->whereEq('idcontactofact', $this->idcontacto)
            ->update(['idcontactofact' => null]);

        DinProveedor::table()
            ->whereEq('idcontacto', $this->idcontacto)
            ->update(['idcontacto' => null]);

        parent::onDelete();
    }

    public static function primaryColumn(): string
    {
        return 'idcontacto';
    }

        /**
     * Devuelve la descripción del contacto o, si está vacía, su nombre y apellidos.
     *
     * @return string
     */
    public function primaryDescription(): string
    {
        return empty($this->descripcion) ? trim($this->fullName()) : $this->descripcion;
    }

    public function primaryDescriptionColumn(): string
    {
        return 'descripcion';
    }

    public static function tableName(): string
    {
        return 'contactos';
    }

    public function test(): bool
    {
        if (empty($this->nombre) && empty($this->email) && empty($this->direccion)) {
            Tools::log()->warning('empty-contact-data');
            return false;
        }

        // si no hay descripción, la generamos a partir del nombre o la dirección,
        // recortada a la longitud de la columna (100), que es menor que la de ambos campos
        if (empty($this->descripcion)) {
            $description = empty($this->codcliente) && empty($this->codproveedor) ?
                $this->fullName() :
                $this->direccion;
            $this->descripcion = Tools::textBreak($description, 100);
        }

        $this->apartado = Tools::noHtml($this->apartado) ?? '';
        $this->apellidos = Tools::noHtml($this->apellidos) ?? '';
        $this->cargo = Tools::noHtml($this->cargo) ?? '';
        $this->ciudad = Tools::noHtml($this->ciudad) ?? '';
        $this->codpostal = Tools::noHtml($this->codpostal) ?? '';
        $this->descripcion = Tools::noHtml($this->descripcion);
        $this->direccion = Tools::noHtml($this->direccion) ?? '';
        $this->empresa = Tools::noHtml($this->empresa) ?? '';
        $this->langcode = Tools::noHtml($this->langcode) ?? '';
        $this->nombre = Tools::noHtml($this->nombre) ?? '';
        $this->observaciones = Tools::noHtml($this->observaciones) ?? '';
        $this->provincia = Tools::noHtml($this->provincia) ?? '';
        $this->web = Tools::noHtml($this->web) ?? '';

        // comprobamos si la web es una url válida
        if (!empty($this->web) && false === Validator::url($this->web)) {
            Tools::log()->warning('invalid-web', ['%web%' => $this->web]);
            return false;
        }

        return parent::test() && $this->testEmailAndPhones() && $this->testFiscalNumber();
    }

    public function url(string $type = 'auto', string $list = 'ListCliente?activetab=List'): string
    {
        return parent::url($type, $list);
    }
}
