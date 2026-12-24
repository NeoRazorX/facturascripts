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

namespace FacturaScripts\Core;

use Closure;
use Exception;
use FacturaScripts\Core\Contract\ErrorControllerInterface;
use FacturaScripts\Core\Error\DefaultError;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Mod\CalculatorModSpain;

/**
 * El corazón de FacturaScripts. Se encarga de gestionar las rutas y ejecutar los controladores.
 */
final class Kernel
{
    /** @var bool */
    private static $code_replaced = false;

    /** @var float|null */
    private static $mock_execution_time;

    /** @var array */
    private static $routes = [];

    /** @var Closure[] */
    private static $routesCallbacks = [];

    /** @var array */
    private static $timers = [];

    /**
     * Añade una ruta y el controlador que la atiende.
     *
     * @param string $route Ruta relativa, por ejemplo '/ListAsiento'. Si termina en *, actúa como comodín.
     * @param string $controller Clase del controlador, con namespace completo.
     * @param int $position Prioridad de la ruta: se comprueban primero las de posición menor.
     * @param string $customId Identificador propio: si ya existe una ruta con el mismo, la reemplaza.
     */
    public static function addRoute(string $route, string $controller, int $position = 0, string $customId = ''): void
    {
        // si el customId ya existe, eliminamos la ruta anterior
        if (!empty($customId)) {
            foreach (self::$routes as $key => $value) {
                if ($value['customId'] === $customId) {
                    unset(self::$routes[$key]);
                }
            }
        }

        // añadimos la nueva ruta
        self::$routes[$route] = [
            'controller' => $controller,
            'customId' => $customId,
            'position' => $position,
        ];
    }

    /**
     * Registra una función que añadirá rutas cuando se reconstruyan con rebuildRoutes().
     *
     * @param Closure $closure Función que recibe el array de rutas actuales.
     */
    public static function addRoutes(Closure $closure): void
    {
        self::$routesCallbacks[] = $closure;
    }

    /**
     * Elimina todas las rutas registradas.
     */
    public static function clearRoutes(): void
    {
        self::$routes = [];
    }

    /**
     * Indica si esta petición ha sustituido los archivos del núcleo o de un plugin.
     * En ese caso, el código del disco ya no coincide con las clases cargadas en memoria
     * y no se debe ejecutar nada más en la petición.
     */
    public static function codeReplaced(): bool
    {
        return self::$code_replaced;
    }

    /**
     * Devuelve los segundos transcurridos desde el arranque de FacturaScripts,
     * o el tiempo simulado si se ha establecido con setMockExecutionTime().
     *
     * @param int $decimals Número de decimales del resultado.
     *
     * @return float
     */
    public static function getExecutionTime(int $decimals = 5): float
    {
        if (self::$mock_execution_time !== null) {
            return round(self::$mock_execution_time, $decimals);
        }

        $start = self::$timers['kernel::init']['start'] ?? microtime(true);
        $diff = microtime(true) - $start;
        return round($diff, $decimals);
    }

    /**
     * Devuelve los segundos transcurridos del temporizador indicado, entre su inicio
     * y su parada, o hasta ahora si sigue en marcha. 0.0 si no existe.
     *
     * @param string $name Nombre del temporizador.
     *
     * @return float
     */
    public static function getTimer(string $name): float
    {
        if (!array_key_exists($name, self::$timers)) {
            return 0.0;
        }

        $start = self::$timers[$name]['start'];
        $stop = self::$timers[$name]['stop'] ?? microtime(true);
        return round($stop - $start, 5);
    }

    /**
     * Devuelve todos los temporizadores, con su inicio, parada y memoria usada.
     *
     * @return array
     */
    public static function getTimers(): array
    {
        return self::$timers;
    }

    /**
     * Inicializa FacturaScripts: define las constantes de compatibilidad con
     * versiones antiguas, establece el idioma, y carga los mods y workers.
     */
    public static function init(): void
    {
        self::startTimer('kernel::init');

        // cargamos algunas constantes para dar soporte a versiones antiguas
        $initial_codpais = Tools::config('initial_codpais', 'ESP');
        $constants = [
            'FS_CODPAIS' => ['property' => 'codpais', 'default' => $initial_codpais],
            'FS_CURRENCY_POS' => ['property' => 'currency_position', 'default' => 'right'],
            'FS_ITEM_LIMIT' => ['property' => 'item_limit', 'default' => 50],
            'FS_NF0' => ['property' => 'decimals', 'default' => 2],
            'FS_NF1' => ['property' => 'decimal_separator', 'default' => ','],
            'FS_NF2' => ['property' => 'thousands_separator', 'default' => ' '],
        ];
        foreach ($constants as $key => $value) {
            if (!defined($key)) {
                define($key, Tools::settings('default', $value['property'], $value['default']));
            }
        }

        // cargamos el idioma almacenado en la cookie o el predeterminado
        $lang = $_COOKIE['fsLang'] ?? Tools::config('lang', Tools::env('FS_LANG', 'es_ES'));
        Translator::setDefaultLang($lang);

        // cargamos los mods
        Calculator::addMod(new CalculatorModSpain());

        // workers
        WorkQueue::addWorker('AtributoWorker', 'Model.Atributo.Update');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.AlbaranCliente.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.AlbaranProveedor.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.Cliente.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.Contacto.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.FacturaCliente.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.FacturaProveedor.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.PedidoCliente.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.PedidoProveedor.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.PresupuestoCliente.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.PresupuestoProveedor.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.Producto.Delete');
        WorkQueue::addWorker('AttachedFileRelationWorker', 'Model.Proveedor.Delete');
        WorkQueue::addWorker('CuentaWorker', 'Model.Cuenta.Delete');
        WorkQueue::addWorker('CuentaWorker', 'Model.Cuenta.Update');
        WorkQueue::addWorker('CuentaWorker', 'Model.Subcuenta.Delete');
        WorkQueue::addWorker('CuentaWorker', 'Model.Subcuenta.Update');
        WorkQueue::addWorker('EjercicioWorker', 'Model.Ejercicio.AutoCreated');
        WorkQueue::addWorker('PartidaWorker', 'Model.Partida.Delete');
        WorkQueue::addWorker('PartidaWorker', 'Model.Partida.Save');
        WorkQueue::addWorker('PartidaWorker', 'Model.Subcuenta.Recalculate');
        WorkQueue::addWorker('PurchaseDocumentWorker', 'Model.AlbaranProveedor.Update');
        WorkQueue::addWorker('PurchaseDocumentWorker', 'Model.FacturaProveedor.Update');
        WorkQueue::addWorker('PurchaseDocumentWorker', 'Model.PedidoProveedor.Update');
        WorkQueue::addWorker('PurchaseDocumentWorker', 'Model.PresupuestoProveedor.Update');

        // avisamos al navegador cuando la respuesta no sustituye la página (descargas de ficheros)
        if (PHP_SAPI !== 'cli') {
            header_register_callback([self::class, 'signalNonPageResponse']);
        }

        self::stopTimer('kernel::init');
    }

    /**
     * Avisa al navegador de que la respuesta no va a sustituir la página actual (descarga de un
     * fichero, PDF, etc.) para que pueda quitar el aviso de procesando. PHP lo ejecuta justo antes
     * de enviar las cabeceras, así que cubre cualquier respuesta, la envíe el controlador mediante
     * Response o directamente con header().
     *
     * No hay que llamarlo directamente: lo registra init() con header_register_callback().
     * El navegador manda en la cookie fsSpinner el identificador de la espera activa, y aquí se
     * devuelve en la cookie fsSpinnerDone.
     */
    public static function signalNonPageResponse(): void
    {
        // solo si el navegador está esperando una respuesta
        $token = $_COOKIE['fsSpinner'] ?? '';
        if (!is_string($token) || 1 !== preg_match('/^[A-Za-z0-9]{1,64}$/', $token)) {
            return;
        }

        // solo las peticiones de navegación (envío de formularios): las peticiones en segundo
        // plano (ajax) no deben quitar el aviso. Sec-Fetch-Dest no llega en conexiones http sin
        // certificado, así que entonces se usa la cabecera Accept, que en las navegaciones
        // empieza por text/html.
        $dest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '';
        if ($dest !== '') {
            if ($dest !== 'document') {
                return;
            }
        } elseif (0 !== strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html')) {
            return;
        }

        // si la respuesta es una página, el navegador la mostrará y el aviso desaparece solo
        $isPage = true;
        foreach (headers_list() as $header) {
            $header = strtolower($header);
            if (0 === strpos($header, 'content-disposition:') && false !== strpos($header, 'attachment')) {
                $isPage = false;
            } elseif (0 === strpos($header, 'content-type:') && 0 !== strpos(trim(substr($header, 13)), 'text/html')) {
                $isPage = false;
            }
        }
        if ($isPage) {
            return;
        }

        setcookie('fsSpinnerDone', $token, [
            'expires' => time() + 60,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Intenta bloquear el proceso indicado para que no se ejecute más de una vez
     * a la vez, mediante un archivo de bloqueo en MyFiles. Los bloqueos de más
     * de 2 horas se descartan.
     *
     * @param string $processName Nombre del proceso a bloquear.
     *
     * @return bool True si se ha conseguido el bloqueo, false si ya estaba bloqueado.
     */
    public static function lock(string $processName): bool
    {
        $lockFile = Tools::folder('MyFiles', 'lock_' . md5($processName) . '.lock');
        if (file_exists($lockFile)) {
            // si tiene más de 2 horas, lo eliminamos
            if (filemtime($lockFile) < time() - 7200) {
                unlink($lockFile);
            } else {
                return false;
            }
        }

        return false !== file_put_contents($lockFile, $processName);
    }

    /**
     * Marca que esta petición ha sustituido archivos de código, para que index.php no
     * ejecute nada más tras enviar la respuesta (cola de trabajos, telemetría, logs...).
     */
    public static function markCodeReplaced(bool $replaced = true): void
    {
        self::$code_replaced = $replaced;
    }

    /**
     * Reconstruye todas las rutas: las predeterminadas, una por cada controlador
     * de Dinamic/Controller, y las registradas con addRoutes(). Después se pueden
     * guardar con saveRoutes().
     */
    public static function rebuildRoutes(): void
    {
        self::$routes = [];
        self::loadDefaultRoutes();

        // cargamos la página por defecto
        $homePage = Tools::settings('default', 'homepage', 'Root');

        // recorremos toda la lista de archivos de la carpeta Dinamic/Controller
        $dir = Tools::folder('Dinamic', 'Controller');
        foreach (Tools::folderScan($dir) as $file) {
            // si no es un archivo php, lo ignoramos
            if ('.php' !== substr($file, -4)) {
                continue;
            }

            // añadimos la ruta
            $route = substr($file, 0, -4);
            $controller = '\\FacturaScripts\\Dinamic\\Controller\\' . $route;
            self::addRoute('/' . $route, $controller);

            // si la ruta coincide con homepage, la añadimos como raíz
            if ($route === $homePage) {
                self::addRoute('/', $controller);
            }
        }

        // ejecutamos los callbacks para añadir rutas
        foreach (self::$routesCallbacks as $callback) {
            $callback(self::$routes);
        }

        // ordenamos colocando primero las que tienen una posición menor
        uasort(self::$routes, function ($a, $b) {
            return $a['position'] <=> $b['position'];
        });
    }

    /**
     * Ejecuta el controlador correspondiente a la url indicada. Si se produce una
     * excepción, la gestiona con el controlador de errores adecuado.
     *
     * @param string $url Url solicitada.
     */
    public static function run(string $url): void
    {
        Kernel::startTimer('kernel::run');

        $relativeUrl = self::getRelativeUrl($url);

        try {
            self::loadRoutes();
            self::runController($relativeUrl);
            self::finishRequest();
        } catch (Exception $exception) {
            error_clear_last();

            $handler = self::getErrorHandler($exception);
            $handler->run();
        }

        Kernel::stopTimer('kernel::run');
    }

    /**
     * Guarda las rutas en el archivo MyFiles/routes.json, de donde se cargarán
     * en las siguientes peticiones.
     *
     * @return bool
     */
    public static function saveRoutes(): bool
    {
        // si la carpeta MyFiles no existe, la creamos
        Tools::folderCheckOrCreate(Tools::folder('MyFiles'));

        $filePath = Tools::folder('MyFiles', 'routes.json');
        $content = json_encode(self::$routes, JSON_PRETTY_PRINT);
        return false !== file_put_contents($filePath, $content);
    }

    /**
     * Establece un tiempo de ejecución simulado para los tests.
     *
     * @param float|null $seconds Segundos simulados, null para volver al tiempo real.
     */
    public static function setMockExecutionTime(?float $seconds): void
    {
        self::$mock_execution_time = $seconds;
    }

    /**
     * Inicia un temporizador con el nombre indicado, anotando el momento y la
     * memoria en uso. Si ya existía, lo reinicia.
     *
     * @param string $name Nombre del temporizador.
     */
    public static function startTimer(string $name): void
    {
        self::$timers[$name] = [
            'start' => microtime(true),
            'start_mem' => memory_get_usage(),
        ];
    }

    /**
     * Detiene el temporizador indicado y devuelve los segundos transcurridos.
     * Si no existía, lo crea en ese momento.
     *
     * @param string $name Nombre del temporizador.
     *
     * @return float
     */
    public static function stopTimer(string $name): float
    {
        if (!array_key_exists($name, self::$timers)) {
            self::startTimer($name);
        }

        self::$timers[$name]['stop'] = microtime(true);
        self::$timers[$name]['stop_mem'] = memory_get_usage();

        return round(self::$timers[$name]['stop'] - self::$timers[$name]['start'], 5);
    }

    /**
     * Libera el bloqueo del proceso indicado, eliminando su archivo de bloqueo.
     *
     * @param string $processName Nombre del proceso a desbloquear.
     *
     * @return bool True si existía el bloqueo y se ha eliminado.
     */
    public static function unlock(string $processName): bool
    {
        $lockFile = Tools::folder('MyFiles', 'lock_' . md5($processName) . '.lock');
        return file_exists($lockFile) && @unlink($lockFile);
    }

    /**
     * Devuelve la versión de FacturaScripts.
     *
     * @return float
     */
    public static function version(): float
    {
        return 2026.91;
    }

    /**
     * Resuelve la clase del controlador: si no tiene namespace, lo busca en Dinamic,
     * y si la clase no existe, en Core.
     *
     * @param string $controller Clase del controlador, con o sin namespace.
     *
     * @return array La clase resuelta y el nombre del controlador.
     */
    private static function checkControllerClass(string $controller): array
    {
        $class = explode('\\', $controller);
        $name = end($class);

        // si la clase no tiene namespace, lo añadimos
        if (count($class) === 1) {
            $controller = '\\FacturaScripts\\Dinamic\\Controller\\' . $controller;
        }

        // si el controlador no existe, lo buscamos en la carpeta Core
        if (!class_exists($controller)) {
            $controller = '\\FacturaScripts\\Core\\Controller\\' . end($class);
        }

        return [$controller, $name];
    }

    /**
     * Envía la respuesta al cliente y cierra la conexión, para que el trabajo que
     * quede pendiente en el servidor no haga esperar al navegador. En modo cli no
     * hace nada.
     */
    private static function finishRequest(): void
    {
        // solo ejecutamos si estamos en un entorno web (no CLI)
        if (PHP_SAPI === 'cli') {
            return;
        }

        // si tenemos FastCGI, usamos fastcgi_finish_request()
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }

        // si no, cerramos la conexión manualmente
        // enviamos los headers para cerrar la conexión
        if (!headers_sent()) {
            header('Connection: close');
            header('Content-Length: ' . ob_get_length());
        }

        // enviamos el buffer de salida, si queda alguno abierto, y cerramos
        if (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }

    /**
     * Devuelve el controlador de errores adecuado para la excepción: el que indique
     * la propia excepción si es una KernelException, o DefaultError en su defecto,
     * dando prioridad a las versiones de Dinamic.
     *
     * @param Exception $exception Excepción a gestionar.
     *
     * @return ErrorControllerInterface
     */
    private static function getErrorHandler(Exception $exception): ErrorControllerInterface
    {
        if ($exception instanceof KernelException) {
            $dynClass = '\\FacturaScripts\\Dinamic\\Error\\' . $exception->handler;
            if (class_exists($dynClass)) {
                return new $dynClass($exception);
            }

            $mainClass = '\\FacturaScripts\\Core\\Error\\' . $exception->handler;
            return new $mainClass($exception);
        }

        $dynClass = '\\FacturaScripts\\Dinamic\\Error\\DefaultError';
        if (class_exists($dynClass)) {
            return new $dynClass($exception);
        }

        return new DefaultError($exception);
    }

    /**
     * Devuelve la url relativa, sin la ruta base de la instalación, saneada
     * para prevenir path traversal.
     *
     * @param string $url Url solicitada.
     *
     * @return string
     */
    private static function getRelativeUrl(string $url): string
    {
        // sanitizamos la URL de entrada para prevenir path traversal
        $url = filter_var($url, FILTER_SANITIZE_URL);
        if ($url === false) {
            throw new KernelException('InvalidUrl', 'Invalid URL provided');
        }

        // obtenemos la ruta base de la configuración
        $route = Tools::config('route');
        if ($route === null) {
            // no tenemos el config.php, por lo que debemos averiguar la ruta base
            $route = '';

            // partimos la url y añadimos cada parte hasta encontrar una carpeta interna como Core
            foreach (explode('/', $url) as $part) {
                if (in_array($part, ['Core', 'node_modules'], true)) {
                    break;
                }

                if ($part != '') {
                    $route .= '/' . $part;
                }
            }
        }

        // calculamos la url relativa (sin la ruta base)
        return substr($url, 0, strlen($route)) === $route ?
            substr($url, strlen($route)) :
            $url;
    }

    /**
     * Añade las rutas predeterminadas: raíz, api, cron, login, archivos estáticos, etc.
     * Para cada una usa el controlador de Dinamic si existe, o el de Core en su defecto.
     */
    private static function loadDefaultRoutes(): void
    {
        // añadimos las rutas por defecto
        $routes = [
            '/' => 'Root',
            '/AdminPlugins' => 'AdminPlugins',
            '/api' => 'ApiRoot',
            '/api/3/attachedfiles' => 'ApiAttachedFiles',
            '/api/3/attachedfiles/*' => 'ApiAttachedFiles',
            '/api/3/crearAlbaranCliente' => 'ApiCreateDocument',
            '/api/3/crearAlbaranProveedor' => 'ApiCreateDocument',
            '/api/3/crearFacturaCliente' => 'ApiCreateDocument',
            '/api/3/crearFacturaProveedor' => 'ApiCreateDocument',
            '/api/3/crearFacturaRectificativaCliente' => 'ApiCreateFacturaRectificativaCliente',
            '/api/3/crearPedidoCliente' => 'ApiCreateDocument',
            '/api/3/crearPedidoProveedor' => 'ApiCreateDocument',
            '/api/3/crearPresupuestoCliente' => 'ApiCreateDocument',
            '/api/3/crearPresupuestoProveedor' => 'ApiCreateDocument',
            '/api/3/editarAlbaranCliente/*' => 'ApiEditDocument',
            '/api/3/editarAlbaranProveedor/*' => 'ApiEditDocument',
            '/api/3/editarFacturaCliente/*' => 'ApiEditDocument',
            '/api/3/editarFacturaProveedor/*' => 'ApiEditDocument',
            '/api/3/editarPedidoCliente/*' => 'ApiEditDocument',
            '/api/3/editarPedidoProveedor/*' => 'ApiEditDocument',
            '/api/3/editarPresupuestoCliente/*' => 'ApiEditDocument',
            '/api/3/editarPresupuestoProveedor/*' => 'ApiEditDocument',
            '/api/3/exportarAlbaranCliente/*' => 'ApiExportDocument',
            '/api/3/exportarAlbaranProveedor/*' => 'ApiExportDocument',
            '/api/3/exportarFacturaCliente/*' => 'ApiExportDocument',
            '/api/3/exportarFacturaProveedor/*' => 'ApiExportDocument',
            '/api/3/exportarPedidoCliente/*' => 'ApiExportDocument',
            '/api/3/exportarPedidoProveedor/*' => 'ApiExportDocument',
            '/api/3/exportarPresupuestoCliente/*' => 'ApiExportDocument',
            '/api/3/exportarPresupuestoProveedor/*' => 'ApiExportDocument',
            '/api/3/pagarFacturaCliente/*' => 'ApiPagarFacturaCliente',
            '/api/3/pagarFacturaProveedor/*' => 'ApiPagarFacturaProveedor',
            '/api/3/plugins' => 'ApiPlugins',
            '/api/3/plugins/*' => 'ApiPlugins',
            '/api/3/productoimagenes' => 'ApiProductoImagen',
            '/api/3/productoimagenes/*' => 'ApiProductoImagen',
            '/api/3/uploadFiles' => 'ApiUploadFiles',
            '/api/*' => 'ApiRoot',
            '/Core/Assets/*' => 'Files',
            '/cron' => 'Cron',
            '/deploy' => 'Deploy',
            '/Dinamic/Assets/*' => 'Files',
            '/login' => 'Login',
            '/MyFiles/*' => 'Myfiles',
            '/node_modules/*' => 'Files',
            '/Plugins/*' => 'Files',
            '/Updater' => 'Updater',
        ];

        foreach ($routes as $route => $controller) {
            // si la ruta tiene *, la posición es 2, de lo contrario 1
            $position = substr($route, -1) === '*' ? 2 : 1;

            if (class_exists('\\FacturaScripts\\Dinamic\\Controller\\' . $controller)) {
                self::addRoute($route, '\\FacturaScripts\\Dinamic\\Controller\\' . $controller, $position);
                continue;
            }

            self::addRoute($route, '\\FacturaScripts\\Core\\Controller\\' . $controller, $position);
        }
    }

    /**
     * Carga todas las rutas: si no hay base de datos configurada, solo el instalador;
     * en caso contrario, las predeterminadas más las del archivo MyFiles/routes.json,
     * ordenadas por posición.
     */
    private static function loadRoutes(): void
    {
        if ('' === Tools::config('db_name', '')) {
            self::addRoute('/', '\\FacturaScripts\\Core\\Controller\\Installer', 1);
            self::addRoute('/Core/Assets/*', '\\FacturaScripts\\Core\\Controller\\Files', 2);
            self::addRoute('/node_modules/*', '\\FacturaScripts\\Core\\Controller\\Files', 2);
            return;
        }

        self::loadDefaultRoutes();

        // añadimos las rutas del archivo MyFiles/routes.json file
        $routesFile = Tools::folder('MyFiles', 'routes.json');
        if (false === file_exists($routesFile)) {
            return;
        }

        $routes = json_decode(file_get_contents($routesFile), true);
        if (false === is_array($routes)) {
            return;
        }

        foreach ($routes as $route => $params) {
            self::addRoute($route, $params['controller'], $params['position'] ?? 0, $params['customId'] ?? '');
        }

        // ordenamos colocando primero las que tienen una posición menor
        uasort(self::$routes, function ($a, $b) {
            return $a['position'] <=> $b['position'];
        });
    }

    /**
     * Comprueba si la url encaja con la ruta, ya sea por coincidencia exacta o
     * por comodín (rutas terminadas en *).
     *
     * @param string $url Url relativa a comprobar.
     * @param string $route Ruta registrada.
     *
     * @return bool
     */
    private static function matchesRoute(string $url, string $route): bool
    {
        // coincidencia exacta
        if ($url === $route) {
            return true;
        }

        // coincidencia con comodín
        if (str_ends_with($route, '*')) {
            return 0 === strncmp($url, $route, strlen($route) - 1);
        }

        return false;
    }

    /**
     * Busca la primera ruta que encaje con la url y ejecuta su controlador.
     * Si ninguna encaja, lanza una KernelException de página no encontrada.
     *
     * @param string $url Url relativa solicitada.
     */
    private static function runController(string $url): void
    {
        foreach (self::$routes as $route => $info) {
            if (self::matchesRoute($url, $route)) {
                [$controller, $name] = self::checkControllerClass($info['controller']);
                $app = new $controller($name, $url);
                $app->run();
                return;
            }
        }

        throw new KernelException('PageNotFound', $url);
    }
}
