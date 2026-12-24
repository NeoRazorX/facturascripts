<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2025-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Test\Core\Lib;

use FacturaScripts\Core\Lib\FiscalNumberValidator;
use FacturaScripts\Core\Lib\ValidadorEcuador;
use FacturaScripts\Core\Model\IdentificadorFiscal;
use FacturaScripts\Core\Tools;
use PHPUnit\Framework\TestCase;

class FiscalNumberValidatorTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // Creamos los identificadores fiscales necesarios para los tests
        $tipos = ['CIF', 'DNI', 'NIF', 'NIE', 'CI', 'RUC'];
        foreach ($tipos as $tipo) {
            $identificador = new IdentificadorFiscal();
            $identificador->tipoidfiscal = $tipo;
            $identificador->validar = false;
            $identificador->save();
        }
    }

    public function testValidate(): void
    {
        $results = [
            ['type' => '', 'number' => '45678', 'expected' => true],
            ['type' => null, 'number' => '9999999', 'expected' => true],
            ['type' => 'CIF', 'number' => 'P4698162G', 'expected' => true],
            ['type' => 'CIF', 'number' => 'P4698162', 'expected' => false],
            ['type' => 'CIF', 'number' => 'P4698162G1', 'expected' => false],
            ['type' => 'CIF', 'number' => 'U10994408', 'expected' => true],
            ['type' => 'DNI', 'number' => '25296158E', 'expected' => true],
            ['type' => 'DNI', 'number' => '25296158S', 'expected' => false],
            ['type' => 'NIF', 'number' => '74003828V', 'expected' => true],
            ['type' => 'NIF', 'number' => '74003828J', 'expected' => false],
            // NIF con formato CIF (RD 1065/2007: CIF unificado bajo NIF)
            ['type' => 'NIF', 'number' => 'B26636894', 'expected' => true],
            ['type' => 'NIF', 'number' => 'P4698162G', 'expected' => true],
            ['type' => 'NIF', 'number' => 'B26636890', 'expected' => false],
            ['type' => 'NIE', 'number' => 'Y1234567X', 'expected' => true],
            ['type' => 'CI', 'number' => '1718137159', 'expected' => true],
            ['type' => 'CI', 'number' => '1784567890', 'expected' => false],
            //RUC Persona natural
            ['type' => 'RUC', 'number' => '1000000008001', 'expected' => true],
            ['type' => 'RUC', 'number' => '0102030405001', 'expected' => false],
            //RUC Sociedad pública
            ['type' => 'RUC', 'number' => '1760001550001', 'expected' => true],
            ['type' => 'RUC', 'number' => '2560001234001', 'expected' => false],
            //RUC sociedad privada
            ['type' => 'RUC', 'number' => '0190000001001', 'expected' => true],
            ['type' => 'RUC', 'number' => '2598765432001', 'expected' => false]
        ];

        foreach ($results as $item) {
            $this->assertEquals(
                $item['expected'],
                FiscalNumberValidator::validate($item['type'], $item['number'], true),
                sprintf('Error validating %s %s', $item['type'], $item['number'])
            );
        }
    }

    /**
     * @dataProvider normalizeProvider
     */
    public function testNormalize(string $expected, ?string $number, string $pattern = '', string $default = ''): void
    {
        $this->assertSame($expected, FiscalNumberValidator::normalize($number, $pattern, $default));
    }

    public function normalizeProvider(): array
    {
        return [
            'unchanged' => ['75897326V', '75897326V'],
            'lowercase' => ['B12345678', 'b12345678'],
            'common separators' => ['ES75897326V', ' ES-758.97326/V '],
            'any non-alphanumeric character' => ['ES75897326V', "(ES) +758:97326\\V\t"],
            'empty string' => ['', ''],
            'null' => ['', null],
            'zero is not empty' => ['0', '0'],
            'matching pattern' => ['B12345678', 'B-12345678', '/^[A-Z0-9]{1,9}$/'],
            'non-matching pattern' => ['UNKNOWN', 'ES-B12345678', '/^[A-Z0-9]{1,9}$/', 'UNKNOWN'],
            'only separators' => ['UNKNOWN', ' -- ', '', 'UNKNOWN'],
        ];
    }

    public function testValidateSpainCif(): void
    {
        $valid = ['P4698162G', 'B43359165', 'B85461424', 'A82744681', 'R2200465I'];
        foreach ($valid as $number) {
            $this->assertTrue(FiscalNumberValidator::isValidSpainCIF($number));
        }

        $invalid = ['P4698162E', 'P4698162G1', 'P4698162G2', 'P4698162G3', 'P4698162G4'];
        foreach ($invalid as $number) {
            $this->assertFalse(FiscalNumberValidator::isValidSpainCIF($number));
        }
    }

    public function testValidateSpainDni(): void
    {
        $valid = [
            '25296158E', '74003828V', '36155837K',
            // NIE válidos (X/Y/Z)
            'X1234567L', 'Y1234567X',
            // 8 dígitos sin letra: la función calcula y acepta
            '25296158',
        ];
        foreach ($valid as $number) {
            $this->assertTrue(
                FiscalNumberValidator::isValidSpainDNI($number),
                sprintf('Expected valid DNI/NIE: %s', $number)
            );
        }

        $invalid = [
            // checksum incorrecto
            '25296158S', '74003828J', '12345678B', '12345678C',
            // longitud inválida
            '', '1234567', '123456789012', '12345678EX',
            // primer carácter no permitido (ni dígito ni X/Y/Z) — regresión
            'B12345678Z', 'A2345678X', 'Q2345678T',
            // cuerpo con caracteres no numéricos
            '1234A678Z', '+2345678X',
        ];
        foreach ($invalid as $number) {
            $this->assertFalse(
                FiscalNumberValidator::isValidSpainDNI($number),
                sprintf('Expected invalid DNI/NIE: %s', $number)
            );
        }

        $this->assertFalse(FiscalNumberValidator::isValidSpainDNI(null));
    }

    public function testValidateEcuadorCi(): void
    {
        $valid = ['1718137159', '0102039849', '1104680135'];
        foreach ($valid as $number) {
            $this->assertTrue(ValidadorEcuador::validarCedula($number));
        }

        $invalid = ['1784567890', '1234567890', '1718137158'];
        foreach ($invalid as $number) {
            $this->assertFalse(ValidadorEcuador::validarCedula($number));
        }
    }

    public function testValidateEcuadorRucNatural(): void
    {
        $valid = ['0102039849001', '0926687856001', '1710034065001'];
        foreach ($valid as $number) {
            $this->assertTrue(ValidadorEcuador::validarRucNatural($number));
        }

        $invalid = ['0102030405001', '0926687856000', '2512345678001'];
        foreach ($invalid as $number) {
            $this->assertFalse(ValidadorEcuador::validarRucNatural($number));
        }
    }

    public function testValidateEcuadorRucPublica(): void
    {
        $valid = ['1760001550001', '1760000150001', '0160000000001'];
        foreach ($valid as $number) {
            $this->assertTrue(ValidadorEcuador::validarRucPublica($number));
        }

        $invalid = ['2560001234001', '1760001230001', '2560001550001'];
        foreach ($invalid as $number) {
            $this->assertFalse(ValidadorEcuador::validarRucPublica($number));
        }
    }

    public function testValidateEcuadorRucPrivada(): void
    {
        $valid = ['0190000001001', '0190000036001', '0190000028001'];
        foreach ($valid as $number) {
            $this->assertTrue(ValidadorEcuador::validarRucPrivada($number));
        }

        $invalid = ['2598765432001', '2590001234001', '1790012345001'];
        foreach ($invalid as $number) {
            $this->assertFalse(ValidadorEcuador::validarRucPrivada($number));
        }
    }

    /**
     * Comprueba el dígito de verificación y el formato del NIT de Colombia.
     */
    public function testValidateColombiaNit(): void
    {
        $valid = [
            // empresas, con y sin separadores
            '800197268-4', '8001972684', '800.197.268-4', ' 800 197 268 - 4 ',
            '899999068-1', '890903938-8', '860002964-4', '899999063-3', '900123456-8',
            // personas físicas: cédula de 6 y de 10 dígitos más el de verificación
            '123456-3', '1234567890-2',
        ];
        foreach ($valid as $number) {
            $this->assertTrue(
                FiscalNumberValidator::isValidColombiaNIT($number),
                sprintf('Expected valid NIT: %s', $number)
            );
        }

        $invalid = [
            // dígito de verificación incorrecto o ausente
            '800197268-5', '8001972680', '800197268',
            // longitud inválida
            '', '12345', '123456789012',
            // letras y ceros
            '80019726A-4', 'NIT8001972684', '0000000000',
        ];
        foreach ($invalid as $number) {
            $this->assertFalse(
                FiscalNumberValidator::isValidColombiaNIT($number),
                sprintf('Expected invalid NIT: %s', $number)
            );
        }

        $this->assertFalse(FiscalNumberValidator::isValidColombiaNIT(null));
    }

    /**
     * Comprueba que el NIT solo se valida cuando el país de la instalación es Colombia.
     */
    public function testValidateNitOnlyInColombia(): void
    {
        // creamos el identificador fiscal necesario para el test
        $identificador = new IdentificadorFiscal();
        $identificador->tipoidfiscal = 'NIT';
        $identificador->validar = false;
        $this->assertTrue($identificador->save());

        $original = Tools::settings('default', 'codpais');

        try {
            Tools::settingsSet('default', 'codpais', 'COL');
            $this->assertTrue(FiscalNumberValidator::validate('NIT', '800197268-4', true));
            $this->assertFalse(FiscalNumberValidator::validate('NIT', '800197268-5', true));

            // sin forzar, no se valida porque el identificador no tiene marcada la validación
            $this->assertTrue(FiscalNumberValidator::validate('NIT', '800197268-5'));

            // otros países que también usan el NIT
            foreach (['BOL', 'GTM', 'SLV', 'VEN'] as $codpais) {
                Tools::settingsSet('default', 'codpais', $codpais);
                $this->assertTrue(
                    FiscalNumberValidator::validate('NIT', '800197268-5', true),
                    sprintf('NIT should not be validated in %s', $codpais)
                );
            }
        } finally {
            Tools::settingsSet('default', 'codpais', $original);
        }
    }
}
