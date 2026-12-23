<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2022-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Test\Core\Model;

use FacturaScripts\Core\Lib\Vies;
use FacturaScripts\Core\Model\Cliente;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class ClienteTest extends TestCase
{
    use LogErrorsTrait;

    public function testCreate(): void
    {
        $cliente = new Cliente();
        $cliente->nombre = 'Test';
        $cliente->cifnif = '12345678A';
        $this->assertTrue($cliente->save(), 'cliente-cant-save');
        $this->assertNotNull($cliente->id(), 'cliente-not-stored');
        $this->assertTrue($cliente->exists(), 'cliente-cant-persist');

        // razón social es igual a nombre
        $this->assertEquals($cliente->nombre, $cliente->razonsocial);

        // comprobamos que se ha creado una dirección por defecto
        $addresses = $cliente->getAddresses();
        $this->assertCount(1, $addresses, 'cliente-default-address-not-created');
        foreach ($addresses as $address) {
            $this->assertEquals($address->cifnif, $cliente->cifnif);
            $this->assertEquals($address->codagente, $cliente->codagente);
            $this->assertEquals($address->codcliente, $cliente->codcliente);
            $this->assertEquals($address->idcontacto, $cliente->idcontactofact);
        }

        // eliminamos
        $this->assertTrue($cliente->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($cliente->delete(), 'cliente-cant-delete');
    }

    public function testCantCreateEmpty(): void
    {
        $cliente = new Cliente();
        $cliente->nombre = '';
        $cliente->cifnif = '';
        $this->assertFalse($cliente->save(), 'cliente-can-save');

        // el cliente no existe
        $this->assertFalse($cliente->exists(), 'cliente-persisted');
    }

    public function testMaxLengthCountsCharacters(): void
    {
        // 100 caracteres, aunque ocupen 200 bytes
        $customer = new Cliente();
        $customer->cifnif = '';
        $customer->nombre = str_repeat('ñ', 100);
        $this->assertTrue($customer->save(), 'customer-cant-save');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testBadEmail(): void
    {
        $cliente = new Cliente();
        $cliente->nombre = 'Test';
        $cliente->cifnif = '12345678A';
        $cliente->email = 'bademail';
        $this->assertFalse($cliente->save(), 'cliente-can-save');

        // el cliente no existe
        $this->assertFalse($cliente->exists(), 'cliente-persisted');

        // probamos con un email correcto
        $cliente->email = 'pepe@facturascripts.com';
        $this->assertTrue($cliente->save(), 'cliente-cant-save');

        // eliminamos
        $this->assertTrue($cliente->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($cliente->delete(), 'cliente-cant-delete');
    }

    public function testHtmlOnFields(): void
    {
        $cliente = new Cliente();
        $cliente->nombre = '<test>';
        $cliente->cifnif = '<test>';
        $cliente->razonsocial = '<test>';
        $cliente->telefono1 = '<test>';
        $cliente->telefono2 = '<test>';
        $cliente->fax = '<test>';
        $cliente->observaciones = '<test>';
        $cliente->regimeniva = '<test>';
        $this->assertTrue($cliente->save(), 'cliente-cant-save');

        // comprobamos que el html se ha escapado
        $this->assertEquals('&lt;test&gt;', $cliente->nombre, 'html-not-escaped-on-nombre');
        $this->assertEquals('&lt;test&gt;', $cliente->cifnif, 'html-not-escaped-on-cifnif');
        $this->assertEquals('&lt;test&gt;', $cliente->razonsocial, 'html-not-escaped-on-razonsocial');
        $this->assertEquals('&lt;test&gt;', $cliente->telefono1, 'html-not-escaped-on-telefono1');
        $this->assertEquals('&lt;test&gt;', $cliente->telefono2, 'html-not-escaped-on-telefono2');
        $this->assertEquals('&lt;test&gt;', $cliente->fax, 'html-not-escaped-on-fax');
        $this->assertEquals('&lt;test&gt;', $cliente->observaciones, 'html-not-escaped-on-observaciones');
        $this->assertEquals('&lt;test&gt;', $cliente->regimeniva, 'html-not-escaped-on-regimeniva');

        // eliminamos
        $this->assertTrue($cliente->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($cliente->delete(), 'cliente-cant-delete');
    }

    public function testBadWeb(): void
    {
        $cliente = new Cliente();
        $cliente->nombre = 'Test';
        $cliente->cifnif = '12345678A';
        $cliente->web = 'javascript:alert(origin)';
        $this->assertFalse($cliente->save(), 'cliente-can-save-bad-web');

        // javascript con forma de url
        $cliente->web = 'javascript://example.com//%0aalert(document.domain);//';
        $this->assertFalse($cliente->save(), 'cliente-can-save-bad-web-2');

        // javascript con mayúsculas
        $cliente->web = 'jAvAsCriPt://sadas.com/%0aalert(11);//';
        $this->assertFalse($cliente->save(), 'cliente-can-save-bad-web-3');
    }

    public function testGoodWeb(): void
    {
        $cliente = new Cliente();
        $cliente->nombre = 'Test';
        $cliente->cifnif = '12345678A';
        $cliente->web = 'https://www.example.com';
        $this->assertTrue($cliente->save(), 'cliente-cant-save-web');
        $this->assertTrue($cliente->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($cliente->delete(), 'cliente-cant-delete');
    }

    public function testNotNullFields(): void
    {
        $cliente = new Cliente();
        $cliente->nombre = 'Test';
        $cliente->cifnif = '12345678A';
        $this->assertTrue($cliente->save(), 'cliente-cant-save');

        // comprobamos que los teléfonos, fax, email y observaciones no sean nulos
        $this->assertNotNull($cliente->telefono1, 'telefono1-is-null');
        $this->assertNotNull($cliente->telefono2, 'telefono2-is-null');
        $this->assertNotNull($cliente->fax, 'fax-is-null');
        $this->assertNotNull($cliente->email, 'email-is-null');
        $this->assertNotNull($cliente->observaciones, 'observaciones-is-null');

        // eliminamos
        $this->assertTrue($cliente->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($cliente->delete(), 'cliente-cant-delete');
    }

    public function testPaymentDays(): void
    {
        // creamos un cliente sin días de pago
        $cliente = new Cliente();
        $cliente->nombre = 'Test';
        $cliente->cifnif = '12345678A';

        // comprobamos que no tiene días de pago
        $this->assertEmpty($cliente->getPaymentDays(), 'cliente-has-payment-days');

        // añadimos un día de pago
        $cliente->diaspago = '1';
        $this->assertEquals([1], $cliente->getPaymentDays(), 'cliente-has-payment-days');

        // añadimos un segundo día de pago
        $cliente->diaspago = '1,5';
        $this->assertEquals([1, 5], $cliente->getPaymentDays(), 'cliente-has-payment-days');
    }

    public function testVies(): void
    {
        // si el país no es España, saltamos el test
        if (Tools::config('codpais') !== 'ESP') {
            $this->markTestSkipped('country-is-not-spain');
        }

        // creamos un cliente sin cifnif
        $cliente = new Cliente();
        $cliente->nombre = 'Test';
        $cliente->cifnif = '';
        $this->assertTrue($cliente->save());

        // simulamos respuesta de VIES en lugar de pegarle al servicio real:
        // los tests del modelo sólo deben verificar que checkVies() mapea
        // RESULT_VALID -> true y cualquier otro resultado -> false.
        try {
            // sin cifnif (o cualquier error de VIES) -> false
            Vies::simulateViesResponse(Vies::RESULT_ERROR);
            $this->assertFalse($cliente->checkVies());

            // asignamos dirección de Portugal
            $address = $cliente->getDefaultAddress();
            $address->codpais = 'PRT';
            $this->assertTrue($address->save());

            // cifnif inválido -> false
            $cliente->cifnif = '12345678A';
            Vies::simulateViesResponse(Vies::RESULT_INVALID);
            $this->assertFalse($cliente->checkVies());

            // cifnif válido -> true
            $cliente->cifnif = '503297887';
            Vies::simulateViesResponse(Vies::RESULT_VALID);
            $this->assertTrue($cliente->checkVies());
        } finally {
            Vies::simulateViesResponse(null);
        }

        // eliminamos
        $this->assertTrue($address->delete());
        $this->assertTrue($cliente->delete());
    }

    public function testHasColumn(): void
    {
        $cliente = new Cliente();

        // comprobamos que tiene las columnas esperadas
        $this->assertTrue($cliente->hasColumn('nombre'), 'cliente-should-have-nombre-column');
        $this->assertTrue($cliente->hasColumn('cifnif'), 'cliente-should-have-cifnif-column');
        $this->assertTrue($cliente->hasColumn('codcliente'), 'cliente-should-have-codcliente-column');
        $this->assertTrue($cliente->hasColumn('email'), 'cliente-should-have-email-column');
        $this->assertTrue($cliente->hasColumn('telefono1'), 'cliente-should-have-telefono1-column');
        $this->assertTrue($cliente->hasColumn('razonsocial'), 'cliente-should-have-razonsocial-column');

        // comprobamos que no tiene columnas que no existen
        $this->assertFalse($cliente->hasColumn('columna_inexistente'), 'cliente-should-not-have-columna_inexistente');
        $this->assertFalse($cliente->hasColumn('total'), 'cliente-should-not-have-total-column');
        $this->assertFalse($cliente->hasColumn(''), 'cliente-should-not-have-empty-column');
    }

    public function testIsDirtyWithFormValues(): void
    {
        // creamos un cliente
        $cliente = new Cliente();
        $cliente->nombre = 'Test Dirty';
        $cliente->cifnif = '12345678A';
        $cliente->riesgomax = 100;
        $this->assertTrue($cliente->save(), 'cliente-cant-save');

        // lo cargamos de nuevo
        $cliente2 = new Cliente();
        $this->assertTrue($cliente2->load($cliente->id()), 'cliente-cant-load');
        $this->assertFalse($cliente2->isDirty(), 'cliente-is-dirty-after-load');

        // asignamos los mismos valores tal y como llegan desde un formulario
        $cliente2->idcontactofact = (string)$cliente2->idcontactofact;
        $cliente2->riesgomax = '100';
        $cliente2->debaja = '0';
        $cliente2->fechaalta = date('Y-m-d', strtotime($cliente2->fechaalta));
        $cliente2->fechabaja = '';

        // no debe estar modificado
        $this->assertFalse($cliente2->isDirty(), 'cliente-is-dirty-with-form-values');
        $this->assertEmpty($cliente2->getDirty(), 'cliente-getdirty-not-empty-with-form-values');

        // un entero asignado como decimal tampoco es un cambio
        $cliente2->idcontactofact = (float)$cliente2->idcontactofact;
        $this->assertFalse($cliente2->isDirty('idcontactofact'), 'cliente-idcontactofact-is-dirty-as-float');

        // modificamos el riesgo máximo y la fecha de alta
        $cliente2->riesgomax = '150';
        $cliente2->fechaalta = '2020-01-15';
        $this->assertTrue($cliente2->isDirty(), 'cliente-is-not-dirty-after-modify');
        $this->assertTrue($cliente2->isDirty('riesgomax'), 'cliente-riesgomax-is-not-dirty');
        $this->assertTrue($cliente2->isDirty('fechaalta'), 'cliente-fechaalta-is-not-dirty');
        $dirty = array_keys($cliente2->getDirty());
        sort($dirty);
        $this->assertEquals(['fechaalta', 'riesgomax'], $dirty, 'cliente-getdirty-bad-fields');

        // eliminamos
        $this->assertTrue($cliente->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($cliente->delete(), 'cliente-cant-delete');
    }

    public function testUpdateDefaultContact(): void
    {
        // creamos con email y teléfonos
        $cliente = new Cliente();
        $cliente->nombre = 'Test Contact Sync';
        $cliente->cifnif = '12345678A';
        $cliente->email = 'old@example.com';
        $cliente->telefono1 = '600000001';
        $cliente->telefono2 = '600000002';
        $this->assertTrue($cliente->save(), 'cliente-cant-save');

        // el contacto por defecto tiene los mismos datos
        $contact = $cliente->getDefaultAddress();
        $this->assertEquals('old@example.com', $contact->email);
        $this->assertEquals('600000001', $contact->telefono1);
        $this->assertEquals('600000002', $contact->telefono2);

        // recargamos, cambiamos email y teléfono1: el contacto se actualiza
        $this->assertTrue($cliente->load($cliente->id()));
        $cliente->email = 'new@example.com';
        $cliente->telefono1 = '611111111';
        $this->assertTrue($cliente->save(), 'cliente-cant-update');
        $contact = $cliente->getDefaultAddress();
        $this->assertEquals('new@example.com', $contact->email, 'contact-email-not-updated');
        $this->assertEquals('611111111', $contact->telefono1, 'contact-phone1-not-updated');
        $this->assertEquals('600000002', $contact->telefono2, 'contact-phone2-changed');

        // si el contacto tiene un email propio, no se sobrescribe
        $contact->email = 'own@example.com';
        $this->assertTrue($contact->save(), 'contact-cant-save');
        $this->assertTrue($cliente->load($cliente->id()));
        $cliente->email = 'newer@example.com';
        $cliente->telefono2 = '622222222';
        $this->assertTrue($cliente->save(), 'cliente-cant-update-2');
        $contact = $cliente->getDefaultAddress();
        $this->assertEquals('own@example.com', $contact->email, 'contact-own-email-overwritten');
        $this->assertEquals('622222222', $contact->telefono2, 'contact-phone2-not-updated');

        // al vaciar el teléfono, el contacto también lo pierde
        $cliente->telefono1 = '';
        $this->assertTrue($cliente->save(), 'cliente-cant-update-3');
        $this->assertEmpty($cliente->getDefaultAddress()->telefono1, 'contact-phone1-not-emptied');

        // eliminamos
        $this->assertTrue($cliente->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($cliente->delete(), 'cliente-cant-delete');
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
