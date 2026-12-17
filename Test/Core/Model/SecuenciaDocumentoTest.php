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

use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\DataSrc\Ejercicios;
use FacturaScripts\Core\Model\Cliente;
use FacturaScripts\Core\Model\Ejercicio;
use FacturaScripts\Core\Model\PresupuestoCliente;
use FacturaScripts\Core\Model\SecuenciaDocumento;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class SecuenciaDocumentoTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    public static function tearDownAfterClass(): void
    {
        // eliminamos todos los ejercicios
        $exercise = new Ejercicio();
        foreach ($exercise->all([], [], 0, 0) as $ex) {
            $ex->delete();
        }

        // eliminamos todos los clientes
        $customer = new Cliente();
        foreach ($customer->all([], [], 0, 0) as $cus) {
            $cus->delete();
        }
    }

    public function testCreate(): void
    {
        // creamos una empresa
        $company = $this->getRandomCompany();
        $this->assertTrue($company->save(), 'company-cant-save');

        // creamos una serie
        $serie = $this->getRandomSerie();
        $this->assertTrue($serie->save(), 'serie-cant-save');

        // creamos una secuencia
        $sequence = new SecuenciaDocumento();
        $sequence->codserie = $serie->codserie;
        $sequence->idempresa = $company->idempresa;
        $sequence->longnumero = 6;
        $sequence->numero = 1;
        $sequence->patron = 'FAC{EJE}{SERIE}{NUM}';
        $sequence->tipodoc = 'FacturaCliente';
        $sequence->usarhuecos = false;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');
        $this->assertNotNull($sequence->primaryColumnValue(), 'document-sequence-not-stored');
        $this->assertTrue($sequence->exists(), 'document-sequence-cant-persist');

        // eliminamos
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($serie->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($company->delete(), 'document-sequence-cant-delete');
    }

    public function testCantCreateEmptyOrInvalid(): void
    {
        // creamos una empresa
        $company = $this->getRandomCompany();
        $this->assertTrue($company->save(), 'company-cant-save');

        // creamos una serie
        $serie = $this->getRandomSerie();
        $this->assertTrue($serie->save(), 'serie-cant-save');

        // intentamos crear una secuencia sin patrón
        $sequence = new SecuenciaDocumento();
        $sequence->codserie = $serie->codserie;
        $sequence->idempresa = $company->idempresa;
        $sequence->longnumero = 6;
        $sequence->numero = 1;
        $sequence->patron = '';
        $sequence->tipodoc = 'FacturaCliente';
        $sequence->usarhuecos = false;
        $this->assertFalse($sequence->save(), 'document-sequence-cant-save');

        // intentamos asignar un patrón inválido
        $sequence->patron = 'TEST';
        $this->assertFalse($sequence->save(), 'document-sequence-cant-save');

        // eliminamos
        $this->assertTrue($serie->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($company->delete(), 'document-sequence-cant-delete');
    }

    public function testEstimationCustomer(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos un presupuesto y lo guardamos
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $this->assertTrue($doc->save(), 'document-cant-save');

        // comprobamos que se le asigna el numero 1 al presupuesto
        $this->assertEquals(1, $doc->numero, 'document-not-one');

        // comprobamos que se creó la secuencia
        $sequence->loadWhereEq('tipodoc', 'PresupuestoCliente');
        $this->assertTrue($sequence->exists(), 'document-sequence-not-created');

        // comprobamos que el número de inicio de la secuencia es 1
        $this->assertEquals(1, $sequence->inicio, 'document-sequence-start-not-one');

        // comprobamos que el siguiente número para la secuencia es 2
        $this->assertEquals(2, $sequence->numero, 'document-sequence-next-not-two');

        // la secuencia creada usa {0NUM} con longitud 1, así que el número no se rellena con ceros
        $this->assertEquals('PRE{EJE}{SERIE}{0NUM}', $sequence->patron, 'document-sequence-bad-default-pattern');
        $this->assertEquals(1, $sequence->longnumero, 'document-sequence-bad-default-longnumero');
        $this->assertEquals('PRE' . $doc->codejercicio . $doc->codserie . '1', $doc->codigo, 'document-bad-codigo');

        // eliminamos
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testDefaultPatternUsesLongnumero(): void
    {
        // los valores por defecto de una secuencia nueva
        $sequence = new SecuenciaDocumento();
        $this->assertEquals(1, $sequence->longnumero, 'document-sequence-bad-default-longnumero');
        $this->assertEquals('{EJE}{SERIE}{0NUM}', $sequence->patron, 'document-sequence-bad-default-pattern');

        // eliminamos todas las secuencias de PresupuestoCliente
        $this->deleteSequences($sequence);

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // el primer presupuesto crea la secuencia con el patrón por defecto
        $doc1 = new PresupuestoCliente();
        $doc1->setSubject($customer);
        $this->assertTrue($doc1->save(), 'document-cant-save');
        $this->assertTrue($sequence->loadWhereEq('tipodoc', 'PresupuestoCliente'), 'document-sequence-not-created');

        // al aumentar la longitud, los siguientes códigos se rellenan con ceros
        $sequence->longnumero = 6;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        $doc2 = new PresupuestoCliente();
        $doc2->setSubject($customer);
        $this->assertTrue($doc2->save(), 'document-cant-save');
        $this->assertEquals('PRE' . $doc2->codejercicio . $doc2->codserie . '000002', $doc2->codigo, 'document-bad-codigo');

        // eliminamos
        $this->assertTrue($doc2->delete(), 'document-cant-delete');
        $this->assertTrue($doc1->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testCustomNumber(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 31;
        $sequence->longnumero = 6;
        $sequence->numero = 31;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = false;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos un presupuesto y lo guardamos
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $this->assertTrue($doc->save(), 'document-cant-save');

        // comprobamos que se le asigna el numero 31 al presupuesto
        $this->assertEquals(31, $doc->numero, 'document-not-thirty-one');

        // comprobamos que el código del presupuesto es PRE{EJE}{SERIE}{0NUM}
        $this->assertEquals('PRE' . $doc->codejercicio . 'A000031', $doc->codigo, 'document-bad-codigo');

        // comprobamos que el siguiente número para la secuencia es 32
        $sequence->loadWhereEq('tipodoc', 'PresupuestoCliente');
        $this->assertEquals(32, $sequence->numero, 'document-sequence-next-not-thirty-two');

        // eliminamos
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testCustomStartNumber(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 11;
        $sequence->longnumero = 6;
        $sequence->numero = 21;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = false;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos un presupuesto y lo guardamos
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $this->assertTrue($doc->save(), 'document-cant-save');

        // comprobamos que se le asigna el numero 21 al presupuesto
        $this->assertEquals(21, $doc->numero, 'document-not-twenty-one');

        // comprobamos que el siguiente número para la secuencia es 22
        $sequence->loadWhereEq('tipodoc', 'PresupuestoCliente');
        $this->assertEquals(22, $sequence->numero, 'document-sequence-next-not-twenty-two');

        // eliminamos
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testPriority(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia que empiece en el 13, para todos los ejercicios
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 13;
        $sequence->longnumero = 6;
        $sequence->numero = 13;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = false;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // obtenemos el ejercicio para el año 2015
        $exercise = new Ejercicio();
        $this->assertTrue($exercise->loadFromDate('01-01-2015'), 'exercise-cant-load');

        // creamos una secuencia que empiece en el 17, para el ejercicio 2018
        $sequence2 = new SecuenciaDocumento();
        $sequence2->codserie = 'A';
        $sequence2->idempresa = 1;
        $sequence2->inicio = 17;
        $sequence2->longnumero = 6;
        $sequence2->numero = 17;
        $sequence2->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence2->tipodoc = 'PresupuestoCliente';
        $sequence2->usarhuecos = false;
        $sequence2->codejercicio = $exercise->codejercicio;
        $this->assertTrue($sequence2->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos un presupuesto y lo guardamos
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $doc->setDate('05-01-2015', '00:00:00');
        $this->assertTrue($doc->save(), 'document-cant-save');

        // comprobamos que se le asigna el numero 17 al presupuesto
        $this->assertEquals(17, $doc->numero, 'document-not-seventeen');

        // eliminamos
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($sequence2->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($exercise->delete(), 'exercise-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testFillGapsFirst(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 7;
        $sequence->longnumero = 6;
        $sequence->numero = 14;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = true;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos un presupuesto y lo guardamos
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $this->assertTrue($doc->save(), 'document-cant-save');

        // comprobamos que se le asigna el numero 7 al presupuesto
        $this->assertEquals(7, $doc->numero, 'document-not-seven');

        // comprobamos que el siguiente número para la secuencia es 8
        $sequence->loadWhereEq('tipodoc', 'PresupuestoCliente');
        $this->assertEquals(8, $sequence->numero, 'document-sequence-next-not-eight');

        // eliminamos
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testFillGapsMiddle(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 1;
        $sequence->longnumero = 6;
        $sequence->numero = 1;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = true;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos el primer presupuesto
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $this->assertTrue($doc->save(), 'document-cant-save');
        $this->assertEquals(1, $doc->numero, 'document-not-one');

        // creamos el segundo presupuesto
        $doc2 = new PresupuestoCliente();
        $doc2->setSubject($customer);
        $this->assertTrue($doc2->save(), 'document-cant-save');
        $this->assertEquals(2, $doc2->numero, 'document-not-two');

        // creamos el tercer presupuesto
        $doc3 = new PresupuestoCliente();
        $doc3->setSubject($customer);
        $this->assertTrue($doc3->save(), 'document-cant-save');
        $this->assertEquals(3, $doc3->numero, 'document-not-three');

        // eliminamos el segundo presupuesto
        $this->assertTrue($doc2->delete(), 'document-cant-delete');

        // creamos un cuarto presupuesto
        $doc4 = new PresupuestoCliente();
        $doc4->setSubject($customer);
        $this->assertTrue($doc4->save(), 'document-cant-save');
        $this->assertEquals(2, $doc4->numero, 'document-not-two');

        // eliminamos
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($doc3->delete(), 'document-cant-delete');
        $this->assertTrue($doc4->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testFillGapsEnd(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 1;
        $sequence->longnumero = 6;
        $sequence->numero = 1;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = true;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos el primer presupuesto
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $this->assertTrue($doc->save(), 'document-cant-save');
        $this->assertEquals(1, $doc->numero, 'document-not-one');

        // creamos el segundo presupuesto
        $doc2 = new PresupuestoCliente();
        $doc2->setSubject($customer);
        $this->assertTrue($doc2->save(), 'document-cant-save');
        $this->assertEquals(2, $doc2->numero, 'document-not-two');

        // eliminamos el segundo presupuesto
        $this->assertTrue($doc2->delete(), 'document-cant-delete');

        // creamos un tercer presupuesto
        $doc3 = new PresupuestoCliente();
        $doc3->setSubject($customer);
        $this->assertTrue($doc3->save(), 'document-cant-save');
        $this->assertEquals(2, $doc3->numero, 'document-not-two');

        // eliminamos
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($doc3->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testFillGapsExercises(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia que empiece en el 13, para todos los ejercicios
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 13;
        $sequence->longnumero = 6;
        $sequence->numero = 13;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = true;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos un presupuesto el 28-01-2018
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $doc->setDate('28-01-2018', '00:00:00');
        $this->assertTrue($doc->save(), 'document-cant-save');
        $this->assertEquals(13, $doc->numero, 'document-not-thirteen');

        // creamos un presupuesto el 12-02-2018
        $doc2 = new PresupuestoCliente();
        $doc2->setSubject($customer);
        $doc2->setDate('12-02-2018', '00:00:00');
        $this->assertTrue($doc2->save(), 'document-cant-save');
        $this->assertEquals(14, $doc2->numero, 'document-not-fourteen');

        // creamos un presupuesto el 17-02-2018
        $doc3 = new PresupuestoCliente();
        $doc3->setSubject($customer);
        $doc3->setDate('17-02-2018', '00:00:00');
        $this->assertTrue($doc3->save(), 'document-cant-save');
        $this->assertEquals(15, $doc3->numero, 'document-not-fifteen');

        // eliminamos el presupuesto 14
        $this->assertTrue($doc2->delete(), 'document-cant-delete');

        // creamos un presupuesto el 07-01-2019
        $doc4 = new PresupuestoCliente();
        $doc4->setSubject($customer);
        $doc4->setDate('07-01-2019', '00:00:00');
        $this->assertTrue($doc4->save(), 'document-cant-save');

        // comprobamos que se le ha asignado el número 16 al presupuesto y no el 14, ya que es otro ejercicio
        $this->assertEquals(16, $doc4->numero, 'document-not-sixteen');

        // creamos un presupuesto el 12-01-2019
        $doc5 = new PresupuestoCliente();
        $doc5->setSubject($customer);
        $doc5->setDate('12-01-2019', '00:00:00');
        $this->assertTrue($doc5->save(), 'document-cant-save');
        $this->assertEquals(17, $doc5->numero, 'document-not-seventeen');

        // eliminamos
        $this->assertTrue($doc5->delete(), 'document-cant-delete');
        $this->assertTrue($doc4->delete(), 'document-cant-delete');
        $this->assertTrue($doc3->delete(), 'document-cant-delete');
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testWithExercisesAndWithout(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos el ejercicio 2018
        $exercise = Ejercicios::get('2018');
        if (!$exercise->exists()) {
            $exercise->codejercicio = '2018';
            $exercise->idempresa = 1;
            $exercise->fechainicio = '01-01-2018';
            $exercise->fechafin = '31-12-2018';
            $this->assertTrue($exercise->save(), 'exercise-cant-save');
        }

        // creamos una secuencia que empiece en el 25, para el ejercicio 2018
        $sequence->codejercicio = $exercise->codejercicio;
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 25;
        $sequence->longnumero = 6;
        $sequence->numero = 25;
        $sequence->patron = '{EJE2}-{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = true;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos un presupuesto el 28-03-2018
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $doc->setDate('28-03-2018', '00:00:00');
        $this->assertTrue($doc->save(), 'document-cant-save');
        $this->assertEquals(25, $doc->numero, 'document-not-thirteen');

        // creamos otra secuencia sin ejercicio
        $sequence2 = new SecuenciaDocumento();
        $sequence2->codserie = 'A';
        $sequence2->idempresa = 1;
        $sequence2->inicio = 1;
        $sequence2->longnumero = 6;
        $sequence2->numero = 1;
        $sequence2->patron = 'PRE{EJE2}{SERIE}{0NUM}';
        $sequence2->tipodoc = 'PresupuestoCliente';
        $sequence2->usarhuecos = true;
        $this->assertTrue($sequence2->save(), 'document-sequence-cant-save');

        // creamos un presupuesto hoy
        $doc2 = new PresupuestoCliente();
        $doc2->setSubject($customer);
        $doc2->setDate(Tools::date(), '00:00:00');
        $this->assertTrue($doc2->save(), 'document-cant-save');

        // debe haberle asignado el número 1 y mantenido la fecha de hoy
        $this->assertEquals(1, $doc2->numero, 'document-not-one');
        $this->assertEquals(Tools::date(), $doc2->fecha, 'document-bad-date');

        // eliminamos
        $this->assertTrue($doc2->delete(), 'document-cant-delete');
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($sequence2->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($exercise->delete(), 'exercise-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testCodeTooLong(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia muy larga
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 1;
        $sequence->longnumero = 20;
        $sequence->numero = 1;
        $sequence->patron = 'PRESUPUESTO-{EJE}-{SERIE}-{0NUM}-{FECHA}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = false;

        // comprobar que no se puede guardar
        $this->assertFalse($sequence->save());
    }

    public function testHtmlOnTipodoc(): void
    {
        // creamos una secuencia con html en el tipo de documento
        $sequence = new SecuenciaDocumento();
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->longnumero = 6;
        $sequence->numero = 1;
        $sequence->patron = '{SERIE}{NUM}';
        $sequence->tipodoc = '<test>';
        $sequence->usarhuecos = false;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // comprobamos que el html se ha escapado
        $this->assertEquals('&lt;test&gt;', $sequence->tipodoc, 'html-not-escaped-on-tipodoc');

        // eliminamos
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
    }

    public function testDisablePatternTest(): void
    {
        // creamos una empresa
        $company = $this->getRandomCompany();
        $this->assertTrue($company->save(), 'company-cant-save');

        // creamos una serie
        $serie = $this->getRandomSerie();
        $this->assertTrue($serie->save(), 'serie-cant-save');

        // intentamos crear una secuencia con patrón inválido (sin número)
        $sequence = new SecuenciaDocumento();
        $sequence->codserie = $serie->codserie;
        $sequence->idempresa = $company->idempresa;
        $sequence->longnumero = 6;
        $sequence->numero = 1;
        $sequence->patron = 'TEST{EJE}{SERIE}'; // patrón sin {NUM} o {0NUM}
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = false;

        // con validaciones activas, no debe guardar
        $this->assertFalse($sequence->save(), 'sequence-should-not-save-with-invalid-pattern');

        // desactivamos las validaciones de patrón
        $sequence->disablePatternTest(true);

        // ahora sí debe poder guardar
        $this->assertTrue($sequence->save(), 'sequence-should-save-when-pattern-test-disabled');
        $this->assertNotNull($sequence->primaryColumnValue(), 'sequence-not-stored');

        // volvemos a activar las validaciones
        $sequence->disablePatternTest(false);

        // intentamos crear otra secuencia con patrón inválido (sin ejercicio ni fecha)
        $sequence2 = new SecuenciaDocumento();
        $sequence2->codserie = $serie->codserie;
        $sequence2->idempresa = $company->idempresa;
        $sequence2->longnumero = 6;
        $sequence2->numero = 1;
        $sequence2->patron = '{SERIE}{0NUM}'; // patrón sin ejercicio ni fecha
        $sequence2->tipodoc = 'PedidoCliente';
        $sequence2->usarhuecos = false;

        // con validaciones activas, debe mostrar warning pero guardar (solo es warning, no error)
        $this->assertTrue($sequence2->save(), 'sequence-should-save-but-show-warning');

        // eliminamos
        $this->assertTrue($sequence2->delete(), 'sequence-cant-delete');
        $this->assertTrue($sequence->delete(), 'sequence-cant-delete');
        $this->assertTrue($serie->delete(), 'serie-cant-delete');
        $this->assertTrue($company->delete(), 'company-cant-delete');
    }

    public function testLongnumeroLimit(): void
    {
        // creamos una empresa
        $company = $this->getRandomCompany();
        $this->assertTrue($company->save(), 'company-cant-save');

        // creamos una serie
        $serie = $this->getRandomSerie();
        $this->assertTrue($serie->save(), 'serie-cant-save');

        // intentamos crear una secuencia con longnumero = 0 (inválido)
        $sequence = new SecuenciaDocumento();
        $sequence->codserie = $serie->codserie;
        $sequence->idempresa = $company->idempresa;
        $sequence->longnumero = 0;
        $sequence->numero = 1;
        $sequence->patron = '{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = false;
        $this->assertFalse($sequence->save(), 'sequence-should-not-save-with-longnumero-0');

        // intentamos crear una secuencia con longnumero = 11 (inválido)
        $sequence->longnumero = 11;
        $this->assertFalse($sequence->save(), 'sequence-should-not-save-with-longnumero-11');

        // intentamos crear una secuencia con longnumero = 20 (inválido)
        $sequence->longnumero = 20;
        $this->assertFalse($sequence->save(), 'sequence-should-not-save-with-longnumero-20');

        // intentamos crear una secuencia con longnumero negativo (inválido)
        $sequence->longnumero = -5;
        $this->assertFalse($sequence->save(), 'sequence-should-not-save-with-negative-longnumero');

        // creamos una secuencia con longnumero = 1 (válido)
        $sequence->longnumero = 1;
        $this->assertTrue($sequence->save(), 'sequence-should-save-with-longnumero-1');
        $this->assertTrue($sequence->delete(), 'sequence-cant-delete');

        // creamos una secuencia con longnumero = 10 (válido)
        $sequence->longnumero = 10;
        $this->assertTrue($sequence->save(), 'sequence-should-save-with-longnumero-10');

        // eliminamos
        $this->assertTrue($sequence->delete(), 'sequence-cant-delete');
        $this->assertTrue($serie->delete(), 'serie-cant-delete');
        $this->assertTrue($company->delete(), 'company-cant-delete');
    }

    public function testFillGapsChangesDate(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia con huecos y sin mantener la fecha
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 1;
        $sequence->longnumero = 6;
        $sequence->mantenerfecha = false;
        $sequence->numero = 1;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = true;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos 3 presupuestos consecutivos
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $doc->setDate('10-01-2018', '00:00:00');
        $this->assertTrue($doc->save(), 'document-cant-save');
        $this->assertEquals(1, $doc->numero, 'document-not-one');

        $doc2 = new PresupuestoCliente();
        $doc2->setSubject($customer);
        $doc2->setDate('12-01-2018', '00:00:00');
        $this->assertTrue($doc2->save(), 'document-cant-save');
        $this->assertEquals(2, $doc2->numero, 'document-not-two');

        $doc3 = new PresupuestoCliente();
        $doc3->setSubject($customer);
        $doc3->setDate('15-01-2018', '00:00:00');
        $this->assertTrue($doc3->save(), 'document-cant-save');
        $this->assertEquals(3, $doc3->numero, 'document-not-three');

        // eliminamos el segundo presupuesto, para dejar el hueco
        $this->assertTrue($doc2->delete(), 'document-cant-delete');

        // creamos un presupuesto para rellenar el hueco
        $doc4 = new PresupuestoCliente();
        $doc4->setSubject($customer);
        $doc4->setDate('20-01-2018', '00:00:00');
        $this->assertTrue($doc4->save(), 'document-cant-save');

        // ocupa el hueco y adopta la fecha del documento contiguo
        $this->assertEquals(2, $doc4->numero, 'document-not-two');
        $this->assertEquals($doc3->fecha, $doc4->fecha, 'document-date-not-changed');

        // eliminamos
        $this->assertTrue($doc4->delete(), 'document-cant-delete');
        $this->assertTrue($doc3->delete(), 'document-cant-delete');
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testFillGapsKeepsDate(): void
    {
        // eliminamos todas las secuencias de PresupuestoCliente
        $sequence = new SecuenciaDocumento();
        $this->deleteSequences($sequence);

        // creamos una secuencia con huecos y manteniendo la fecha
        $sequence->codserie = 'A';
        $sequence->idempresa = 1;
        $sequence->inicio = 1;
        $sequence->longnumero = 6;
        $sequence->mantenerfecha = true;
        $sequence->numero = 1;
        $sequence->patron = 'PRE{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'PresupuestoCliente';
        $sequence->usarhuecos = true;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // la opción se mantiene, porque los presupuestos la admiten
        $this->assertTrue($sequence->canKeepDate(), 'sequence-cant-keep-date');
        $this->assertTrue($sequence->mantenerfecha, 'sequence-keep-date-disabled');

        // creamos un cliente
        $customer = $this->getRandomCustomer();
        $this->assertTrue($customer->save(), 'customer-cant-save');

        // creamos 3 presupuestos consecutivos
        $doc = new PresupuestoCliente();
        $doc->setSubject($customer);
        $doc->setDate('10-01-2018', '00:00:00');
        $this->assertTrue($doc->save(), 'document-cant-save');
        $this->assertEquals(1, $doc->numero, 'document-not-one');

        $doc2 = new PresupuestoCliente();
        $doc2->setSubject($customer);
        $doc2->setDate('12-01-2018', '00:00:00');
        $this->assertTrue($doc2->save(), 'document-cant-save');
        $this->assertEquals(2, $doc2->numero, 'document-not-two');

        $doc3 = new PresupuestoCliente();
        $doc3->setSubject($customer);
        $doc3->setDate('15-01-2018', '00:00:00');
        $this->assertTrue($doc3->save(), 'document-cant-save');
        $this->assertEquals(3, $doc3->numero, 'document-not-three');

        // eliminamos el segundo presupuesto, para dejar el hueco
        $this->assertTrue($doc2->delete(), 'document-cant-delete');

        // creamos un presupuesto para rellenar el hueco
        $doc4 = new PresupuestoCliente();
        $doc4->setSubject($customer);
        $doc4->setDate('20-01-2018', '00:00:00');
        $this->assertTrue($doc4->save(), 'document-cant-save');

        // ocupa el hueco, pero conserva su propia fecha
        $this->assertEquals(2, $doc4->numero, 'document-not-two');
        $this->assertEquals('20-01-2018', $doc4->fecha, 'document-date-changed');

        // eliminamos
        $this->assertTrue($doc4->delete(), 'document-cant-delete');
        $this->assertTrue($doc3->delete(), 'document-cant-delete');
        $this->assertTrue($doc->delete(), 'document-cant-delete');
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($customer->getDefaultAddress()->delete(), 'address-cant-delete');
        $this->assertTrue($customer->delete(), 'customer-cant-delete');
    }

    public function testKeepDateNotAllowedOnInvoices(): void
    {
        // creamos una empresa
        $company = $this->getRandomCompany();
        $this->assertTrue($company->save(), 'company-cant-save');

        // creamos una serie
        $serie = $this->getRandomSerie();
        $this->assertTrue($serie->save(), 'serie-cant-save');

        // creamos una secuencia de facturas manteniendo la fecha
        $sequence = new SecuenciaDocumento();
        $sequence->codserie = $serie->codserie;
        $sequence->idempresa = $company->idempresa;
        $sequence->longnumero = 6;
        $sequence->mantenerfecha = true;
        $sequence->numero = 1;
        $sequence->patron = 'FAC{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'FacturaCliente';
        $sequence->usarhuecos = true;
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');

        // en facturas la opción no está disponible, se desactiva sola
        $this->assertFalse($sequence->canKeepDate(), 'invoice-sequence-can-keep-date');
        $this->assertFalse($sequence->mantenerfecha, 'invoice-sequence-keeps-date');

        // lo mismo con las facturas de proveedor
        $sequence->mantenerfecha = true;
        $sequence->tipodoc = 'FacturaProveedor';
        $sequence->patron = 'FPR{EJE}{SERIE}{0NUM}';
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');
        $this->assertFalse($sequence->mantenerfecha, 'invoice-sequence-keeps-date');

        // pero en albaranes sí está disponible
        $sequence->mantenerfecha = true;
        $sequence->tipodoc = 'AlbaranCliente';
        $sequence->patron = 'ALB{EJE}{SERIE}{0NUM}';
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');
        $this->assertTrue($sequence->mantenerfecha, 'delivery-note-sequence-not-keeps-date');

        // eliminamos
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($serie->delete(), 'serie-cant-delete');
        $this->assertTrue($company->delete(), 'company-cant-delete');
    }

    public function testGapsWarningUsesCompanyCountry(): void
    {
        // el país predeterminado no es España
        $defaultCountry = Tools::settings('default', 'codpais');
        Tools::settingsSet('default', 'codpais', 'PRT');

        // creamos una empresa española y otra portuguesa
        $companyEsp = $this->getRandomCompany();
        $companyEsp->codpais = 'ESP';
        $this->assertTrue($companyEsp->save(), 'company-cant-save');

        $companyPrt = $this->getRandomCompany();
        $companyPrt->codpais = 'PRT';
        $this->assertTrue($companyPrt->save(), 'company-cant-save');

        // creamos una serie
        $serie = $this->getRandomSerie();
        $this->assertTrue($serie->save(), 'serie-cant-save');

        // secuencia de facturas sin huecos en la empresa española: debe avisar
        $sequence = new SecuenciaDocumento();
        $sequence->codserie = $serie->codserie;
        $sequence->idempresa = $companyEsp->idempresa;
        $sequence->longnumero = 6;
        $sequence->numero = 1;
        $sequence->patron = 'FAC{EJE}{SERIE}{0NUM}';
        $sequence->tipodoc = 'FacturaCliente';
        $sequence->usarhuecos = false;
        MiniLog::clear();
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');
        $this->assertTrue($this->hasGapsWarning(), 'gaps-warning-not-shown-for-spanish-company');

        // en la empresa portuguesa no debe avisar, aunque el país predeterminado sea España
        Tools::settingsSet('default', 'codpais', 'ESP');
        $sequence->idempresa = $companyPrt->idempresa;
        MiniLog::clear();
        $this->assertTrue($sequence->save(), 'document-sequence-cant-save');
        $this->assertFalse($this->hasGapsWarning(), 'gaps-warning-shown-for-foreign-company');

        // eliminamos
        Tools::settingsSet('default', 'codpais', $defaultCountry);
        $this->assertTrue($sequence->delete(), 'document-sequence-cant-delete');
        $this->assertTrue($serie->delete(), 'serie-cant-delete');
        $this->assertTrue($companyEsp->delete(), 'company-cant-delete');
        $this->assertTrue($companyPrt->delete(), 'company-cant-delete');
    }

    private function deleteSequences(SecuenciaDocumento $sequence): void
    {
        $where = [Where::eq('tipodoc', 'PresupuestoCliente')];
        foreach ($sequence->all($where, [], 0, 0) as $sec) {
            $this->assertTrue($sec->delete(), 'document-sequence-cant-delete');
        }
    }

    private function hasGapsWarning(): bool
    {
        foreach (MiniLog::read('master', ['error']) as $item) {
            if ($item['original'] === 'use-holes-invoices-esp') {
                return true;
            }
        }

        return false;
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
