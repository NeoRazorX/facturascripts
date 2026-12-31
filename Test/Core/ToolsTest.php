<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2023-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Test\Core;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Model\Settings;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\Divisa;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class ToolsTest extends TestCase
{
    public function testAscii(): void
    {
        $this->assertEquals(' aeiou aeiou aeiou aeiou ao cn ', Tools::ascii(' aeiou áéíóú àèìòù âêîôû ãõ çñ '));
    }

    public function testConfig(): void
    {
        $this->assertEquals(FS_FOLDER, Tools::config('folder'));
        $this->assertEquals(FS_FOLDER, Tools::config('FOLDER'));
        $this->assertEquals(FS_FOLDER, Tools::config('FS_FOLDER'));
        $this->assertEquals(FS_LANG, Tools::config('lang'));

        // comprobamos el default
        $this->assertEquals('default', Tools::config('test123', 'default'));
        $this->assertNull(Tools::config('test1234'));
    }

    public function testDateFunctions(): void
    {
        $date = '01-01-2019';
        $time = strtotime($date);

        $dateTime = '01-01-2019 12:00:00';
        $time2 = strtotime($dateTime);

        $date3 = '2020-10-07';
        $tim3 = strtotime($date3);

        $dateTime2 = '2020-05-17 12:00:00';
        $time4 = strtotime($dateTime2);

        $this->assertEquals($date, Tools::date($date));
        $this->assertEquals($date, Tools::timeToDate($time));
        $this->assertEquals($date, Tools::date($dateTime));
        $this->assertEquals($date, Tools::timeToDate($time2));
        $this->assertEquals('07-10-2020', Tools::date($date3));
        $this->assertEquals('07-10-2020', Tools::timeToDate($tim3));
        $this->assertEquals('09-10-2020', Tools::dateOperation($date3, '+2 days'));

        $this->assertEquals($dateTime, Tools::dateTime($dateTime));
        $this->assertEquals($dateTime, Tools::timeToDateTime($time2));
        $this->assertEquals('17-05-2020 12:00:00', Tools::dateTime($dateTime2));
        $this->assertEquals('17-05-2020 12:00:00', Tools::timeToDateTime($time4));
        $this->assertEquals('19-05-2020 13:00:00', Tools::dateTimeOperation($dateTime2, '+2 days +1 hour'));
    }

    public function testFolderFunctions(): void
    {
        $this->assertEquals(FS_FOLDER, Tools::folder());
        $this->assertEquals(FS_FOLDER . DIRECTORY_SEPARATOR . 'Test', Tools::folder('Test'));

        // comprobamos que elimina barras al inicio y al final
        $this->assertEquals(FS_FOLDER . DIRECTORY_SEPARATOR . 'Test', Tools::folder('/Test'));
        $this->assertEquals(FS_FOLDER . DIRECTORY_SEPARATOR . 'Test', Tools::folder('/Test/'));
        $this->assertEquals(FS_FOLDER . DIRECTORY_SEPARATOR . 'Test', Tools::folder('Test/'));
        $this->assertEquals(FS_FOLDER . DIRECTORY_SEPARATOR . 'Test', Tools::folder('\\Test'));
        $this->assertEquals(FS_FOLDER . DIRECTORY_SEPARATOR . 'Test', Tools::folder('\\Test\\'));
        $this->assertEquals(FS_FOLDER . DIRECTORY_SEPARATOR . 'Test', Tools::folder('Test\\'));
        $expected = FS_FOLDER . DIRECTORY_SEPARATOR . 'Test1' . DIRECTORY_SEPARATOR . 'test2';
        $this->assertEquals($expected, Tools::folder('/Test1/', '/test2'));

        // creamos la carpeta MyFiles/Test/Folder1
        $folder1 = Tools::folder('MyFiles', 'Test', 'Folder1');
        $this->assertTrue(Tools::folderCheckOrCreate($folder1));

        // creamos 3 archivos en la carpeta MyFiles/Test
        file_put_contents(Tools::folder('MyFiles', 'Test', 'file1.txt'), 'test');
        file_put_contents(Tools::folder('MyFiles', 'Test', 'file2.txt'), 'test');
        file_put_contents(Tools::folder('MyFiles', 'Test', 'file3.txt'), 'test');

        // creamos un archivo en la carpeta MyFiles/Test/Folder1
        file_put_contents(Tools::folder('MyFiles', 'Test', 'Folder1', 'file4.txt'), 'test');

        // comprobamos que existen los archivos
        $fileListRecursive = ['Folder1', 'Folder1' . DIRECTORY_SEPARATOR . 'file4.txt', 'file1.txt', 'file2.txt', 'file3.txt'];
        $this->assertEquals($fileListRecursive, Tools::folderScan('MyFiles/Test', true));

        // sin recursividad
        $fileList = ['Folder1', 'file1.txt', 'file2.txt', 'file3.txt'];
        $results1 = Tools::folderScan('MyFiles/Test');
        $this->assertEquals($fileList, array_values($results1));

        // excluyendo file1.txt
        $fileList = ['Folder1', 'file2.txt', 'file3.txt'];
        $results2 = Tools::folderScan('MyFiles/Test', false, ['file1.txt']);
        $this->assertEquals($fileList, array_values($results2));

        // copiamos la carpeta Test a Test2
        $this->assertTrue(Tools::folderCopy('MyFiles/Test', 'MyFiles/Test2'));

        // comprobamos que existen los archivos
        $this->assertEquals($fileListRecursive, Tools::folderScan('MyFiles/Test2', true));

        // eliminamos la carpeta MyFiles/Test
        $this->assertTrue(Tools::folderDelete('MyFiles/Test'));

        // comprobamos que no existen los archivos
        $this->assertFalse(file_exists(Tools::folder('MyFiles', 'Test')));

        // test para llamadas anidadas de Tools::folder()
        $expected = FS_FOLDER . DIRECTORY_SEPARATOR . 'Plugins' . DIRECTORY_SEPARATOR . 'CRM';
        $this->assertEquals($expected, Tools::folder('Plugins', 'CRM'));
        $this->assertEquals($expected, Tools::folder(Tools::folder('Plugins'), 'CRM'));

        // test con múltiples niveles de anidación
        $expected2 = FS_FOLDER . DIRECTORY_SEPARATOR . 'Plugins' . DIRECTORY_SEPARATOR . 'CRM' . DIRECTORY_SEPARATOR . 'Config';
        $this->assertEquals($expected2, Tools::folder('Plugins', 'CRM', 'Config'));
        $this->assertEquals($expected2, Tools::folder(Tools::folder('Plugins'), 'CRM', 'Config'));
        $this->assertEquals($expected2, Tools::folder(Tools::folder('Plugins', 'CRM'), 'Config'));
    }

    public function testFolderSizeIgnoresSymlinks(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Los enlaces simbólicos requieren permisos especiales en Windows.');
        }

        $folder = Tools::folder('MyFiles', 'TestFolderSize');
        $this->assertTrue(Tools::folderCheckOrCreate($folder . '/a'));
        $this->assertTrue(Tools::folderCheckOrCreate($folder . '/b'));

        try {
            file_put_contents($folder . '/a/file.txt', str_repeat('x', 1000));
            file_put_contents($folder . '/b/file.txt', str_repeat('x', 500));
            $this->assertEquals(1500, Tools::folderSize($folder));

            // enlaces a una carpeta, a un archivo, roto y circular
            symlink($folder . '/a', $folder . '/b/folder');
            symlink($folder . '/a/file.txt', $folder . '/b/link.txt');
            symlink($folder . '/missing', $folder . '/b/broken');
            symlink($folder . '/b', $folder . '/b/loop');
            $this->assertEquals(1500, Tools::folderSize($folder));

            // la carpeta solicitada sí puede ser un enlace
            $this->assertEquals(1000, Tools::folderSize($folder . '/b/folder'));
        } finally {
            foreach (['folder', 'link.txt', 'broken', 'loop'] as $name) {
                if (is_link($folder . '/b/' . $name)) {
                    unlink($folder . '/b/' . $name);
                }
            }
            Tools::folderDelete($folder);
        }
    }

    public function testHtmlFunctions(): void
    {
        // escapamos y des-escapamos el html
        $html = '<p class=\'test\'>Test</p><script>alert("test");</script>';
        $noHtml = '&lt;p class=&#39;test&#39;&gt;Test&lt;/p&gt;&lt;script&gt;alert(&quot;test&quot;);&lt;/script&gt;';
        $this->assertEquals($noHtml, Tools::noHtml($html));
        $this->assertEquals($html, Tools::fixHtml($noHtml));

        // comprobamos que podemos pasar un null a las funciones
        $this->assertNull(Tools::noHtml(null));
        $this->assertNull(Tools::fixHtml(null));
    }

    public function testPassword(): void
    {
        // la longitud mínima es 8
        $this->assertEquals(8, mb_strlen(Tools::password(4)));

        for ($i = 0; $i < 200; $i++) {
            $password = Tools::password(20);

            // la longitud se cuenta en caracteres y la cadena debe ser UTF-8 válido
            $this->assertTrue(mb_check_encoding($password, 'UTF-8'), 'invalid-utf8-password');
            $this->assertEquals(20, mb_strlen($password));

            // al menos un número y una letra
            $this->assertMatchesRegularExpression('/[0-9]/', $password);
            $this->assertMatchesRegularExpression('/[a-zA-Z]/', $password);
        }
    }

    public function testRandomString(): void
    {
        $this->assertEquals(10, strlen(Tools::randomString(10)));
        $this->assertEquals(20, strlen(Tools::randomString(20)));
        $this->assertEquals(30, strlen(Tools::randomString(30)));
        $this->assertEquals(40, strlen(Tools::randomString(40)));
        $this->assertEquals(50, strlen(Tools::randomString(50)));
    }

    public function testSettings(): void
    {
        $this->assertEquals(Tools::settings('default', 'codpais'), Tools::settings('default', 'codpais'));

        // nos guardamos el valor actual
        $value = Tools::settings('default', 'codpais');

        // cambiamos el valor
        Tools::settingsSet('default', 'codpais', '222');

        // comprobamos que se ha cambiado
        $this->assertEquals('222', Tools::settings('default', 'codpais'));

        // guardamos los cambios
        $this->assertTrue(Tools::settingsSave());

        // comprobamos que se ha cambiado
        $settings = new Settings();
        $this->assertTrue($settings->load('default'));
        $this->assertEquals('222', $settings->getProperty('codpais'));

        // volvemos a poner el valor original
        Tools::settingsSet('default', 'codpais', $value);

        // guardamos los cambios
        $this->assertTrue(Tools::settingsSave());

        // comprobamos que se ha cambiado
        $this->assertTrue($settings->load('default'));
        $this->assertEquals($value, $settings->getProperty('codpais'));
    }

    public function testSettingsClear(): void
    {
        // nos guardamos el valor actual
        $value = Tools::settings('default', 'codpais');

        // cambiamos el valor
        Tools::settingsSet('default', 'codpais', '666');

        // comprobamos que se ha cambiado
        $this->assertEquals('666', Tools::settings('default', 'codpais'));
        $this->assertNotEquals($value, Tools::settings('default', 'codpais'));

        // limpiamos la cache
        Tools::settingsClear();

        // comprobamos que vuelve a ser el valor original
        $this->assertEquals($value, Tools::settings('default', 'codpais'));
    }

    public function testSettingsEmptyCacheIsIgnored(): void
    {
        $value = $this->getStoredCodpais();

        // simulamos la caché que dejaba una lectura fallida de la tabla settings
        Tools::settingsClear();
        Cache::set('tools-settings', []);

        // la configuración se vuelve a leer de la base de datos en lugar de usar la caché vacía
        $this->assertEquals($value, Tools::settings('default', 'codpais'));
        $this->assertNotEmpty(Cache::get('tools-settings'));
    }

    public function testSettingsFailedReadIsNotCached(): void
    {
        $value = $this->getStoredCodpais();

        // la lectura de la configuración falla porque no hay conexión con la base de datos
        $db = new DataBase();
        Tools::settingsClear();
        $db->close();
        $this->assertEquals('test-default', Tools::settings('default', 'codpais', 'test-default'));
        $this->assertTrue($db->connect());

        // la lectura fallida no se ha cacheado y, al limpiar, se vuelve a leer de la base de datos
        $this->assertNull(Cache::get('tools-settings'));
        Tools::settingsClear();
        $this->assertEquals($value, Tools::settings('default', 'codpais'));
    }

    public function testSettingsSaveAddsMissingKeys(): void
    {
        $group = 'test-settings-' . Tools::randomString(8);

        // una clave leída con valor predeterminado se guarda si no existía
        $this->assertEquals('first', Tools::settings($group, 'key', 'first'));
        $this->assertTrue(Tools::settingsSave());

        $settings = new Settings();
        $this->assertTrue($settings->load($group));
        $this->assertEquals('first', $settings->getProperty('key'));

        // pero otro valor predeterminado no sustituye al guardado
        Tools::settingsClear();
        $this->assertEquals('first', Tools::settings($group, 'key', 'second'));
        $this->assertTrue(Tools::settingsSave());
        $this->assertTrue($settings->load($group));
        $this->assertEquals('first', $settings->getProperty('key'));

        $this->assertTrue($settings->delete());
        Tools::settingsClear();
    }

    public function testSettingsSaveKeepsStoredKeys(): void
    {
        $value = $this->getStoredCodpais();
        $settings = new Settings();
        $this->assertTrue($settings->load('default'));
        $original = $settings->getProperties();

        try {
            // simulamos la configuración incompleta que queda en memoria tras una lectura fallida,
            // con un valor predeterminado distinto del guardado
            Tools::settingsClear();
            $property = new ReflectionProperty(Tools::class, 'settings');
            $property->setValue(null, ['default' => ['codpais' => 'test-default']]);

            Tools::settingsSet('default', 'test_saved_key', 'test-value');
            $this->assertTrue(Tools::settingsSave());

            // se conservan todas las claves guardadas, incluido el valor de codpais, y se añade la nueva
            $this->assertTrue($settings->load('default'));
            $expected = $original;
            $expected['test_saved_key'] = 'test-value';
            $this->assertEquals($expected, $settings->getProperties());
            $this->assertEquals($value, $settings->getProperty('codpais'));
        } finally {
            // restauramos la fila default aunque falle el test
            $settings->name = 'default';
            $settings->setProperties($original);
            $settings->save();
            Tools::settingsClear();
        }
    }

    public function testKebab(): void
    {
        // casos básicos
        $this->assertEquals('mi-clase', Tools::kebab('MiClase'));
        $this->assertEquals('mi-variable', Tools::kebab('miVariable'));
        $this->assertEquals('html-parser', Tools::kebab('HTMLParser'));
        $this->assertEquals('nombre-completo', Tools::kebab('NombreCompleto'));

        // casos con espacios y caracteres especiales
        $this->assertEquals('mi-clase-especial', Tools::kebab('Mi Clase Especial'));
        $this->assertEquals('texto-con-acentos-aeiou', Tools::kebab('Texto Con Acentos áéíóú'));
        $this->assertEquals('texto-123', Tools::kebab('Texto 123'));

        // casos edge
        $this->assertEquals('', Tools::kebab(''));
        $this->assertEquals('a', Tools::kebab('A'));
        $this->assertEquals('a-b', Tools::kebab('A B'));
        $this->assertEquals('test-123-abc', Tools::kebab('Test_123_ABC'));
    }

    public function testSlug(): void
    {
        $text = ' aeiou áéíóú--àèìòù  âêîôû ãõ çñ ';
        $this->assertEquals('aeiou-aeiou-aeiou-aeiou-ao-cn', Tools::slug($text));
        $this->assertEquals('aeiou_aeiou_aeiou_aeiou_ao_cn', Tools::slug($text, '_'));
        $this->assertEquals('aeiou_aeio', Tools::slug($text, '_', 10));
    }

    public function testTextBreak(): void
    {
        // acortamos el texto de varias formas
        $text = "Lorem ipsum dolor sit amet, consectetur adipiscing elit. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet, "
            . "nisl nisl aliquam nisl, nec aliquet nisl nisl nec nisl. Nullam auctor, nisl nec ultricies aliquet";

        $this->assertEquals("Lorem ipsum dolor sit amet, consectetur...", Tools::textBreak($text, 42));
        $this->assertEquals("Lorem ipsum dolor sit amet, consectetur...", Tools::textBreak($text, 43));
        $this->assertEquals("Lorem ipsum dolor sit amet, consectetur...", Tools::textBreak($text, 44));
        $this->assertEquals("Lorem ipsum dolor sit amet,...", Tools::textBreak($text, 30));
        $this->assertEquals("Lorem ipsum dolor sit amet,(...)", Tools::textBreak($text, 32, '(...)'));

        // comprobamos que podemos pasar un null a la función
        $this->assertEquals('', Tools::textBreak(null));
    }

    public function testBytes(): void
    {
        Tools::settingsSet('default', 'decimal_separator', '.');
        Tools::settingsSet('default', 'thousands_separator', '_');

        $this->assertEquals('0 bytes', Tools::bytes(0, 0));
        $this->assertEquals('1.0 byte', Tools::bytes(1, 1));
        $this->assertEquals('2.00 bytes', Tools::bytes(2));
        $this->assertEquals('1.0 KB', Tools::bytes(1025, 1));
        $this->assertEquals('1 MB', Tools::bytes(1048577, 0));
        $this->assertEquals('1.00 GB', Tools::bytes(1073741825));
        $this->assertEquals('1_024.00 GB', Tools::bytes(1099511627776));

        $this->assertEquals('0 bytes', Tools::bytes(null, 0));
    }

    public function testMoney(): void
    {
        // ponemos el número de decimales a 2 y la divisa EUR
        Tools::settingsSet('default', 'decimals', 2);
        Tools::settingsSet('default', 'coddivisa', 'EUR');
        Tools::settingsSet('default', 'decimal_separator', '.');
        Tools::settingsSet('default', 'thousands_separator', ' ');
        Tools::settingsSet('default', 'currency_position', 'right');

        $this->assertEquals('0.00 €', Tools::money(0));
        $this->assertEquals('1.00 €', Tools::money(1));
        $this->assertEquals('1.23 €', Tools::money(1.23));
        $this->assertEquals('1.23 €', Tools::money(1.234));
        $this->assertEquals('1 234.56 €', Tools::money(1234.56));
        $this->assertEquals('0.00 €', Tools::money(null));
        $this->assertEquals('-1.00 €', Tools::money(-1));
        $this->assertEquals('-1.23 €', Tools::money(-1.23));
        $this->assertEquals('-1.23 €', Tools::money(-1.234));
        $this->assertEquals('-1 234.56 €', Tools::money(-1234.56));
        $this->assertEquals('-1 234.4 €', Tools::money(-1234.40, '', 1));
        $this->assertEquals('-1 234 €', Tools::money(-1234.40, '', 0));

        // probamos con otra divisa
        $this->assertEquals('1.23 ?', Tools::money(1.234, 'TES'));

        // creamos una divisa nueva
        $divisa = new Divisa();
        $divisa->coddivisa = 'TES';
        $divisa->descripcion = 'Test';
        $divisa->simbolo = 'X';
        $this->assertTrue($divisa->save());

        // probamos con la divisa
        $this->assertEquals('1.23 X', Tools::money(1.234, 'TES'));

        // eliminamos la divisa
        $this->assertTrue($divisa->delete());
    }

    public function testNumber(): void
    {
        $this->assertEquals('0.00', Tools::number(0, 2));
        $this->assertEquals('1.00', Tools::number(1, 2));
        $this->assertEquals('1.0', Tools::number(1.00, 1));
        $this->assertEquals('1', Tools::number(1.00, 0));
        $this->assertEquals('0.00', Tools::number(null, 2));

        $this->assertEquals('1.23', Tools::number(1.234, 2));
        $this->assertEquals('1.234', Tools::number(1.234, 3));
        $this->assertEquals('1.23', Tools::number(1.234, 2));
    }

    public function testDecimals(): void
    {
        // guardamos el valor actual
        $originalDecimals = Tools::settings('default', 'decimals');

        // probamos con diferentes configuraciones de decimales
        Tools::settingsSet('default', 'decimals', 2);
        $this->assertEquals(2, Tools::decimals());

        Tools::settingsSet('default', 'decimals', 3);
        $this->assertEquals(3, Tools::decimals());

        Tools::settingsSet('default', 'decimals', 0);
        $this->assertEquals(0, Tools::decimals());

        Tools::settingsSet('default', 'decimals', 4);
        $this->assertEquals(4, Tools::decimals());

        // restauramos el valor original
        Tools::settingsSet('default', 'decimals', $originalDecimals);
    }

    public function testRound(): void
    {
        // guardamos el valor actual
        $originalDecimals = Tools::settings('default', 'decimals');

        // probamos con 2 decimales
        Tools::settingsSet('default', 'decimals', 2);
        $this->assertEquals(1.23, Tools::round(1.234));
        $this->assertEquals(1.24, Tools::round(1.235));
        $this->assertEquals(-1.23, Tools::round(-1.234));
        $this->assertEquals(-1.24, Tools::round(-1.235));
        $this->assertEquals(0.0, Tools::round(null));
        $this->assertEquals(0.0, Tools::round(0.0));

        // sumas que caen en medio céntimo: en coma flotante quedan justo por debajo (11,774999999999999) y PHP 8.4
        // ya no lo corrige en round(); el resultado tiene que ser el mismo con cualquier versión de PHP
        $this->assertSame(11.78, Tools::round(3.925 + 7.85));
        $this->assertSame(3.6, Tools::round(0.70244 + 2.89256));
        $this->assertSame(-11.78, Tools::round(-3.925 - 7.85));
        $this->assertSame(0.29, Tools::round(0.285));
        $this->assertSame(1.01, Tools::round(1.005));
        $this->assertSame(INF, Tools::round(INF));
        $this->assertTrue(is_nan(Tools::round(NAN)));

        // con un locale de coma decimal el resultado es el mismo (si el sistema tiene alguno instalado)
        $locale = setlocale(LC_NUMERIC, '0');
        if (false !== setlocale(LC_NUMERIC, 'es_ES.UTF-8', 'es_ES', 'de_DE.UTF-8', 'fr_FR.UTF-8')) {
            $this->assertSame(11.78, Tools::round(3.925 + 7.85));
            $this->assertSame(1234.57, Tools::round(1234.5678));
        }
        setlocale(LC_NUMERIC, $locale);

        // probamos con 0 decimales
        Tools::settingsSet('default', 'decimals', 0);
        $this->assertEquals(1.0, Tools::round(1.234));
        $this->assertEquals(1.0, Tools::round(1.4));
        $this->assertEquals(2.0, Tools::round(1.5));
        $this->assertEquals(2.0, Tools::round(1.6));
        $this->assertEquals(-1.0, Tools::round(-1.4));
        $this->assertEquals(-2.0, Tools::round(-1.5));

        // probamos con 3 decimales
        Tools::settingsSet('default', 'decimals', 3);
        $this->assertEquals(1.235, Tools::round(1.2345));
        $this->assertEquals(1.235, Tools::round(1.2354));
        $this->assertEquals(1.236, Tools::round(1.2355));

        // casos especiales
        $this->assertEquals(1.0, Tools::round(1.0));
        $this->assertEquals(123.457, Tools::round(123.4567));

        // restauramos el valor original
        Tools::settingsSet('default', 'decimals', $originalDecimals);
    }

    private function getStoredCodpais(): string
    {
        // nos aseguramos de que la fila default existe en la base de datos
        Tools::settingsClear();
        Tools::settingsSet('default', 'codpais', Tools::settings('default', 'codpais', 'ESP'));
        $this->assertTrue(Tools::settingsSave());

        Tools::settingsClear();
        $value = Tools::settings('default', 'codpais');
        $this->assertNotEmpty($value);
        return $value;
    }
}
