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

use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Internal\Plugin;
use FacturaScripts\Core\Plugins;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use ZipArchive;

final class PluginsTest extends TestCase
{
    use LogErrorsTrait;

    public static function setUpBeforeClass(): void
    {
        MiniLog::clear();
    }

    public function testFolder(): void
    {
        // si no existe la carpeta Plugins, la creamos
        if (!is_dir(Plugins::folder())) {
            mkdir(Plugins::folder());
        }

        $this->assertDirectoryExists(Plugins::folder());
    }

    public function testList(): void
    {
        $list = Plugins::list();
        $this->assertIsArray($list);

        // comprobamos que es el mismo número de directorios que de plugins
        $this->assertCount(count($list), glob(Plugins::folder() . '/*', GLOB_ONLYDIR));
    }

    public function testDisableAllPlugins(): void
    {
        foreach (Plugins::enabled() as $pluginName) {
            $this->assertTrue(Plugins::disable($pluginName));
        }

        $this->assertEmpty(Plugins::enabled());
    }

    public function testNoPluginFile(): void
    {
        // obtenemos la lista de plugin
        $initialList = Plugins::list();

        $this->assertFalse(Plugins::add(__DIR__ . '/../__files/NoPluginFile.zip'));

        // comprobamos que no se ha añadido ningún plugin
        $this->assertEquals($initialList, Plugins::list());
    }

    public function testBadPluginStructure(): void
    {
        // obtenemos la lista de plugin
        $initialList = Plugins::list();

        $this->assertFalse(Plugins::add(__DIR__ . '/../__files/BadPluginStructure.zip'));

        // comprobamos que no se ha añadido ningún plugin
        $this->assertEquals($initialList, Plugins::list());
    }

    public function testEmptyPlugin(): void
    {
        // obtenemos la lista de plugin
        $initialList = Plugins::list();

        $this->assertFalse(Plugins::add(__DIR__ . '/../__files/EmptyPlugin.zip'));

        // comprobamos que no se ha añadido ningún plugin
        $this->assertEquals($initialList, Plugins::list());
    }

    public function testPlugin1(): void
    {
        // obtenemos la lista de plugin
        $initialList = Plugins::list();

        $zipPath = __DIR__ . '/../__files/TestPlugin1.zip';
        $this->assertFalse(Plugins::add($zipPath));

        // comprobamos que no se ha añadido ningún plugin
        $this->assertEquals($initialList, Plugins::list());

        // cargamos los datos
        $plugin = Plugin::getFromZip($zipPath);
        $this->assertEquals('TestPlugin1', $plugin->name);
        $this->assertFalse($plugin->enabled);
        $this->assertFalse($plugin->installed);
    }

    public function testPlugin2(): void
    {
        // obtenemos la lista de plugin
        $initialList = Plugins::list();

        $zipPath = __DIR__ . '/../__files/TestPlugin2.zip';
        $this->assertTrue(Plugins::add($zipPath));

        // comprobamos que el mensaje del log incluye la versión instalada
        $version = Plugin::getFromZip($zipPath)->version;
        $messages = MiniLog::read('core', ['notice']);
        $this->assertNotEmpty($messages);
        $this->assertSame('TestPlugin2 ' . $version, end($messages)['context']['%pluginName%']);

        // comprobamos que se ha añadido un plugin
        $this->assertCount(count($initialList) + 1, Plugins::list());

        // comprobamos que se ha creado el directorio del plugin
        $this->assertDirectoryExists(Plugins::folder() . '/TestPlugin2');

        // comprobamos que se han copiado los archivos del plugin
        $this->assertFileExists(Plugins::folder() . '/TestPlugin2/facturascripts.ini');
        $this->assertFileExists(Plugins::folder() . '/TestPlugin2/XMLView/TestFile.xml');

        // comprobamos la información del plugin
        $plugin = Plugins::get('TestPlugin2');
        $this->assertEquals('TestPlugin2', $plugin->name);
        $this->assertEquals('Description Test Plugin 2', $plugin->description);
        $this->assertEquals(1, $plugin->version);
        $this->assertEquals(2025, $plugin->min_version);
        $this->assertTrue($plugin->compatible);
        $this->assertTrue($plugin->installed);
        $this->assertFalse($plugin->enabled);

        // activamos el plugin
        $this->assertTrue(Plugins::enable('TestPlugin2'));

        // comprobamos que se ha activado el plugin
        $plugin = Plugins::get('TestPlugin2');
        $this->assertTrue($plugin->enabled);
        $this->assertTrue($plugin->post_enable);
        $this->assertFalse($plugin->post_disable);
        $this->assertContains('TestPlugin2', Plugins::enabled());
        $this->assertTrue(Plugins::isEnabled('TestPlugin2'));

        // comprobamos que el archivo se ha copiado a Dinamic
        $this->assertFileExists(Tools::folder() . '/Dinamic/XMLView/TestFile.xml');

        // comprobamos que no podemos eliminar sin desactivar
        $this->assertFalse(Plugins::remove('TestPlugin2'));

        // desactivamos el plugin
        $this->assertTrue(Plugins::disable('TestPlugin2'));

        // comprobamos que se ha desactivado el plugin
        $plugin = Plugins::get('TestPlugin2');
        $this->assertFalse($plugin->enabled);
        $this->assertFalse($plugin->post_enable);
        $this->assertTrue($plugin->post_disable);
        $this->assertNotContains('TestPlugin2', Plugins::enabled());
        $this->assertFalse(Plugins::isEnabled('TestPlugin2'));

        // eliminamos el plugin
        $this->assertTrue(Plugins::remove('TestPlugin2'));

        // comprobamos que se ha eliminado el plugin
        $this->assertNull(Plugins::get('TestPlugin2'));
        $this->assertEquals($initialList, Plugins::list());
    }

    public function testUpdatePlugin2(): void
    {
        $zipPath = __DIR__ . '/../__files/TestPlugin2.zip';

        // añadimos el plugin
        $this->assertTrue(Plugins::add($zipPath));

        // añadimos un archivo al plugin
        $filePath = Plugins::folder() . '/TestPlugin2/README.md';
        $this->assertTrue(file_put_contents($filePath, 'Test') !== false);

        // añadimos test = 1 al final del archivo facturascripts.ini
        $iniPath = Plugins::folder() . '/TestPlugin2/facturascripts.ini';
        $this->assertTrue(file_put_contents($iniPath, PHP_EOL . 'test = 1', FILE_APPEND) !== false);

        // actualizamos el plugin
        $this->assertTrue(Plugins::add($zipPath));

        // comprobamos que el archivo se ha eliminado
        $this->assertFileDoesNotExist($filePath);

        // comprobamos que el archivo facturascripts.ini se ha restaurado
        $this->assertFileExists($iniPath);
        $this->assertStringNotContainsString('test = 1', file_get_contents($iniPath));

        // comprobamos que sigue instalado
        $plugin = Plugins::get('TestPlugin2');
        $this->assertTrue($plugin->installed);
        $this->assertFalse($plugin->enabled);

        // eliminamos el plugin
        $this->assertTrue(Plugins::remove('TestPlugin2'));

        // comprobamos que se ha eliminado el plugin
        $this->assertNull(Plugins::get('TestPlugin2'));
    }

    public function testUpdateEnabledPlugin2(): void
    {
        $zipPath = __DIR__ . '/../__files/TestPlugin2.zip';

        // añadimos el plugin
        $this->assertTrue(Plugins::add($zipPath));

        // activamos el plugin
        $this->assertTrue(Plugins::enable('TestPlugin2'));
        $this->assertTrue(Plugins::get('TestPlugin2')->post_enable);
        Plugins::init();
        $this->assertFalse(Plugins::get('TestPlugin2')->post_enable);

        // añadimos un archivo al plugin
        $filePath = Plugins::folder() . '/TestPlugin2/README.md';
        $this->assertTrue(file_put_contents($filePath, 'Test') !== false);

        // añadimos test = 2 al final del archivo facturascripts.ini
        $iniPath = Plugins::folder() . '/TestPlugin2/facturascripts.ini';
        $this->assertTrue(file_put_contents($iniPath, PHP_EOL . 'test = 2', FILE_APPEND) !== false);

        // actualizamos el plugin
        $this->assertTrue(Plugins::add($zipPath));

        // comprobamos que el archivo se ha eliminado
        $this->assertFileDoesNotExist($filePath);

        // comprobamos que el archivo facturascripts.ini se ha restaurado
        $this->assertFileExists($iniPath);
        $this->assertStringNotContainsString('test = 2', file_get_contents($iniPath));

        // comprobamos que sigue instalado
        $plugin = Plugins::get('TestPlugin2');
        $this->assertTrue($plugin->installed);
        $this->assertTrue($plugin->enabled);

        // comprobamos que se ha marcado ejecutar el post_enable
        $this->assertTrue($plugin->post_enable);

        // desactivamos el plugin
        $this->assertTrue(Plugins::disable('TestPlugin2'));

        // eliminamos el plugin
        $this->assertTrue(Plugins::remove('TestPlugin2'));

        // comprobamos que se ha eliminado el plugin
        $this->assertNull(Plugins::get('TestPlugin2'));
    }

    public function testUpdateEnabledPluginWithNewRequire(): void
    {
        // añadimos y activamos el plugin
        $this->assertTrue(Plugins::add(__DIR__ . '/../__files/TestPlugin2.zip'));
        $this->assertTrue(Plugins::enable('TestPlugin2'));
        Plugins::init();

        // actualizamos a una versión que necesita un plugin que no tenemos
        $zipPath = $this->buildPluginZip('TestPlugin2', 'TestPlugin2', 'MissingPlugin');
        $this->assertTrue(Plugins::add($zipPath));
        unlink($zipPath);

        // comprobamos que se ha instalado la nueva versión
        $iniPath = Plugins::folder() . '/TestPlugin2/facturascripts.ini';
        $this->assertStringContainsString('MissingPlugin', file_get_contents($iniPath));

        // comprobamos que se ha desactivado y que se ha avisado del plugin que falta
        $plugin = Plugins::get('TestPlugin2');
        $this->assertTrue($plugin->installed);
        $this->assertFalse($plugin->enabled);
        $this->assertFalse($plugin->post_enable);
        $this->assertFalse(Plugins::isEnabled('TestPlugin2'));
        $warnings = array_column(MiniLog::read('', ['warning']), 'message');
        $this->assertContains(Tools::trans('plugin-needed', ['%pluginName%' => 'MissingPlugin']), $warnings);

        // no se puede volver a activar mientras falte la dependencia
        $this->assertFalse(Plugins::enable('TestPlugin2'));

        // eliminamos el plugin
        $this->assertTrue(Plugins::remove('TestPlugin2'));
        $this->assertNull(Plugins::get('TestPlugin2'));
    }

    public function testPlugin3(): void
    {
        // obtenemos la lista de plugin
        $initialList = Plugins::list();

        $this->assertTrue(Plugins::add(__DIR__ . '/../__files/TestPlugin3.zip'));

        // comprobamos que se ha añadido un plugin
        $this->assertCount(count($initialList) + 1, Plugins::list());

        // comprobamos la información del plugin
        $plugin = Plugins::get('TestPlugin3');
        $this->assertEquals('TestPlugin3', $plugin->name);
        $this->assertEquals('Test Plugin 3 description', $plugin->description);
        $this->assertEquals(1.1, $plugin->version);
        $this->assertEquals(2025, $plugin->min_version);
        $this->assertIsArray($plugin->require);
        $this->assertContains('TestPlugin2', $plugin->require);

        // comprobamos que no podemos activar el plugin porque no tenemos activado el plugin TestPlugin2
        $this->assertFalse(Plugins::enable('TestPlugin3'));

        // añadimos y activamos el plugin TestPlugin2
        $this->assertTrue(Plugins::add(__DIR__ . '/../__files/TestPlugin2.zip'));
        $this->assertTrue(Plugins::enable('TestPlugin2'));

        // comprobamos que ahora podemos activar el plugin TestPlugin3
        $this->assertTrue(Plugins::enable('TestPlugin3'));

        // comprobamos que se han activado los dos plugins
        $this->assertContains('TestPlugin2', Plugins::enabled());
        $this->assertContains('TestPlugin3', Plugins::enabled());

        // comprobamos el hash md5 del archivo Dinamic/XMLView/TestFile.xml
        // para ver que es el del plugin TestPlugin3 y no el del plugin TestPlugin2
        $this->assertEquals('a0e5e1f1959a473c5f125d425f240ca2', md5_file(Tools::folder() . '/Dinamic/XMLView/TestFile.xml'));

        // desactivamos el plugin TestPlugin2
        $this->assertTrue(Plugins::disable('TestPlugin2'));

        // comprobamos que se ha desactivado el plugin TestPlugin3
        $this->assertFalse(Plugins::isEnabled('TestPlugin3'));

        // comprobamos que se ha avisado del motivo y de la desactivación en cascada
        $warnings = array_column(MiniLog::read('', ['warning']), 'message');
        $this->assertContains(Tools::trans('plugin-needed', ['%pluginName%' => 'TestPlugin2']), $warnings);
        $notices = array_column(MiniLog::read('', ['notice']), 'message');
        $this->assertContains(Tools::trans('plugin-disabled', ['%pluginName%' => 'TestPlugin3']), $notices);

        // eliminamos los dos plugins
        $this->assertTrue(Plugins::remove('TestPlugin2'));
        $this->assertTrue(Plugins::remove('TestPlugin3'));

        // comprobamos que se han eliminado los dos plugins
        $this->assertNull(Plugins::get('TestPlugin2'));
        $this->assertNull(Plugins::get('TestPlugin3'));
    }

    public function testPluginMinVersion2028(): void
    {
        // comprobamos que no podemos añadir el plugin
        $zipPath = __DIR__ . '/../__files/PluginMinVersion2028.zip';
        $this->assertFalse(Plugins::add($zipPath));

        // leemos los datos del plugin
        $plugin = Plugin::getFromZip($zipPath);
        $this->assertEquals('PluginMinVersion2028', $plugin->name);
        $this->assertEquals('Plugin with min_version = 2028', $plugin->description);
        $this->assertEquals(2, $plugin->version);
        $this->assertEquals(2028, $plugin->min_version);
    }

    public function testPluginMinPHP83(): void
    {
        $zipPath = __DIR__ . '/../__files/PluginMinPHP83.zip';

        // si la versión de PHP es menor que 8.3, no podemos añadir el plugin
        if (version_compare(PHP_VERSION, '8.3.0') < 0) {
            $this->assertFalse(Plugins::add($zipPath));

            // leemos los datos del plugin
            $plugin = Plugin::getFromZip($zipPath);
            $this->assertEquals('PluginMinPHP83', $plugin->name);
            $this->assertEquals('Plugin with min_php = 8.3', $plugin->description);
            $this->assertEquals(3, $plugin->version);
            $this->assertEquals(2025, $plugin->min_version);
            $this->assertEquals('8.3', $plugin->min_php);
            return;
        }

        // la versión de PHP es mayor o igual que 8.3, podemos añadir el plugin
        $this->assertTrue(Plugins::add($zipPath));

        // comprobamos que podemos activar el plugin
        $this->assertTrue(Plugins::enable('PluginMinPHP83'));

        // comprobamos que podemos eliminar el plugin
        $this->assertTrue(Plugins::disable('PluginMinPHP83'));
        $this->assertTrue(Plugins::remove('PluginMinPHP83'));
    }

    public function testPluginRequirePHP(): void
    {
        // comprobamos que podemos añadir el plugin
        $zipPath = __DIR__ . '/../__files/PluginRequirePHP.zip';
        $this->assertTrue(Plugins::add($zipPath));

        // comprobamos los datos del plugin
        $plugin = Plugins::get('PluginRequirePHP');
        $this->assertEquals('PluginRequirePHP', $plugin->name);
        $this->assertEquals("Plugin with require_php = 'yolo,yolo2'", $plugin->description);
        $this->assertEquals(1.3, $plugin->version);
        $this->assertEquals(2025, $plugin->min_version);
        $this->assertIsArray($plugin->require_php);
        $this->assertContains('yolo', $plugin->require_php);
        $this->assertContains('yolo2', $plugin->require_php);

        // comprobamos que no podemos activar el plugin
        $this->assertFalse(Plugins::enable('PluginRequirePHP'));

        // comprobamos que podemos eliminar el plugin
        $this->assertTrue(Plugins::remove('PluginRequirePHP'));
    }

    public function testPluginRenameFolder(): void
    {
        // comprobamos que podemos añadir el plugin
        $zipPath = __DIR__ . '/../__files/RenameFolder.zip';
        $this->assertTrue(Plugins::add($zipPath));

        // comprobamos los datos del plugin
        $plugin = Plugins::get('RenameFolder');
        $this->assertEquals('RenameFolder', $plugin->name);
        $this->assertEquals('RenameFolder', $plugin->folder);

        // comprobamos que la carpeta del plugin se ha renombrado
        $this->assertTrue(is_dir(Plugins::folder() . '/RenameFolder'));

        // comprobamos que podemos activar el plugin
        $this->assertTrue(Plugins::enable('RenameFolder'));

        // comprobamos que podemos desactivar el plugin
        $this->assertTrue(Plugins::disable('RenameFolder'));

        // comprobamos que podemos eliminar el plugin
        $this->assertTrue(Plugins::remove('RenameFolder'));

        // comprobamos que la carpeta del plugin se ha eliminado
        $this->assertFalse(is_dir(Plugins::folder() . '/RenameFolder'));

        // comprobamos que ya no podemos obtener los datos del plugin
        $this->assertNull(Plugins::get('RenameFolder'));
    }

    public function testStaleFolderInPluginsJson(): void
    {
        // instalamos TestPlugin2 de forma normal
        $this->assertTrue(Plugins::add(__DIR__ . '/../__files/TestPlugin2.zip'));

        // verificamos que el folder instalado es correcto
        $this->assertEquals('TestPlugin2', Plugins::get('TestPlugin2')->folder);

        // corrompemos plugins.json con un folder obsoleto (simula el escenario del bug:
        // el usuario tenía la carpeta con otro nombre y la renombró manualmente)
        $jsonPath = Tools::folder('MyFiles', Plugins::FILE_NAME);
        $data = json_decode(file_get_contents($jsonPath), true);
        foreach ($data as &$item) {
            if ($item['name'] === 'TestPlugin2') {
                $item['folder'] = 'TestPlugin2-old-folder';
                break;
            }
        }
        file_put_contents($jsonPath, json_encode($data, JSON_PRETTY_PRINT));

        // reseteamos el caché estático para forzar recarga desde disco
        $ref = new \ReflectionClass(Plugins::class);
        $prop = $ref->getProperty('plugins');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        // con el bug: enable() falla porque folder='TestPlugin2-old-folder' !== name='TestPlugin2'
        // con el fix: enable() funciona porque loadFromFile() corrige el folder obsoleto
        $this->assertTrue(Plugins::enable('TestPlugin2'));

        // limpieza
        $this->assertTrue(Plugins::disable('TestPlugin2'));
        $this->assertTrue(Plugins::remove('TestPlugin2'));
        $this->assertNull(Plugins::get('TestPlugin2'));
    }


    public function testPluginsOrder(): void
    {
        // añadimos los plugins TestPlugin3, TestPlugin2 y TestPlugin4
        $this->assertTrue(Plugins::add(__DIR__ . '/../__files/TestPlugin3.zip'));
        $this->assertTrue(Plugins::add(__DIR__ . '/../__files/TestPlugin2.zip'));
        $this->assertTrue(Plugins::add(__DIR__ . '/../__files/TestPlugin4.zip'));

        // activamos los plugins TestPlugin2, TestPlugin4 y TestPlugin3
        $this->assertTrue(Plugins::enable('TestPlugin2'));
        $this->assertTrue(Plugins::enable('TestPlugin4'));
        $this->assertTrue(Plugins::enable('TestPlugin3'));

        // comprobamos que los plugins están en el orden correcto
        $this->assertEquals(['TestPlugin2', 'TestPlugin4', 'TestPlugin3'], Plugins::enabled());

        $lstByOrder = Plugins::list(true, 'order');
        $count = count($lstByOrder);
        $this->assertEquals('TestPlugin2', $lstByOrder[$count - 3]->name);
        $this->assertEquals('TestPlugin4', $lstByOrder[$count - 2]->name);
        $this->assertEquals('TestPlugin3', $lstByOrder[$count - 1]->name);

        // desactivamos todos los plugins
        foreach (Plugins::enabled() as $pluginName) {
            $this->assertTrue(Plugins::disable($pluginName));
        }

        // activamos los plugins TestPlugin4, TestPlugin2 y TestPlugin3
        $this->assertTrue(Plugins::enable('TestPlugin4'));
        $this->assertTrue(Plugins::enable('TestPlugin2'));
        $this->assertTrue(Plugins::enable('TestPlugin3'));

        // comprobamos que los plugins están en el orden correcto
        $this->assertEquals(['TestPlugin4', 'TestPlugin2', 'TestPlugin3'], Plugins::enabled());

        // desactivamos todos los plugins
        foreach (Plugins::enabled() as $pluginName) {
            $this->assertTrue(Plugins::disable($pluginName));
        }

        // eliminamos los plugins
        $this->assertTrue(Plugins::remove('TestPlugin2'));
        $this->assertTrue(Plugins::remove('TestPlugin3'));
        $this->assertTrue(Plugins::remove('TestPlugin4'));
    }

    public function testReorder(): void
    {
        // añadimos dos plugins
        foreach (['OrderA', 'OrderB'] as $name) {
            $zipPath = $this->buildPluginZip($name, $name);
            $this->assertTrue(Plugins::add($zipPath));
            unlink($zipPath);
        }

        // los activamos, y reactivamos el primero: el orden se numera desde 1 y sin huecos
        $this->assertTrue(Plugins::enable('OrderA'));
        $this->assertTrue(Plugins::enable('OrderB'));
        $this->assertTrue(Plugins::disable('OrderA'));
        $this->assertSame(1, Plugins::get('OrderB')->order);
        $this->assertTrue(Plugins::enable('OrderA'));
        $this->assertSame(2, Plugins::get('OrderA')->order);
        $this->assertSame(['OrderB', 'OrderA'], Plugins::enabled());

        // sin dependencias no hay nada que reordenar
        $this->assertFalse(Plugins::reorder());
        $this->assertSame(['OrderB', 'OrderA'], Plugins::enabled());

        // modificamos a mano OrderB para que requiera OrderA, que está activado después
        $iniPath = Plugins::folder() . '/OrderB/facturascripts.ini';
        $this->assertNotFalse(file_put_contents($iniPath, 'require = "OrderA"' . PHP_EOL, FILE_APPEND));

        // recargamos la lista, como en una nueva petición: el orden sigue igual
        $property = new ReflectionProperty(Plugins::class, 'plugins');
        $property->setValue(null, null);
        $this->assertContains('OrderA', Plugins::get('OrderB')->require);
        $this->assertSame(['OrderB', 'OrderA'], Plugins::enabled());

        // al reordenar, OrderB queda después del plugin que requiere
        $this->assertTrue(Plugins::reorder());
        $this->assertSame(1, Plugins::get('OrderA')->order);
        $this->assertSame(2, Plugins::get('OrderB')->order);
        $this->assertSame(['OrderA', 'OrderB'], Plugins::enabled());

        // comprobamos que se ha guardado
        $this->assertSame(['OrderA' => 1, 'OrderB' => 2], $this->savedOrder());

        // si ya está ordenado, no cambia nada
        $this->assertFalse(Plugins::reorder());

        // actualizamos los plugins para invertir la dependencia: se reordenan al guardar
        $zipPath = $this->buildPluginZip('OrderB', 'OrderB');
        $this->assertTrue(Plugins::add($zipPath));
        unlink($zipPath);
        $this->assertSame(['OrderA', 'OrderB'], Plugins::enabled());
        $zipPath = $this->buildPluginZip('OrderA', 'OrderA', 'OrderB');
        $this->assertTrue(Plugins::add($zipPath));
        unlink($zipPath);
        $this->assertSame(['OrderB', 'OrderA'], Plugins::enabled());
        $this->assertSame(['OrderB' => 1, 'OrderA' => 2], $this->savedOrder());

        // eliminamos los plugins
        $this->assertTrue(Plugins::disable('OrderA'));
        $this->assertTrue(Plugins::disable('OrderB'));
        $this->assertTrue(Plugins::remove('OrderA'));
        $this->assertTrue(Plugins::remove('OrderB'));
    }

    public function testZipSlip(): void
    {
        // obtenemos la lista de plugins
        $initialList = Plugins::list();

        // intentamos añadir un plugin con path traversal (Zip Slip)
        $this->assertFalse(Plugins::add(__DIR__ . '/../__files/zip-slip-poc.zip'));

        // comprobamos que no se ha añadido ningún plugin
        $this->assertEquals($initialList, Plugins::list());

        // comprobamos que el archivo malicioso no se ha creado
        $this->assertFileDoesNotExist(Plugins::folder() . '/rce.php');
        $this->assertFileDoesNotExist(Tools::folder() . '/rce.php');
    }

    public function testPluginNameTraversal(): void
    {
        // obtenemos la lista de plugins
        $initialList = Plugins::list();

        // carpeta fuera de Plugins que el plugin intentaría borrar
        $victim = Tools::folder('poc_victim_' . Tools::randomString(8));
        mkdir($victim);
        file_put_contents($victim . '/keep.txt', 'KEEP');

        // carpeta fuera de Plugins a la que el plugin intentaría moverse
        $target = 'poc_traversal_' . Tools::randomString(8);

        // intentamos añadir plugins con nombres que salen de la carpeta Plugins
        foreach (['../' . basename($victim), '../' . $target, 'Evil/../..', 'Evil.Plugin'] as $name) {
            $zipPath = $this->buildPluginZip('Evil', $name);
            $this->assertFalse(Plugins::add($zipPath), 'plugin-name-accepted: ' . $name);
            unlink($zipPath);
        }

        // comprobamos que no se ha añadido ningún plugin, ni borrado ni movido nada
        $this->assertEquals($initialList, Plugins::list());
        $this->assertFileExists($victim . '/keep.txt');
        $this->assertDirectoryDoesNotExist(Tools::folder($target));
        $this->assertDirectoryDoesNotExist(Plugins::folder() . '/Evil');

        // eliminar un plugin con un nombre no válido tampoco borra nada
        $plugin = new Plugin(['name' => '../' . basename($victim)]);
        $this->assertFalse($plugin->delete());
        $this->assertFileExists($victim . '/keep.txt');

        unlink($victim . '/keep.txt');
        rmdir($victim);
    }

    public function testEnableMissingPlugin(): void
    {
        // activamos un plugin que no existe
        $this->assertFalse(Plugins::enable('MissingPlugin'));
    }

    public function testDisableMissingPlugin(): void
    {
        // desactivamos un plugin que no existe
        $this->assertFalse(Plugins::disable('MissingPlugin'));
    }

    public function testIsInstalled(): void
    {
        // Instalamos un plugin
        Plugins::add(__DIR__ . '/../__files/TestPlugin2.zip');

        // Comprobamos que se encuentra instalado
        $result = Plugins::isInstalled('TestPlugin2');
        $this->assertTrue($result);

        // Desinstalamos el plugin
        Plugins::remove('TestPlugin2');

        // Comprobamos que no se encuentra instalado
        $result = Plugins::isInstalled('TestPlugin2');
        $this->assertFalse($result);
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }

    private function buildPluginZip(string $folder, string $name, string $require = ''): string
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'fs_plugin_');

        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(
            $folder . '/facturascripts.ini',
            'name = "' . $name . '"' . "\ndescription = poc\nversion = 1\nmin_version = 2025\n"
            . ($require ? 'require = "' . $require . '"' . "\n" : '')
        );
        $zip->addFromString($folder . '/proof.txt', 'TRAVERSAL_OK');
        $zip->close();

        return $zipPath;
    }

    private function savedOrder(): array
    {
        $order = [];
        $saved = json_decode(file_get_contents(Tools::folder('MyFiles', Plugins::FILE_NAME)), true);
        foreach ($saved as $item) {
            if ($item['enabled']) {
                $order[$item['name']] = $item['order'];
            }
        }

        asort($order);
        return $order;
    }
}
