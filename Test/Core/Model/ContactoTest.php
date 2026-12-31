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

namespace FacturaScripts\Test\Core\Model;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Lib\Vies;
use FacturaScripts\Core\Model\CodeModel;
use FacturaScripts\Core\Model\Contacto;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class ContactoTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    public function testBadEmail(): void
    {
        $contact = new Contacto();
        $contact->email = 'pepe-mail';
        $this->assertFalse($contact->save(), 'contact-can-save-bad-email');

        // probamos un email correcto
        $contact->email = 'pepe@facturascripts.com';
        $this->assertTrue($contact->save(), 'contact-cant-save-good-email');

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
    }

    public function testCantCreateEmpty(): void
    {
        $contact = new Contacto();
        $contact->nombre = '';
        $contact->apellidos = '';
        $contact->email = '';
        $contact->descripcion = '';
        $contact->direccion = '';
        $this->assertFalse($contact->save(), 'contact-cant-save-empty');
    }

    public function testCodeModelSearch(): void
    {
        $contact1 = $this->getRandomContact();
        $contact1->save();

        $contact2 = $this->getRandomContact();
        $contact2->save();

        // Sin pasar ningún parámetro de búsqueda debe devolver todos los registros
        $query = '';
        $fieldCode = '';
        $results = (new Contacto())->codeModelSearch($query, $fieldCode, []);
        $this->assertCount(count((new Contacto())->all()), $results);

        // Pasando el nombre del primer contacto debe devolver solo un registro
        $query = $contact1->nombre;
        $fieldCode = '';
        $results = (new Contacto())->codeModelSearch($query, $fieldCode, []);
        $this->assertCount(1, $results);
        $this->assertEquals($contact1->descripcion, trim($results[0]->description));

        // Pasando un valor que no existe no devuelve ningún contacto
        $query = 'dummy-text';
        $fieldCode = '';
        $results = (new Contacto())->codeModelSearch($query, $fieldCode, []);
        $this->assertCount(0, $results);

        // Pasando una cláusula where devuelve el resultado de la consulta
        $query = '';
        $fieldCode = '';
        $where = [Where::eq('empresa', $contact2->empresa)];
        $results = (new Contacto())->codeModelSearch($query, $fieldCode, $where);
        $this->assertCount(1, $results);
        $this->assertEquals($contact2->descripcion, trim($results[0]->description));

        $contact1->delete();
        $contact2->delete();
    }

    public function testCountry(): void
    {
        $contacto = new Contacto();
        $contacto->codpais = 'ESP';
        $this->assertContains($contacto->country(), ['España', 'Spain']);

        $contacto->codpais = 'ABW';
        $this->assertContains($contacto->country(), ['Aruba']);

        $contacto->codpais = 'WRONG-COD-PAIS';
        $this->assertEquals('WRONG-COD-PAIS', $contacto->country());
    }

    public function testCreate(): void
    {
        $contact = new Contacto();
        $contact->nombre = 'Test';
        $contact->apellidos = 'Contact';
        $this->assertTrue($contact->save(), 'contact-cant-save');
        $this->assertNotNull($contact->primaryColumnValue(), 'contact-not-stored');
        $this->assertTrue($contact->exists(), 'contact-cant-persist');
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
    }

    public function testCreateCustomerAddress(): void
    {
        // creamos un cliente
        $customer = $this->getRandomCustomer('ContactoTest');
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // comprobamos que el cliente tiene 1 dirección asociada
        $this->assertCount(1, $customer->getAddresses(), 'customer-address-cant-save');

        // creamos un contacto y lo asociamos al cliente
        $contact = new Contacto();
        $contact->codcliente = $customer->codcliente;
        $contact->direccion = 'Test';
        $this->assertTrue($contact->save(), 'customer-address-cant-save');

        // comprobamos que ahora el cliente tiene 2 direcciones asociadas
        $this->assertCount(2, $customer->getAddresses(), 'customer-address-cant-save');

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testCreateEmail(): void
    {
        $contact = new Contacto();
        $contact->email = 'pepe@test.es';
        $this->assertTrue($contact->save(), 'contact-cant-save');

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
    }

    public function testCreateSupplierAddress(): void
    {
        // creamos un proveedor
        $supplier = $this->getRandomSupplier('ContactoTest');
        $this->assertTrue($supplier->save(), 'supplier-cant-save');

        // comprobamos que el proveedor tiene 1 dirección asociada
        $this->assertCount(1, $supplier->getAddresses(), 'supplier-address-cant-save');

        // creamos un contacto y lo asociamos al proveedor
        $contact = new Contacto();
        $contact->codproveedor = $supplier->codproveedor;
        $contact->direccion = 'Test';
        $this->assertTrue($contact->save(), 'supplier-address-cant-save');

        // comprobamos que ahora el proveedor tiene 2 direcciones asociadas
        $this->assertCount(2, $supplier->getAddresses(), 'supplier-address-cant-save');

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
        $this->assertTrue($supplier->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($supplier->delete(), 'supplier-cant-delete');
    }

    public function testDeleteUnlinksCustomersAndSuppliers(): void
    {
        // creamos un contacto
        $contacto = new Contacto();
        $contacto->nombre = 'Test Contacto';
        $this->assertTrue($contacto->save(), 'contact-cant-save');

        // creamos dos clientes vinculados al contacto
        $cliente = $this->getRandomCustomer('ContactoTest');
        $cliente->idcontactoenv = $contacto->idcontacto;
        $cliente->idcontactofact = $contacto->idcontacto;
        $this->assertTrue($cliente->save(), 'customer-cant-save');

        $cliente2 = $this->getRandomCustomer('ContactoTest');
        $cliente2->idcontactoenv = $contacto->idcontacto;
        $cliente2->idcontactofact = $contacto->idcontacto;
        $this->assertTrue($cliente2->save(), 'customer-cant-save');

        // creamos un proveedor vinculado al contacto
        $proveedor = $this->getRandomSupplier('ContactoTest');
        $proveedor->idcontacto = $contacto->idcontacto;
        $this->assertTrue($proveedor->save(), 'supplier-cant-save');

        // eliminamos el contacto
        $this->assertTrue($contacto->delete(), 'contact-cant-delete');

        // recargamos desde la base de datos y comprobamos que se ha desvinculado
        $this->assertTrue($cliente->reload());
        $this->assertNull($cliente->idcontactoenv);
        $this->assertNull($cliente->idcontactofact);

        $this->assertTrue($cliente2->reload());
        $this->assertNull($cliente2->idcontactoenv);
        $this->assertNull($cliente2->idcontactofact);

        $this->assertTrue($proveedor->reload());
        $this->assertNull($proveedor->idcontacto);

        // eliminamos
        $this->assertTrue($cliente->delete());
        $this->assertTrue($cliente2->delete());
        $this->assertTrue($proveedor->delete());
    }

    public function testGetCustomer(): void
    {
        // creamos un contacto
        $contacto = $this->getRandomContact('ContactoTest');
        $this->assertTrue($contacto->save());

        // obtenemos el cliente, en este caso uno vacío
        $cliente0 = $contacto->getCustomer(false);
        $this->assertNull($cliente0->codcliente);
        $this->assertFalse($cliente0->exists());

        // obtenemos el cliente, en este caso uno nuevo
        $cliente1 = $contacto->getCustomer(true);
        $this->assertNotNull($cliente1->codcliente);
        $this->assertTrue($cliente1->exists());
        $this->assertEquals($cliente1->codcliente, $contacto->codcliente);

        // llamamos a crear un nuevo cliente, pero no se crea porque ya existe uno
        $cliente2 = $contacto->getCustomer(true);
        $this->assertEquals($cliente1->codcliente, $cliente2->codcliente);

        // creamos otro contacto
        $contacto2 = $this->getRandomContact('ContactoTest');
        $this->assertTrue($contacto2->save());

        // creamos un cliente nuevo
        $cliente3 = $this->getRandomCustomer('ContactoTest');
        $this->assertTrue($cliente3->save());

        // lo asociamos al contacto
        $contacto2->codcliente = $cliente3->codcliente;

        // obtenemos el cliente, en este caso el mismo
        $cliente4 = $contacto2->getCustomer(true);
        $this->assertEquals($cliente3->codcliente, $cliente4->codcliente);

        // eliminamos
        $this->assertTrue($contacto->delete());
        $this->assertTrue($cliente1->delete());
        $this->assertTrue($contacto2->delete());
        $this->assertTrue($cliente3->getDefaultAddress()->delete());
        $this->assertTrue($cliente3->delete());
    }

    public function testGetSupplier(): void
    {
        // creamos un contacto
        $contacto = $this->getRandomContact('ContactoTest');
        $this->assertTrue($contacto->save());

        // obtenemos el proveedor, en este caso uno vacío
        $proveedor0 = $contacto->getSupplier(false);
        $this->assertNull($proveedor0->codproveedor);
        $this->assertFalse($proveedor0->exists());

        // obtenemos el proveedor, en este caso uno nuevo
        $proveedor1 = $contacto->getSupplier(true);
        $this->assertNotNull($proveedor1->codproveedor);
        $this->assertTrue($proveedor1->exists());
        $this->assertEquals($proveedor1->codproveedor, $contacto->codproveedor);

        // llamamos a crear un nuevo proveedor, pero no se crea porque ya existe uno
        $proveedor2 = $contacto->getSupplier(true);
        $this->assertEquals($proveedor1->codproveedor, $proveedor2->codproveedor);

        // creamos otro contacto
        $contacto2 = $this->getRandomContact('ContactoTest');
        $this->assertTrue($contacto2->save());

        // creamos un proveedor nuevo
        $proveedor3 = $this->getRandomSupplier('ContactoTest');
        $this->assertTrue($proveedor3->save());

        // lo asociamos al contacto
        $contacto2->codproveedor = $proveedor3->codproveedor;

        // obtenemos el proveedor, en este caso el mismo
        $proveedor4 = $contacto2->getSupplier(true);
        $this->assertEquals($proveedor3->codproveedor, $proveedor4->codproveedor);

        // eliminamos
        $this->assertTrue($contacto->delete());
        $this->assertTrue($proveedor1->delete());
        $this->assertTrue($contacto2->delete());
        $this->assertTrue($proveedor3->getDefaultAddress()->delete());
        $this->assertTrue($proveedor3->delete());
    }

    public function testHtmlOnFields(): void
    {
        $contact = new Contacto();
        $contact->nombre = '<script>alert("test");</script>';
        $contact->apellidos = '<script>alert("test");</script>';
        $contact->direccion = '<script>alert("test");</script>';
        $contact->descripcion = '<script>alert("test");</script>';
        $contact->ciudad = '<script>alert("test");</script>';
        $contact->provincia = '<script>alert("test");</script>';
        $contact->empresa = '<script>alert("test");</script>';
        $contact->cifnif = '<test>';
        $contact->telefono1 = '<test>';
        $contact->telefono2 = '<test>';
        $contact->observaciones = '<script>alert("test");</script>';
        $this->assertTrue($contact->save(), 'contact-cant-save-html');

        // comprobamos que el html se ha escapado
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;', $contact->nombre);
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;', $contact->apellidos);
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;', $contact->direccion);
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;', $contact->descripcion);
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;', $contact->ciudad);
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;', $contact->provincia);
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;', $contact->empresa);
        $this->assertEquals('&lt;test&gt;', $contact->cifnif);
        $this->assertEquals('&lt;test&gt;', $contact->telefono1);
        $this->assertEquals('&lt;test&gt;', $contact->telefono2);
        $this->assertEquals('&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;', $contact->observaciones);

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
    }

    public function testInstall(): void
    {
        $contacto = new Contacto();
        $result = $contacto->install();
        $this->assertEquals('', $result);
    }

    public function testIsCustomerDefault(): void
    {
        // un contacto sin guardar o sin vincular no es el predeterminado de nadie
        $contacto = new Contacto();
        $this->assertFalse($contacto->isCustomerDefault());
        $contacto->nombre = 'Test Contacto';
        $this->assertTrue($contacto->save(), 'contact-cant-save');
        $this->assertFalse($contacto->isCustomerDefault());

        // el contacto que se crea con el cliente es su predeterminado de facturación
        $cliente = $this->getRandomCustomer('ContactoTest');
        $this->assertTrue($cliente->save(), 'customer-cant-save');
        $predeterminado = $cliente->getDefaultAddress();
        $this->assertTrue($predeterminado->isCustomerDefault());

        // también cuenta el contacto de envío
        $cliente->idcontactoenv = $contacto->idcontacto;
        $this->assertTrue($cliente->save(), 'customer-cant-save');
        $this->assertTrue($contacto->isCustomerDefault());

        // el modelo no impide eliminarlo: lo desvincula
        $this->assertTrue($contacto->delete(), 'contact-cant-delete');
        $this->assertTrue($cliente->reload());
        $this->assertNull($cliente->idcontactoenv);

        // eliminamos
        $this->assertTrue($predeterminado->delete(), 'contact-cant-delete');
        $this->assertTrue($cliente->delete(), 'customer-cant-delete');
    }

    public function testIsSupplierDefault(): void
    {
        // un contacto sin guardar o sin vincular no es el predeterminado de nadie
        $contacto = new Contacto();
        $this->assertFalse($contacto->isSupplierDefault());
        $contacto->nombre = 'Test Contacto';
        $this->assertTrue($contacto->save(), 'contact-cant-save');
        $this->assertFalse($contacto->isSupplierDefault());

        // el contacto que se crea con el proveedor es su predeterminado
        $proveedor = $this->getRandomSupplier('ContactoTest');
        $this->assertTrue($proveedor->save(), 'supplier-cant-save');
        $predeterminado = $proveedor->getDefaultAddress();
        $this->assertTrue($predeterminado->isSupplierDefault());
        $this->assertFalse($predeterminado->isCustomerDefault());

        // el modelo no impide eliminarlo: lo desvincula
        $this->assertTrue($predeterminado->delete(), 'contact-cant-delete');
        $this->assertTrue($proveedor->reload());
        $this->assertNull($proveedor->idcontacto);

        // eliminamos
        $this->assertTrue($contacto->delete(), 'contact-cant-delete');
        $this->assertTrue($proveedor->delete(), 'supplier-cant-delete');
    }

    public function testLongAddressWithoutDescription(): void
    {
        // creamos un cliente
        $customer = $this->getRandomCustomer('ContactoTest');
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos una dirección de más de 100 caracteres sin descripción
        $contact = new Contacto();
        $contact->codcliente = $customer->codcliente;
        $contact->direccion = str_repeat('Calle muy larga ', 12);
        $this->assertGreaterThan(100, mb_strlen($contact->direccion));
        $this->assertTrue($contact->save(), 'contact-long-address-cant-save');

        // la descripción se recorta y la dirección se conserva
        $this->assertLessThanOrEqual(100, mb_strlen($contact->descripcion));
        $this->assertNotEmpty($contact->descripcion);
        $this->assertEquals(trim(str_repeat('Calle muy larga ', 12)), trim($contact->direccion));

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testLongNameWithoutDescription(): void
    {
        // nombre (100) + apellidos (150) superan los 100 caracteres de la descripción
        $contact = new Contacto();
        $contact->nombre = str_repeat('Nombre ', 14);
        $contact->apellidos = str_repeat('Apellido ', 16);
        $this->assertTrue($contact->save(), 'contact-long-name-cant-save');
        $this->assertLessThanOrEqual(100, mb_strlen($contact->descripcion));
        $this->assertNotEmpty($contact->descripcion);

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
    }

    public function testNotNullFields(): void
    {
        // creamos un contacto
        $contact = new Contacto();
        $contact->nombre = 'Test';
        $this->assertTrue($contact->save(), 'contact-cant-save');

        // comprobamos que apellidos, cargo, dirección, teléfonos, email y observaciones no sean nulos
        $this->assertNotNull($contact->apellidos, 'contact-apellidos-null');
        $this->assertNotNull($contact->cargo, 'contact-cargo-null');
        $this->assertNotNull($contact->empresa, 'contact-empresa-null');
        $this->assertNotNull($contact->ciudad, 'contact-ciudad-null');
        $this->assertNotNull($contact->direccion, 'contact-direccion-null');
        $this->assertNotNull($contact->provincia, 'contact-provincia-null');
        $this->assertNotNull($contact->telefono1, 'contact-telefono1-null');
        $this->assertNotNull($contact->telefono2, 'contact-telefono2-null');
        $this->assertNotNull($contact->email, 'contact-email-null');
        $this->assertNotNull($contact->observaciones, 'contact-observaciones-null');

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
    }

    /**
     * Comprueba que la descripción principal es la del contacto y que, si está vacía,
     * se usan su nombre y apellidos sin espacios sobrantes.
     */
    public function testPrimaryDescription(): void
    {
        // con descripción, se devuelve tal cual
        $contacto = new Contacto();
        $contacto->descripcion = 'Oficina central';
        $contacto->nombre = 'Ana';
        $contacto->apellidos = 'Gil';
        $this->assertEquals('Oficina central', $contacto->primaryDescription());

        // sin descripción, se devuelven el nombre y los apellidos
        $contacto->descripcion = '';
        $this->assertEquals('Ana Gil', $contacto->primaryDescription());

        $contacto->descripcion = null;
        $this->assertEquals('Ana Gil', $contacto->primaryDescription());

        // sin apellidos, no queda un espacio al final
        $contacto->apellidos = '';
        $this->assertEquals('Ana', $contacto->primaryDescription());

        // sin descripción, nombre ni apellidos, queda vacía
        $contacto->nombre = '';
        $this->assertEquals('', $contacto->primaryDescription());
    }

    public function testPrimaryDescriptionColumn(): void
    {
        $contacto = new Contacto();

        $result = $contacto->primaryDescriptionColumn();

        $this->assertEquals('descripcion', $result);
    }

    /**
     * Comprueba que un contacto de cliente sin dirección ni descripción se muestra
     * en los selectores con su nombre, y no con su identificador.
     */
    public function testPrimaryDescriptionInCodeModel(): void
    {
        // creamos un cliente
        $customer = $this->getRandomCustomer('ContactoTest');
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos un contacto del cliente, sin dirección ni descripción
        $contact = new Contacto();
        $contact->codcliente = $customer->codcliente;
        $contact->nombre = 'Ana';
        $this->assertTrue($contact->save(), 'contact-cant-save');
        $this->assertEmpty($contact->descripcion);

        // el selector muestra el nombre
        $description = (new CodeModel())->getDescription('Contacto', 'idcontacto', $contact->idcontacto, '');
        $this->assertEquals('Ana', $description);

        // al ponerle una descripción, el selector la muestra
        $contact->descripcion = 'Oficina central';
        $this->assertTrue($contact->save(), 'contact-cant-save');
        $description = (new CodeModel())->getDescription('Contacto', 'idcontacto', $contact->idcontacto, '');
        $this->assertEquals('Oficina central', $description);

        // eliminamos
        $this->assertTrue($contact->delete(), 'contact-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'contacto-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testPropertiesLength(): void
    {
        // Definir los campos a validar: campo => [longitud_máxima, longitud_invalida]
        $campos = [
            'apellidos' => [150, 151],
            'apartado' => [10, 11],
            'cargo' => [100, 101],
            'cifnif' => [30, 31],
            'ciudad' => [100, 101],
            'codpais' => [20, 21],
            'codpostal' => [10, 11],
            'descripcion' => [100, 101],
            'direccion' => [200, 201],
            //'email'         => [100, 101],
            'empresa' => [100, 101],
            'langcode' => [10, 11],
            'nombre' => [100, 101],
            'provincia' => [100, 101],
            'telefono1' => [30, 31],
            'telefono2' => [30, 31],
            'tipoidfiscal' => [25, 26],
            //'web'           => [100, 101],
        ];

        foreach ($campos as $campo => [$valido, $invalido]) {
            // Creamos un nuevo almacén
            $contact = new Contacto();

            // campo obligatorio (not null)
            $contact->nombre = 'Test';
            $contact->descripcion = 'Test'; // evitar autorellenado

            // Asignamos el valor inválido en el campo a probar
            $contact->{$campo} = Tools::randomString($invalido);
            $this->assertFalse($contact->save(), "can-save-contacto-bad-{$campo}");

            // Corregimos el campo y comprobamos que ahora sí se puede guardar
            $contact->{$campo} = Tools::randomString($valido);
            $this->assertTrue($contact->save(), "cannot-save-contacto-fixed-{$campo}");

            // Limpiar
            $this->assertTrue($contact->delete(), "cannot-delete-contacto-{$campo}");
        }
    }

    public function testUrl(): void
    {
        $contacto = new Contacto();

        $result = $contacto->url();

        $this->assertEquals('ListCliente?activetab=ListContacto', $result);
    }

    public function testVies(): void
    {
        // si el país no es España, saltamos el test
        if (Tools::config('codpais') !== 'ESP') {
            $this->markTestSkipped('country-is-not-spain');
        }

        // creamos un contacto sin cif/nif
        $contact = new Contacto();
        $contact->nombre = 'Test';

        // simulamos respuesta de VIES en lugar de pegarle al servicio real.
        try {
            // sin cifnif (o error de VIES) -> false
            Vies::simulateViesResponse(Vies::RESULT_ERROR);
            $this->assertFalse($contact->checkVies());

            // cifnif inválido -> false
            $contact->cifnif = '123456789';
            Vies::simulateViesResponse(Vies::RESULT_INVALID);
            $this->assertFalse($contact->checkVies());

            // cifnif válido -> true
            $contact->cifnif = 'ESB01563311';
            Vies::simulateViesResponse(Vies::RESULT_VALID);
            $this->assertTrue($contact->checkVies());
        } finally {
            Vies::simulateViesResponse(null);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $db = new DataBase();
        if (false === $db->connected()) {
            $db->connect();
        }
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
