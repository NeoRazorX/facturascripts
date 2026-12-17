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

namespace FacturaScripts\Core\Internal;

use Exception;
use FacturaScripts\Core\Lib\AssetManager;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Translator;
use FacturaScripts\Dinamic\Model\Page;

final class PluginsDeploy
{
    /** @var array */
    private static $enabledPlugins = [];

    /** @var array */
    private static $fileList = [];

    /** @var array */
    private static $pages = [];

    public static function initControllers(): void
    {
        $files = Tools::folderScan(Tools::folder('Dinamic', 'Controller'), false);
        foreach ($files as $fileName) {
            if (substr($fileName, -4) !== '.php') {
                continue;
            }

            // excluimos Installer y los que comienzan por Api
            $controllerName = basename($fileName, '.php');
            if ($controllerName === 'Installer' || str_starts_with($controllerName, 'Api')) {
                continue;
            }

            // validamos el nombre del controlador para evitar el path traversal
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $controllerName)) {
                Tools::log()->warning('Invalid controller name: ' . $controllerName);
                continue;
            }

            $controllerNamespace = '\\FacturaScripts\\Dinamic\\Controller\\' . $controllerName;
            Tools::log()->debug('Loading controller: ' . $controllerName);

            if (!class_exists($controllerNamespace)) {
                // forzamos la carga del archivo porque en este punto el autoloader no lo encontrará
                require Tools::folder('Dinamic', 'Controller', $controllerName . '.php');
            }

            try {
                $controller = new $controllerNamespace($controllerName);
                self::loadPage($controller->getPageData());
            } catch (Exception $exc) {
                Tools::log()->critical('cant-load-controller', ['%controllerName%' => $controllerName]);
                Tools::log()->critical($exc->getMessage());
            }
        }

        self::removeOldPages();

        // comprobamos la página de inicio de la aplicación
        $saveSettings = false;

        $homePage = Tools::settings('default', 'homepage', '');
        if (!in_array($homePage, self::$pages)) {
            Tools::settingsSet('default', 'homepage', 'AdminPlugins');
            $saveSettings = true;
        }

        if ($saveSettings) {
            Tools::settingsSave();
        }
    }

    public static function run(array $enabledPlugins, bool $clean = true): void
    {
        self::$enabledPlugins = array_reverse($enabledPlugins);
        self::$fileList = [];

        $folders = ['Assets', 'Controller', 'Data', 'Error', 'Lib', 'Model', 'Table', 'View', 'Worker', 'XMLView'];
        foreach ($folders as $folder) {
            if ($clean) {
                Tools::folderDelete(Tools::folder('Dinamic', $folder));
            }

            Tools::folderCheckOrCreate(Tools::folder('Dinamic', $folder));

            // examinamos los plugins
            foreach (self::$enabledPlugins as $pluginName) {
                // enlazamos los archivos del plugin, si existe
                if (file_exists(Tools::folder('Plugins', $pluginName, $folder))) {
                    self::linkFiles($folder, 'Plugins', $pluginName);
                }
            }

            // examinamos el núcleo
            if (file_exists(Tools::folder('Core', $folder))) {
                self::linkFiles($folder);
            }
        }

        // cambiamos la versión de los assets para que los navegadores no usen los de su caché.
        // Al actualizar desde una versión anterior, el Updater antiguo despliega en la misma petición
        // y puede tener cargado en memoria el AssetManager antiguo, que no tiene este método
        if (method_exists(AssetManager::class, 'updateVersion')) {
            AssetManager::updateVersion();
        }

        // recargamos las traducciones
        Translator::deploy();
        Translator::reload();
    }

    private static function extensionSupport(string $namespace): bool
    {
        return $namespace === 'FacturaScripts\Dinamic\Controller';
    }

    private static function getClassType(string $fileName, string $folder, string $place, string $pluginName): string
    {
        $path = empty($pluginName) ?
            Tools::folder($place, $folder, $fileName) :
            Tools::folder($place, $pluginName, $folder, $fileName);

        if (!file_exists($path)) {
            throw new Exception('Unable to locate plugin class: ' . $fileName . ' on ' . $path);
        }

        if (!is_file($path)) {
            throw new Exception('Path is not a file: ' . $path);
        }

        if (!is_readable($path)) {
            throw new Exception('File is not readable: ' . $path);
        }

        $content = file_get_contents($path);

        // solo interesan los tokens anteriores a la primera clase, así que en lugar de tokenizar
        // el archivo completo probamos con el código que hay hasta cada aparición de la palabra class
        $pattern = '/(?<![a-zA-Z0-9_\x80-\xff$])class(?![a-zA-Z0-9_\x80-\xff\\\\])/i';
        preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as $num => $match) {
            // si las primeras apariciones estaban en comentarios o cadenas, tokenizamos el archivo completo
            $fullFile = $num >= 5;
            $code = $fullFile ? $content : substr($content, 0, $match[1] + 5);
            $isAbstract = false;

            foreach (token_get_all($code) as $token) {
                // Ignoramos los tokens que no son arrays (como ; o {)
                if (!is_array($token)) {
                    continue;
                }

                // Si encontramos la palabra clave abstract
                if ($token[0] === T_ABSTRACT) {
                    $isAbstract = true;
                }

                // Si encontramos la palabra clave class después de abstract (o sin abstract)
                if ($token[0] === T_CLASS) {
                    return $isAbstract ? 'abstract class' : 'class';
                }

                // Si encontramos otra palabra clave estructural, reseteamos la variable abstract
                if (in_array($token[0], [T_FUNCTION, T_INTERFACE, T_TRAIT])) {
                    $isAbstract = false;
                }
            }

            if ($fullFile) {
                break;
            }
        }

        return '';
    }

    private static function linkFile(string $fileName, string $folder, string $filePath): void
    {
        $path = Tools::folder('Dinamic', $folder, $fileName);

        if (!copy($filePath, $path)) {
            throw new Exception('Failed to copy file: ' . $filePath . ' to ' . $path);
        }

        self::$fileList[$folder][$fileName] = $fileName;
    }

    private static function linkFiles(string $folder, string $place = 'Core', string $pluginName = ''): void
    {
        $path = empty($pluginName) ?
            Tools::folder($place, $folder) :
            Tools::folder($place, $pluginName, $folder);

        foreach (Tools::folderScan($path, true) as $fileName) {
            if (isset(self::$fileList[$folder][$fileName])) {
                continue;
            }

            $fileInfo = pathinfo($fileName);
            $filePath = Tools::folder($path, $fileName);
            $extension = $fileInfo['extension'] ?? '';

            // dentro de Controller no se despliegan subcarpetas: sus archivos php (un solo nivel)
            // se aplanan en Dinamic/Controller solo si la carpeta corresponde a un plugin activado
            if ($folder === 'Controller' && is_dir($filePath)) {
                continue;
            } elseif ($folder === 'Controller' && strpos($fileName, DIRECTORY_SEPARATOR) !== false) {
                $parts = explode(DIRECTORY_SEPARATOR, $fileName);
                if (
                    count($parts) === 2 && $extension === 'php' && is_file($filePath) &&
                    in_array($parts[0], self::$enabledPlugins, true) &&
                    !isset(self::$fileList[$folder][$parts[1]])
                ) {
                    self::linkPHPFile($fileName, $folder, $place, $pluginName, $parts[1]);
                }
                continue;
            }

            if (is_dir($filePath)) {
                Tools::folderCheckOrCreate(Tools::folder('Dinamic', $folder, $fileName));
                continue;
            } elseif ($fileInfo['filename'] === '' || !is_file($filePath)) {
                continue;
            }

            switch ($extension) {
                case 'php':
                    self::linkPHPFile($fileName, $folder, $place, $pluginName);
                    break;

                case 'xml':
                    self::linkXMLFile($fileName, $folder, $filePath);
                    break;

                default:
                    self::linkFile($fileName, $folder, $filePath);
            }
        }
    }

    private static function linkPHPFile(string $fileName, string $folder, string $place, string $pluginName, string $newFileName = ''): void
    {
        // $newFileName permite desplegar el archivo con otra ruta, por ejemplo para
        // aplanar Controller/PluginX/Foo.php en Dinamic/Controller/Foo.php
        if ('' === $newFileName) {
            $newFileName = $fileName;
        }

        $auxNamespace = empty($pluginName) ? $place : 'Plugins\\' . $pluginName;
        $namespace = 'FacturaScripts\\' . $auxNamespace . '\\' . $folder;
        $newNamespace = "FacturaScripts\Dinamic\\" . $folder;

        $paths = explode(DIRECTORY_SEPARATOR, $fileName);
        for ($key = 0; $key < count($paths) - 1; ++$key) {
            $namespace .= '\\' . $paths[$key];
        }

        $newPaths = explode(DIRECTORY_SEPARATOR, $newFileName);
        for ($key = 0; $key < count($newPaths) - 1; ++$key) {
            $newNamespace .= '\\' . $newPaths[$key];
        }

        $classType = self::getClassType($fileName, $folder, $place, $pluginName);
        if (empty($classType)) {
            // No es un archivo de clase, lo ignoramos
            return;
        }

        $className = basename($fileName, '.php');
        $txt = '<?php namespace ' . $newNamespace . ";\n\n"
            . '/**' . "\n"
            . ' * Class created by Core/Internal/PluginsDeploy' . "\n"
            . ' * @author FacturaScripts <carlos@facturascripts.com>' . "\n"
            . ' */' . "\n"
            . $classType . ' ' . $className . ' extends \\' . $namespace . '\\' . $className;

        $txt .= self::extensionSupport($newNamespace) ? "\n{\n\tuse \FacturaScripts\Core\Template\ExtensionsTrait;\n}\n" : "\n{\n}\n";

        $destinationPath = Tools::folder('Dinamic', $folder, $newFileName);
        if (file_put_contents($destinationPath, $txt) === false) {
            throw new Exception('Unable to write file: ' . $destinationPath);
        }

        self::$fileList[$folder][$newFileName] = $newFileName;
    }

    private static function linkXMLFile(string $fileName, string $folder, string $originPath): void
    {
        // Buscamos las extensiones
        $extensions = [];
        foreach (self::$enabledPlugins as $pluginName) {
            $extensionPath = Tools::folder('Plugins', $pluginName, 'Extension', $folder, $fileName);
            if (file_exists($extensionPath)) {
                $extensions[] = $extensionPath;
            }
        }

        // Fusionamos los archivos XML
        $xml = simplexml_load_file($originPath);
        if (false === $xml) {
            $errors = libxml_get_errors();
            $errorMsg = !empty($errors) ? $errors[0]->message : 'Unknown error';
            throw new Exception('Unable to load XML file: ' . $originPath . ' - ' . $errorMsg);
        }

        foreach ($extensions as $extension) {
            $xmlExtension = simplexml_load_file($extension);
            if ($xmlExtension === false) {
                $errors = libxml_get_errors();
                $errorMsg = !empty($errors) ? $errors[0]->message : 'Unknown error';
                throw new Exception('Unable to load XML extension file: ' . $extension . ' - ' . $errorMsg);
            }

            self::mergeXMLDocs($xml, $xmlExtension);
        }

        $destinationPath = Tools::folder('Dinamic', $folder, $fileName);
        if ($xml->asXML($destinationPath) === false) {
            throw new Exception('Unable to write XML file: ' . $destinationPath);
        }

        self::$fileList[$folder][$fileName] = $fileName;
    }

    private static function loadPage(array $data): void
    {
        if (empty($data)) {
            return;
        }

        // añadimos a la lista de páginas
        self::$pages[] = $data['name'];

        // comprobamos si ya existe la página
        $page = new Page();
        if (false === $page->load($data['name'])) {
            $data['ordernum'] = 100;
            $page->loadFromData($data);
            $page->save();
            return;
        }

        // comprobamos si hay que actualizar la página
        $need = $page->menu !== $data['menu'] ||
            $page->submenu !== $data['submenu'] ||
            $page->title !== $data['title'] ||
            $page->icon !== $data['icon'] ||
            $page->showonmenu !== $data['showonmenu'];

        if ($need) {
            $page->loadFromData($data);
            $page->save();
        }
    }

    private static function mergeXMLDocs(&$source, $extension): void
    {
        foreach ($extension->children() as $extChild) {
            // necesitamos $num para saber qué número de elemento del dom sobreescribir
            $num = -1;

            $found = false;
            foreach ($source->children() as $child) {
                if ($child->getName() == $extChild->getName()) {
                    $num++;
                }

                if (!self::mergeXMLDocsCompare($child, $extChild)) {
                    continue;
                }

                // Elemento encontrado. ¿Sobrescribir o añadir hijos? Solo para padres, por ejemplo, group, etc.
                $found = true;
                $extDom = dom_import_simplexml($extChild);
                if ($extDom === false) {
                    throw new Exception('Failed to convert SimpleXML to DOM');
                }

                switch (mb_strtolower($extDom->getAttribute('overwrite'))) {
                    case 'true':
                        $sourceDom = dom_import_simplexml($source);
                        if ($sourceDom === false) {
                            throw new Exception('Failed to convert SimpleXML source to DOM');
                        }

                        $newElement = $sourceDom->ownerDocument->importNode($extDom, true);
                        $targetNode = $sourceDom->getElementsByTagName($newElement->nodeName)->item($num);
                        if ($targetNode === null) {
                            throw new Exception('Target node not found for replacement');
                        }

                        $sourceDom->replaceChild($newElement, $targetNode);
                        break;

                    default:
                        self::mergeXMLDocs($child, $extChild);
                }
                break;
            }

            // Elemento no encontrado. Añadir todo o reemplazar hijo, solo para hijos, por ejemplo, widget, etc.
            if (!$found) {
                $sourceDom = dom_import_simplexml($source);
                if ($sourceDom === false) {
                    throw new Exception('Failed to convert SimpleXML source to DOM');
                }

                $extDom = dom_import_simplexml($extChild);
                if ($extDom === false) {
                    throw new Exception('Failed to convert SimpleXML extension to DOM');
                }

                $newElement = $sourceDom->ownerDocument->importNode($extDom, true);

                switch (mb_strtolower($extDom->getAttribute('overwrite'))) {
                    case 'true':
                        // Solo podemos reemplazar nodos hijos directos, no todos los descendientes
                        if ($num >= 0 && $num < $sourceDom->childNodes->length) {
                            $targetNode = $sourceDom->childNodes->item($num);
                            if ($targetNode !== null && $targetNode->parentNode === $sourceDom) {
                                $sourceDom->replaceChild($newElement, $targetNode);
                            } else {
                                // Si no es un hijo directo, simplemente lo añadimos
                                $sourceDom->appendChild($newElement);
                            }
                        } else {
                            // Si el índice es inválido, añadimos el elemento
                            $sourceDom->appendChild($newElement);
                        }
                        break;

                    default:
                        $sourceDom->appendChild($newElement);
                        break;
                }
            }
        }
    }

    private static function mergeXMLDocsCompare($source, $extension): bool
    {
        if ($source->getName() != $extension->getName()) {
            return false;
        }

        foreach ($extension->attributes() as $extAttr => $extAttrValue) {
            // Usamos el nombre como identificador excepto con la fila, que se identifica por el tipo
            if ($extAttr != 'name' && $extension->getName() != 'row') {
                continue;
            } elseif ($extAttr != 'type' && $extension->getName() == 'row') {
                continue;
            }

            foreach ($source->attributes() as $attr => $attrValue) {
                if ($attr == $extAttr) {
                    return (string)$extAttrValue == (string)$attrValue;
                }
            }
        }

        return in_array($extension->getName(), ['columns', 'modals', 'rows']);
    }

    private static function removeOldPages(): void
    {
        // eliminamos las páginas que ya no existen
        foreach (Page::all() as $page) {
            if (false === in_array($page->name, self::$pages, true)) {
                $page->delete();
            }
        }
    }
}
