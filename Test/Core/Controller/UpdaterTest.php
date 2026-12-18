<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Test\Core\Controller;

use FacturaScripts\Core\Controller\Updater;
use FacturaScripts\Core\Internal\Forja;
use FacturaScripts\Core\Internal\Plugin;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Kernel;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Tools;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use ZipArchive;

final class UpdaterTest extends TestCase
{
    protected function tearDown(): void
    {
        Forja::$builds = null;
        $this->setForjaPluginList(null);
    }

    public function testCoreUpdateSkipsBuildsRequiringNewerPhp(): void
    {
        $nextVersion = Kernel::version() + 1;
        Forja::$builds = [[
            'project' => Forja::CORE_PROJECT_ID,
            'name' => 'CORE',
            'builds' => [
                $this->build($nextVersion, '99.0'),
                $this->build($nextVersion + 1, '99.0'),
            ],
        ]];
        $this->assertSame([], $this->coreItems());

        // una build posterior compatible con la versión actual de PHP sí se ofrece
        Forja::$builds[0]['builds'][] = $this->build($nextVersion + 2, PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
        $items = $this->coreItems();
        $this->assertCount(1, $items);
        $this->assertSame($nextVersion + 2, $items[0]['version']);
    }

    public function testDeploysPendingCoreUpdate(): void
    {
        // tras sustituir el núcleo queda pendiente reconstruir Dinamic en la siguiente petición
        $pendingFile = Tools::folder('MyFiles', Updater::DEPLOY_PENDING_FILE);
        file_put_contents($pendingFile, Tools::dateTime());

        new Updater('Updater');

        $this->assertFileDoesNotExist($pendingFile);
        $this->assertFileExists(Tools::folder('Dinamic', 'Model', 'Empresa.php'));
    }

    public function testPostUpdateNeedsTokenUnlessCoreWasUpdated(): void
    {
        $versionFile = Tools::folder('MyFiles', Updater::DEPLOYED_VERSION_FILE);
        $backup = file_exists($versionFile) ? file_get_contents($versionFile) : null;

        try {
            // sin versión desplegada, o con una anterior, se acaba de actualizar el núcleo:
            // la redirección la generó la versión anterior, sin token
            if (file_exists($versionFile)) {
                unlink($versionFile);
            }
            $this->assertTrue($this->canPostUpdate([]));
            file_put_contents($versionFile, (string)(Kernel::version() - 1));
            $this->assertTrue($this->canPostUpdate([]));

            // con la versión actual ya desplegada, se exige el token del formulario
            file_put_contents($versionFile, (string)Kernel::version());
            $this->assertFalse($this->canPostUpdate([]));
            $this->assertFalse($this->canPostUpdate(['multireqtoken' => 'invalid']));
            $this->assertFalse($this->canPostUpdate(['maintenance' => 'invalid']));
            $this->assertTrue($this->canPostUpdate([], true));
        } finally {
            if (null === $backup) {
                unlink($versionFile);
            } else {
                file_put_contents($versionFile, $backup);
            }
            MiniLog::clear();
        }
    }

    public function testObsoletePluginIsNotUpdated(): void
    {
        // sin lista pública de plugins, el id se toma de la lista de builds
        $this->setForjaPluginList([]);
        Forja::$builds = [[
            'project' => 999999,
            'idplugin' => 999999,
            'name' => 'UpdaterTestPlugin',
            'obsolete' => false,
            'replacement' => '',
            'builds' => [$this->build(2.0, null)],
        ]];

        $plugin = new Plugin(['name' => 'UpdaterTestPlugin']);
        $plugin->version = 1.0;
        $method = new ReflectionMethod(Updater::class, 'getUpdateItemsPlugin');
        $item = $method->invoke(null, $plugin);
        $this->assertSame(2.0, $item['version']);

        // una vez marcado como obsoleto, ya no se ofrece la actualización
        Forja::$builds[0]['obsolete'] = true;
        $this->assertSame([], $method->invoke(null, $plugin));
    }

    public function testDownloadedPluginUpdateWarnsMissingDependencies(): void
    {
        $this->setForjaPluginList([]);
        Forja::$builds = [[
            'project' => 999999,
            'idplugin' => 999999,
            'name' => 'UpdaterTestPlugin',
            'obsolete' => false,
            'replacement' => '',
            'builds' => [$this->build(2.0, null)],
        ]];

        $plugin = new Plugin(['name' => 'UpdaterTestPlugin']);
        $plugin->version = 1.0;
        $method = new ReflectionMethod(Updater::class, 'getUpdateItemsPlugin');

        // sin descargar la actualización no hay avisos
        $zipPath = Tools::folder('update-999999.zip');
        $this->assertFileDoesNotExist($zipPath);
        $item = $method->invoke(null, $plugin);
        $this->assertFalse($item['downloaded']);
        $this->assertSame([], $item['warnings']);

        try {
            // descargada una versión que requiere un plugin y una extensión que no tenemos, se avisa de ambos
            $this->buildUpdateZip($zipPath, "require = 'UpdaterMissingPlugin'\nrequire_php = 'yolo'\n");
            $item = $method->invoke(null, $plugin);
            $this->assertTrue($item['downloaded']);
            $this->assertSame([
                Tools::trans('plugin-needed', ['%pluginName%' => 'UpdaterMissingPlugin']),
                Tools::trans('php-extension-needed', ['%extension%' => 'yolo']),
            ], $item['warnings']);

            // si la versión descargada no requiere nada que falte, no hay avisos
            $this->buildUpdateZip($zipPath, "require_php = 'json'\n");
            $this->assertSame([], $method->invoke(null, $plugin)['warnings']);
        } finally {
            unlink($zipPath);
        }
    }

    public function testUpdateRootFilesSeparatesRestoreFileTime(): void
    {
        $origin = Tools::folder('MyFiles', 'Tmp', 'UpdaterTest', 'origin');
        $dest = Tools::folder('MyFiles', 'Tmp', 'UpdaterTest', 'dest');
        Tools::folderCheckOrCreate($origin);
        Tools::folderCheckOrCreate($dest);

        // ambos archivos del paquete con la misma fecha de modificación
        $time = time() - 3600;
        foreach (['index.php' => 'new index', 'replace_index_to_restore.php' => 'restore'] as $name => $content) {
            file_put_contents($origin . DIRECTORY_SEPARATOR . $name, $content);
            touch($origin . DIRECTORY_SEPARATOR . $name, $time);
        }
        file_put_contents($dest . DIRECTORY_SEPARATOR . 'index.php', 'old index');

        $method = new ReflectionMethod(Updater::class, 'updateRootFiles');
        $method->invoke(null, $origin, $dest);

        $index = $dest . DIRECTORY_SEPARATOR . 'index.php';
        $restore = $dest . DIRECTORY_SEPARATOR . 'replace_index_to_restore.php';
        $this->assertSame('new index', file_get_contents($index));
        $this->assertSame('restore', file_get_contents($restore));

        // opcache solo compara la fecha de modificación, así que deben ser distintas
        clearstatcache();
        $this->assertNotSame(filemtime($index), filemtime($restore));

        Tools::folderDelete(Tools::folder('MyFiles', 'Tmp', 'UpdaterTest'));
    }

    private function build(float $version, ?string $minPhp): array
    {
        return [
            'version' => $version,
            'stable' => true,
            'beta' => false,
            'mincore' => null,
            'maxcore' => null,
            'min_php' => $minPhp,
        ];
    }

    private function buildUpdateZip(string $zipPath, string $extraIni): void
    {
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(
            'UpdaterTestPlugin/facturascripts.ini',
            "name = 'UpdaterTestPlugin'\nversion = 2\nmin_version = 2025\n" . $extraIni
        );
        $zip->close();
    }

    private function canPostUpdate(array $query, bool $withToken = false): bool
    {
        $controller = new Updater('Updater');
        if ($withToken) {
            $query['multireqtoken'] = $controller->multiRequestProtection->newToken();
        }
        $controller->request = new Request(['query' => $query]);

        $method = new ReflectionMethod(Updater::class, 'canPostUpdate');
        $method->setAccessible(true);

        return $method->invoke($controller);
    }

    private function coreItems(): array
    {
        return array_values(array_filter(Updater::getUpdateItems(), static function (array $item): bool {
            return $item['id'] === Forja::CORE_PROJECT_ID;
        }));
    }

    private function setForjaPluginList($value): void
    {
        $property = new ReflectionProperty(Forja::class, 'pluginList');
        $property->setValue(null, $value);
    }
}
