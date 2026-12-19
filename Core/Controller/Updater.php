<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2018-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Controller;

use FacturaScripts\Core\AppKey;
use FacturaScripts\Core\Base\Controller;
use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Http;
use FacturaScripts\Core\Internal\Forja;
use FacturaScripts\Core\Internal\PhpExtensions;
use FacturaScripts\Core\Internal\Plugin;
use FacturaScripts\Core\Kernel;
use FacturaScripts\Core\KernelException;
use FacturaScripts\Core\Maintenance;
use FacturaScripts\Core\Migrations;
use FacturaScripts\Core\Plugins;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Telemetry;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\User;
use ZipArchive;

/**
 * Controlador para actualizar el núcleo de FacturaScripts y los plugins instalados.
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
class Updater extends Controller
{
    const CORE_ZIP_FOLDER = 'facturascripts';
    const DEPLOY_PENDING_FILE = 'update_deploy_pending';

    /** Archivo de MyFiles con la versión del núcleo que completó el último post-update. */
    const DEPLOYED_VERSION_FILE = 'update_deployed_version';
    const UPDATE_CORE_URL = 'https://facturascripts.com/DownloadBuild';

    /** @var array */
    public $coreUpdateWarnings = [];

    /** @var bool */
    public $justRegistered = false;

    /** @var Plugin[] */
    public $obsoletePlugins = [];

    /** @var Telemetry */
    public $telemetryManager;

    /** @var array */
    public $updaterItems = [];

    public function __construct(string $className, string $uri = '')
    {
        // si no existe el archivo Empresa en Dinamic, o acabamos de actualizar el núcleo, reconstruimos
        // antes de nada, para que Dinamic tenga las clases de la nueva versión
        $pendingFile = Tools::folder('MyFiles', self::DEPLOY_PENDING_FILE);
        if (file_exists($pendingFile) || !file_exists(Tools::folder('Dinamic', 'Model', 'Empresa.php'))) {
            Plugins::deploy(true, false);
            if (file_exists($pendingFile)) {
                unlink($pendingFile);
            }
        }

        parent::__construct($className, $uri);
    }

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'admin';
        $data['title'] = 'updater';
        $data['icon'] = 'fa-solid fa-cloud-download-alt';
        return $data;
    }

    public static function getCoreVersion(): float
    {
        return Kernel::version();
    }

    /**
     * Devuelve los plugins instalados que están marcados como obsoletos en la forja.
     *
     * @return Plugin[]
     */
    public static function getObsoletePlugins(): array
    {
        return array_values(array_filter(Plugins::list(), static function (Plugin $plugin): bool {
            return $plugin->isObsolete();
        }));
    }

    public static function getUpdateItems(): array
    {
        $items = [];

        // comprobamos si se puede actualizar el core
        if (Forja::canUpdateCore()) {
            $item = self::getUpdateItemsCore();
            if (!empty($item)) {
                $items[] = $item;
            }
        }

        // comprobamos si se puede actualizar algún plugin
        foreach (Plugins::list() as $plugin) {
            $item = self::getUpdateItemsPlugin($plugin);
            if (!empty($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    public function hasErrorFiles(): bool
    {
        $files = glob(Tools::folder('MyFiles') . DIRECTORY_SEPARATOR . 'crash_*.json') ?: [];
        return !empty($files);
    }

    /**
     * @param Response $response
     * @param User $user
     * @param ControllerPermissions $permissions
     */
    public function privateCore(&$response, $user, $permissions)
    {
        // solo los administradores pueden usar esta página
        if (false === $user->admin) {
            throw new KernelException('AccessDenied', Tools::trans('access-denied'));
        }

        parent::privateCore($response, $user, $permissions);

        $this->telemetryManager = new Telemetry();

        $action = $this->request->get('action', '');

        // si falta la clave de la instalación en el config.php, la añadimos
        if (AppKey::isDerived()) {
            $this->saveAppKey($action);
        }

        // avisamos de las extensiones de PHP que faltan
        PhpExtensions::warnMissing();

        // sin la extensión zip no se pueden instalar las actualizaciones
        if (in_array($action, ['download', 'update']) && PhpExtensions::missing(['zip'])) {
            return;
        }

        // en las acciones que escriben en disco, comprobamos que las carpetas sean escribibles
        if (in_array($action, ['cancel', 'download', 'post-update', 'update'])) {
            $folders = $this->notWritableFolders();
            if ($folders) {
                Tools::log()->warning('folders-not-writable', [
                    '%folders%' => implode(', ', $folders)
                ]);
                return;
            }
        }

        $this->obsoletePlugins = self::getObsoletePlugins();
        $this->execAction($action);
    }

    /**
     * Remove downloaded file.
     */
    private function cancelAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $fileName = 'update-' . $this->request->get('item', '') . '.zip';
        if (file_exists(Tools::folder($fileName))) {
            unlink(Tools::folder($fileName));
            Tools::log()->notice('record-deleted-correctly');
        }

        Tools::log()->notice('reloading');
        $url = $this->getClassName() . '?action=post-update&multireqtoken=' . $this->multiRequestProtection->newToken();
        $this->redirect($url, 3);
    }

    /**
     * Indica si se puede ejecutar el post-update. Tras actualizar el núcleo, la redirección la
     * genera la versión anterior, que no envía el token del formulario: en ese caso la versión
     * desplegada no coincide con la actual y se permite. En cualquier otro, se exige el token.
     */
    private function canPostUpdate(): bool
    {
        if ($this->deployedVersion() !== (string)Kernel::version()) {
            return true;
        }

        // con el modo mantenimiento activo, index.php ya ha validado el token de mantenimiento
        if (Maintenance::isActive() && '' !== $this->request->get(Maintenance::URL_PARAM, '')) {
            return true;
        }

        return $this->validateFormToken();
    }

    private function deployedVersion(): string
    {
        $filePath = Tools::folder('MyFiles', self::DEPLOYED_VERSION_FILE);
        return file_exists($filePath) ? trim((string)file_get_contents($filePath)) : '';
    }

    private function deleteCrashFilesAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $files = glob(Tools::folder('MyFiles') . DIRECTORY_SEPARATOR . 'crash_*.json') ?: [];
        foreach ($files as $file) {
            unlink($file);
        }

        Tools::log()->notice('record-deleted-correctly');
    }

    private function sendCrashFilesAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $files = glob(Tools::folder('MyFiles') . DIRECTORY_SEPARATOR . 'crash_*.json') ?: [];
        foreach ($files as $file) {
            $info = json_decode(file_get_contents($file), true);
            if (empty($info['hash']) || !is_string($info['hash'])) {
                continue;
            }

            $response = Http::post($info['report_url'], [
                'error_code' => $info['code'],
                'error_message' => $info['message'],
                'error_file' => $info['file'],
                'error_line' => $info['line'],
                'error_hash' => $info['hash'],
                'error_url' => $info['url'],
                'error_core_version' => $info['core_version'],
                'error_plugin_list' => $info['plugin_list'],
                'error_php_version' => $info['php_version'],
                'error_os' => $info['os'],
            ]);

            if ($response->failed()) {
                Tools::log()->error('send-crash-file-error', ['%file%' => basename($file)]);
                return;
            }

            unlink($file);
        }

        Tools::log()->notice('crash-files-sent');
    }

    private function disableBetaUpdatesAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        Tools::settingsSet('default', 'enableupdatesbeta', false);
        Tools::settingsSave();

        Tools::log()->notice('record-updated-correctly');
    }

    /**
     * Desactiva un plugin obsoleto. Solo admite plugins marcados como obsoletos en la forja.
     */
    private function disableObsoletePluginAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $pluginName = $this->request->input('plugin', '');
        foreach ($this->obsoletePlugins as $plugin) {
            if ($plugin->name === $pluginName && $plugin->enabled) {
                Plugins::disable($plugin->name);
                Cache::clear();
                return;
            }
        }
    }

    /**
     * Download selected update.
     */
    private function downloadAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $idItem = $this->request->get('item', '');
        $this->updaterItems = self::getUpdateItems();
        foreach ($this->updaterItems as $key => $item) {
            if ($item['id'] != $idItem) {
                continue;
            }

            if (file_exists(Tools::folder($item['filename']))) {
                unlink(Tools::folder($item['filename']));
            }

            $url = $this->telemetryManager->signUrl($item['url']);
            $http = Http::get($url);
            if ($http->saveAs(Tools::folder($item['filename']))) {
                Tools::log()->notice('download-completed');
                $this->updaterItems[$key]['downloaded'] = true;
                if ($item['id'] != Forja::CORE_PROJECT_ID) {
                    $this->updaterItems[$key]['warnings'] = self::getUpdateWarnings($item['filename']);
                }
                break;
            }

            Tools::log()->error('download-error', [
                '%body%' => $http->body(),
                '%error%' => $http->errorMessage(),
                '%status%' => $http->status(),
            ]);
        }

        // ¿Hay que desactivar algo?
        $disable = $this->request->get('disable', '');
        foreach (explode(',', $disable) as $plugin) {
            Plugins::disable($plugin);
        }
    }

    protected function execAction(string $action): void
    {
        switch ($action) {
            case 'cancel':
                $this->cancelAction();
                return;

            case 'delete-crash-files':
                $this->deleteCrashFilesAction();
                return;

            case 'send-crash-files':
                $this->sendCrashFilesAction();
                return;

            case 'claim-install':
                $this->redirect($this->telemetryManager->claimUrl());
                return;

            case 'disable-beta':
                $this->disableBetaUpdatesAction();
                return;

            case 'disable-obsolete':
                $this->disableObsoletePluginAction();
                break;

            case 'download':
                $this->downloadAction();
                return;

            case 'post-update':
                $this->postUpdateAction();
                break;

            case 'register':
                if ($this->telemetryManager->install()) {
                    Tools::log()->notice('record-updated-correctly');
                    // marcamos que se acaba de registrar para que la vista abra el modal
                    // y el usuario pueda vincular la instalación con su contacto (el claim
                    // necesita la cookie del portal, por eso lo tiene que hacer el navegador)
                    $this->justRegistered = true;
                    break;
                }
                Tools::log()->error('record-save-error');
                break;

            case 'unlink':
                if ($this->telemetryManager->unlink()) {
                    $this->telemetryManager = new Telemetry();
                    Tools::log()->notice('unlink-install-ok');
                    break;
                }
                Tools::log()->error('unlink-install-ko');
                break;

            case 'update':
                $this->updateAction();
                return;
        }

        $this->updaterItems = self::getUpdateItems();
        $this->setCoreWarnings();
    }

    /**
     * Desactiva el modo mantenimiento que activó la acción update, si esta petición es su continuación.
     */
    private function finishMaintenance(): void
    {
        // si la petición trae el token y ha llegado hasta aquí, index.php ya lo ha validado
        if ('' !== $this->request->get(Maintenance::URL_PARAM, '')) {
            Maintenance::disable();
        }
    }

    private static function getUpdateItemsCore(): array
    {
        $fileName = 'update-' . Forja::CORE_PROJECT_ID . '.zip';
        foreach (Forja::getBuilds(Forja::CORE_PROJECT_ID) as $build) {
            if ($build['version'] <= self::getCoreVersion()) {
                continue;
            }

            // si la build requiere una versión de PHP más reciente, no la ofrecemos
            if (false === Forja::isPhpCompatible($build)) {
                continue;
            }

            $item = [
                'description' => Tools::trans('core-update', [
                    '%currentVersion%' => self::getCoreVersion(),
                    '%version%' => $build['version']
                ]),
                'downloaded' => file_exists(Tools::folder($fileName)),
                'filename' => $fileName,
                'id' => Forja::CORE_PROJECT_ID,
                'name' => 'CORE',
                'stable' => $build['stable'],
                'url' => self::UPDATE_CORE_URL . '/' . Forja::CORE_PROJECT_ID . '/' . $build['version'],
                'version' => $build['version'],
                'mincore' => 0,
                'maxcore' => 0,
                'warnings' => []
            ];

            if ($build['stable']) {
                return $item;
            }

            if ($build['beta'] && Tools::settings('default', 'enableupdatesbeta', false)) {
                return $item;
            }
        }

        return [];
    }

    private static function getUpdateItemsPlugin(Plugin $plugin): array
    {
        // los plugins obsoletos no se actualizan
        if ($plugin->isObsolete()) {
            return [];
        }

        $id = $plugin->forja('idplugin', 0);
        $fileName = 'update-' . $id . '.zip';
        $coreVersion = self::getCoreVersion();

        foreach (Forja::getBuilds($id) as $build) {
            if ($build['version'] <= $plugin->version) {
                continue;
            }

            // Verificar compatibilidad con el core actual
            if ($build['mincore'] > $coreVersion) {
                continue; // Requiere un core más reciente
            }
            if ($build['maxcore'] > 0 && $build['maxcore'] < $coreVersion) {
                continue; // Build demasiado antigua para el core actual
            }
            if (false === Forja::isPhpCompatible($build)) {
                continue; // Requiere una versión de PHP más reciente
            }

            $item = [
                'description' => Tools::trans('plugin-update', [
                    '%pluginName%' => $plugin->name,
                    '%currentVersion%' => $plugin->version,
                    '%version%' => $build['version']
                ]),
                'downloaded' => file_exists(Tools::folder($fileName)),
                'filename' => $fileName,
                'id' => $id,
                'name' => $plugin->name,
                'stable' => $build['stable'],
                'url' => self::UPDATE_CORE_URL . '/' . $id . '/' . $build['version'],
                'version' => $build['version'],
                'mincore' => $build['mincore'],
                'maxcore' => $build['maxcore'],
                'warnings' => self::getUpdateWarnings($fileName)
            ];

            if ($build['stable']) {
                return $item;
            }

            if ($build['beta'] && Tools::settings('default', 'enableupdatesbeta', false)) {
                return $item;
            }
        }

        return [];
    }

    /**
     * Devuelve los avisos de la actualización ya descargada de un plugin: si no es compatible
     * o requiere plugins o extensiones de PHP que no tenemos.
     */
    private static function getUpdateWarnings(string $fileName): array
    {
        $zipPath = Tools::folder($fileName);
        if (false === file_exists($zipPath)) {
            return [];
        }

        $plugin = Plugin::getFromZip($zipPath);
        if (null === $plugin) {
            return [];
        }

        $warnings = [];
        if (false === $plugin->compatible) {
            $warnings[] = $plugin->compatibilityDescription();
        }

        $enabledPlugins = Plugins::enabled();
        foreach ($plugin->require as $require) {
            if (false === in_array($require, $enabledPlugins)) {
                $warnings[] = Tools::trans('plugin-needed', ['%pluginName%' => $require]);
            }
        }

        foreach ($plugin->require_php as $require) {
            if (false === extension_loaded($require)) {
                $warnings[] = Tools::trans('php-extension-needed', ['%extension%' => $require]);
            }
        }

        return $warnings;
    }

    private function notWritableFolders(): array
    {
        $notWritable = [];

        // Solo verificamos las carpetas que FacturaScripts necesita actualizar
        $foldersToCheck = ['Core', 'Dinamic', 'MyFiles', 'Plugins', 'vendor', 'node_modules'];

        foreach ($foldersToCheck as $folderName) {
            $folderPath = Tools::folder($folderName);

            // Si no es un directorio, pasamos al siguiente
            if (!is_dir($folderPath)) {
                continue;
            }

            // Verificamos si la carpeta principal es escribible
            if (!is_writable($folderPath)) {
                $notWritable[] = $folderName;
                continue;
            }

            // Verificamos las subcarpetas
            foreach (Tools::folderScan($folderPath, true) as $subFolder) {
                $subFolderPath = Tools::folder($folderName, $subFolder);
                if (is_dir($subFolderPath) && !is_writable($subFolderPath)) {
                    $notWritable[] = $folderName . DIRECTORY_SEPARATOR . $subFolder;
                }
            }
        }

        return $notWritable;
    }

    private function postUpdateAction(): void
    {
        if (false === $this->canPostUpdate()) {
            return;
        }

        $plugName = $this->request->get('init', '');
        if ($plugName) {
            Plugins::deploy(true, true);
            $this->finishMaintenance();
            $this->saveDeployedVersion();
            return;
        }

        Migrations::run();
        Plugins::deploy(true, true);
        $this->finishMaintenance();
        $this->saveDeployedVersion();

        // informamos a la telemetría de la nueva versión del core y de la lista de plugins
        $this->telemetryManager->update(true);
    }

    /**
     * Añade FS_APP_KEY al config.php. Si no se puede escribir, avisa con la línea a añadir.
     */
    private function saveAppKey(string $action): void
    {
        // los formularios enviados vienen firmados con la clave derivada: esperamos a una visita normal
        if ('' !== $action) {
            return;
        }

        $key = defined('FS_APP_KEY') ? null : AppKey::saveToConfig();
        if (null !== $key) {
            // la usamos ya en esta petición, para que los formularios de la página sigan siendo válidos
            define('FS_APP_KEY', $key);
            return;
        }

        Tools::log()->warning('app-key-missing', [
            '%line%' => "define('FS_APP_KEY', '" . AppKey::generate() . "');"
        ]);
    }

    private function saveDeployedVersion(): void
    {
        file_put_contents(Tools::folder('MyFiles', self::DEPLOYED_VERSION_FILE), (string)Kernel::version());
    }

    private function setCoreWarnings(): void
    {
        // comprobamos si hay actualización del core
        $newCore = 0;
        foreach ($this->updaterItems as $item) {
            if ($item['id'] === Forja::CORE_PROJECT_ID) {
                $newCore = $item['version'];
                break;
            }
        }
        if (empty($newCore)) {
            return;
        }

        // comprobamos los plugins instalados
        foreach (Plugins::list() as $plugin) {
            // ¿El plugin está activo?
            if (false === $plugin->enabled) {
                continue;
            }

            // ¿Funcionará con el nuevo core?
            if ($this->willItWorkOnNewCore($plugin, $newCore)) {
                continue;
            }

            // ¿Hay actualización para el nuevo core? Los obsoletos no se actualizan
            if (false === $plugin->isObsolete() && $plugin->forja('maxcore', 0) >= $newCore) {
                $this->coreUpdateWarnings[$plugin->name] = Tools::trans('plugin-need-update', [
                    '%plugin%' => $plugin->name
                ]);
                continue;
            }

            $this->coreUpdateWarnings[$plugin->name] = Tools::trans('plugin-need-update-but', [
                '%plugin%' => $plugin->name
            ]);
        }
    }

    /**
     * Extract zip file and update all files.
     */
    private function updateAction(): void
    {
        if (false === $this->validateFormToken()) {
            return;
        }

        $idItem = $this->request->get('item', '');
        $fileName = 'update-' . $idItem . '.zip';

        // open the zip file
        $zip = new ZipArchive();
        $zipStatus = $zip->open(Tools::folder($fileName), ZipArchive::CHECKCONS);
        if ($zipStatus !== true) {
            Tools::log()->critical('ZIP ERROR: ' . $zipStatus);
            return;
        }

        // get the name of the plugin to init after update (if the plugin is enabled)
        $init = '';
        foreach (self::getUpdateItems() as $item) {
            if ($idItem == Forja::CORE_PROJECT_ID) {
                break;
            }

            if ($item['id'] == $idItem && Plugins::isEnabled($item['name'])) {
                $init = $item['name'];
                break;
            }
        }

        // activamos el modo mantenimiento hasta que termine el post-update, para que el resto
        // de peticiones, el cron y la cola de trabajos no ejecuten código a medio sustituir
        $maintenance = Maintenance::enable();
        $maintenanceToken = Maintenance::token();

        // extract core/plugin zip file
        $done = ($idItem == Forja::CORE_PROJECT_ID) ?
            $this->updateCore($zip, $fileName) :
            $this->updatePlugin($zip, $fileName);

        if (false === $done && $maintenance) {
            Maintenance::disable();
        }

        if ($done) {
            // a partir de aquí no ejecutamos nada más en esta petición: las clases cargadas en memoria
            // son de la versión anterior y se mezclarían con las nuevas del disco.
            // Dinamic se reconstruye al empezar la siguiente petición (post-update)
            Kernel::markCodeReplaced();
            if ($idItem == Forja::CORE_PROJECT_ID) {
                file_put_contents(Tools::folder('MyFiles', self::DEPLOY_PENDING_FILE), Tools::dateTime());
            }
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            Cache::clear();
            $this->telemetryManager->setNullLastUpdate();
            $this->setTemplate(false);
            $this->response->setContent('reloading...');

            // el post-update lleva el token para atravesar el modo mantenimiento
            $url = $this->getClassName() . '?action=post-update&init=' . $init
                . '&multireqtoken=' . $this->multiRequestProtection->newToken();
            if ($maintenanceToken) {
                $url .= '&' . Maintenance::URL_PARAM . '=' . $maintenanceToken;
            }
            $this->redirect($url, 3);
        }
    }

    private function updateCore(ZipArchive $zip, string $fileName): bool
    {
        // extract zip content
        if (false === $zip->extractTo(Tools::folder())) {
            Tools::log()->critical('ZIP EXTRACT ERROR: ' . $fileName);
            $zip->close();
            return false;
        }

        // remove zip file
        $zip->close();
        unlink(Tools::folder($fileName));

        // update folders
        foreach (['Core', 'node_modules', 'vendor'] as $folder) {
            $origin = Tools::folder(self::CORE_ZIP_FOLDER, $folder);
            $dest = Tools::folder($folder);
            if (false === file_exists($origin)) {
                Tools::log()->critical('COPY ERROR: ' . $origin);
                return false;
            }

            Tools::folderDelete($dest);
            if (false === Tools::folderCopy($origin, $dest)) {
                Tools::log()->critical('COPY ERROR2: ' . $origin);
                return false;
            }
        }

        // update files
        self::updateRootFiles(Tools::folder(self::CORE_ZIP_FOLDER), Tools::folder());

        // remove zip folder
        Tools::folderDelete(Tools::folder(self::CORE_ZIP_FOLDER));
        return true;
    }

    private function updatePlugin(ZipArchive $zip, string $fileName): bool
    {
        $zip->close();

        // use plugin manager to update
        $return = Plugins::add($fileName, 'plugin.zip', true);

        // remove zip file
        unlink(Tools::folder($fileName));
        return $return;
    }

    private static function updateRootFiles(string $originFolder, string $destFolder): void
    {
        foreach (['index.php', 'replace_index_to_restore.php'] as $name) {
            copy($originFolder . DIRECTORY_SEPARATOR . $name, $destFolder . DIRECTORY_SEPARATOR . $name);
        }

        // Opcache solo compara la fecha de modificación: si replace_index_to_restore.php tiene la misma
        // que index.php, al renombrarlo seguiría ejecutándose el index.php en caché
        $index = $destFolder . DIRECTORY_SEPARATOR . 'index.php';
        $restore = $destFolder . DIRECTORY_SEPARATOR . 'replace_index_to_restore.php';
        if (file_exists($index) && file_exists($restore)) {
            touch($restore, filemtime($index) - 60);
        }
    }

    private function willItWorkOnNewCore(Plugin $plugin, float $newCore): bool
    {
        // buscamos información del plugin en la forja
        foreach (Forja::getBuildsByName($plugin->name) as $build) {
            if ($build['version'] == $plugin->version) {
                // si soporta un core mayor o igual al que estamos actualizando, entonces funcionará
                return $build['maxcore'] >= $newCore;
            }
        }

        return false;
    }
}
