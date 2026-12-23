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

namespace FacturaScripts\Core\Controller;

use DateTimeZone;
use Exception;
use FacturaScripts\Core\AppKey;
use FacturaScripts\Core\Contract\ControllerInterface;
use FacturaScripts\Core\Html;
use FacturaScripts\Core\Internal\PhpExtensions;
use FacturaScripts\Core\Kernel;
use FacturaScripts\Core\KernelException;
use FacturaScripts\Core\Plugins;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Base\DataBase\SqliteEngine;
use mysqli;
use PDO;

/**
 * Controlador del instalador que configura la aplicación en su primera puesta en marcha.
 */
class Installer implements ControllerInterface
{
    /** @var string */
    public $db_host;

    /** @var string */
    public $db_name;

    /** @var string */
    public $db_pass;

    /** @var int */
    public $db_port;

    /** @var string */
    public $db_type;

    /** @var string */
    public $db_user;

    /** @var bool */
    public $debug;

    /** @var string */
    public $initial_pass;

    /** @var string */
    public $initial_user;

    /** @var Request */
    protected $request;

    /** @var bool */
    protected $use_new_mysql = false;

    public function __construct(string $className, string $url = '')
    {
        $this->request = Request::createFromGlobals();

        $lang = $this->request->inputOrQuery('fs_lang', $this->getUserLanguage());
        Tools::lang()->setDefaultLang($lang);

        // si ya hay configuración de base de datos, lanzamos error de que ya está instalado
        if (Tools::config('db_name')) {
            throw new KernelException('AlreadyInstalled', Tools::trans('already-installed-p'));
        }

        Html::disablePlugins();
    }

    public function getPageData(): array
    {
        return [];
    }

    public function run(): void
    {
        $this->db_host = strtolower(trim($this->request->input('fs_db_host', Tools::env('FS_DB_HOST', 'localhost'))));
        $this->db_name = trim($this->request->input('fs_db_name', Tools::env('FS_DB_NAME', 'facturascripts')));
        $this->db_pass = $this->request->input('fs_db_pass', Tools::env('FS_DB_PASS', ''));
        $this->db_port = (int)$this->request->input('fs_db_port', Tools::env('FS_DB_PORT', 3306));
        $this->db_type = $this->request->input('fs_db_type', Tools::env('FS_DB_TYPE', 'mysql'));
        $this->db_user = trim($this->request->input('fs_db_user', Tools::env('FS_DB_USER', 'root')));
        $this->initial_user = trim($this->request->input('fs_initial_user', Tools::env('FS_INITIAL_USER', '')));
        $this->initial_pass = $this->request->input('fs_initial_pass', Tools::env('FS_INITIAL_PASS', ''));
        $this->debug = filter_var(
            $this->request->input('fs_debug', Tools::env('FS_DEBUG', 'false')),
            FILTER_VALIDATE_BOOLEAN
        );

        $installed = $this->searchErrors() &&
            $this->request->method() === 'POST' &&
            $this->createDataBase() &&
            $this->createFolders() &&
            $this->saveHtaccess() &&
            $this->saveInstall();

        if ($installed) {
            if (!empty($this->request->input('unattended', ''))) {
                echo 'OK';
                return;
            }

            echo Html::render('Installer/Redir.html.twig', [
                'initial_user' => empty($this->initial_user) ? 'admin' : $this->initial_user,
                'initial_pass' => empty($this->initial_pass) ? 'admin' : $this->initial_pass,
            ]);
            return;
        }

        if ('TRUE' === $this->request->query('phpinfo', '')) {
            /** @noinspection ForgottenDebugOutputInspection */
            phpinfo(INFO_GENERAL | INFO_MODULES);
            return;
        }

        echo Html::render('Installer/Install.html.twig', [
            'fsc' => $this,
            'license' => file_get_contents(FS_FOLDER . DIRECTORY_SEPARATOR . 'COPYING'),
            'timezones' => DateTimeZone::listIdentifiers(),
            'version' => Kernel::version()
        ]);
    }

    /**
     * Devuelve la línea define() de config.php para una constante booleana.
     */
    private function configLineBool(string $name, $value): string
    {
        $bool = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
        return "define('" . $name . "', " . ($bool ? 'true' : 'false') . ");\n";
    }

    /**
     * Devuelve la línea define() de config.php para una constante entera.
     */
    private function configLineInt(string $name, $value): string
    {
        return "define('" . $name . "', " . (int)$value . ");\n";
    }

    /**
     * Devuelve la línea define() de config.php para una constante de texto, escapando el valor.
     */
    private function configLineString(string $name, ?string $value): string
    {
        return "define('" . $name . "', '" . $this->escapeConfig($value ?? '') . "');\n";
    }

    private function createDataBase(): bool
    {
        if ('sqlite' === $this->db_type) {
            $this->db_name = $this->sqliteName($this->db_name);
        }

        $dbData = [
            'host' => $this->db_host,
            'port' => $this->db_port,
            'user' => $this->db_user,
            'pass' => $this->db_pass,
            'name' => $this->db_name,
            'socket' => $this->request->input('mysql_socket', ''),
            'pgsql-ssl' => $this->request->input('pgsql_ssl_mode', ''),
            'pgsql-endpoint' => $this->request->input('pgsql_endpoint', '')
        ];

        if ('postgresql' == $this->db_type && strtolower($dbData['name']) != $dbData['name']) {
            Tools::log()->warning('database-name-must-be-lowercase');
            return false;
        }

        switch ($this->db_type) {
            case 'mysql':
                return $this->testMysql($dbData);

            case 'postgresql':
                return $this->testPostgresql($dbData);

            case 'sqlite':
                return $this->testSqlite($dbData);
        }

        Tools::log()->critical('cant-connect-database');
        return false;
    }

    private function createFolders(): bool
    {
        // Check each needed folder to deploy
        foreach (['Plugins', 'Dinamic', 'MyFiles'] as $folder) {
            if (file_exists(FS_FOLDER . DIRECTORY_SEPARATOR . $folder)) {
                continue;
            }

            if (false === mkdir($folder, 0755, true)) {
                Tools::log()->critical('cant-create-folders', ['%folder%' => $folder]);
                return false;
            }
        }

        Plugins::deploy();
        return true;
    }

    private function getUri(): string
    {
        $uri = $this->request->getBasePath();
        return ('/' === substr($uri, -1)) ? substr($uri, 0, -1) : $uri;
    }

    private function getUserLanguage(): string
    {
        $dataLanguage = explode(';', filter_input(INPUT_SERVER, 'HTTP_ACCEPT_LANGUAGE') ?? '');
        $userLanguage = str_replace('-', '_', explode(',', $dataLanguage[0])[0]);
        return file_exists(FS_FOLDER . '/Core/Translation/' . $userLanguage . '.json') ? $userLanguage : 'en_EN';
    }

    private function saveHtaccess(): bool
    {
        // guardamos el archivo .htaccess
        $file = fopen(FS_FOLDER . '/.htaccess', 'wb');
        if (false === is_resource($file)) {
            Tools::log()->critical('cant-save-htaccess');
            return false;
        }

        $samplePath = Tools::folder('htaccess-sample');
        $contentFile = file_get_contents($samplePath);

        // reemplazamos la ruta de la instalación
        $route = $this->request->input('fs_route', $this->getUri());
        if (!empty($route)) {
            $contentFile = str_replace('RewriteBase /', 'RewriteBase ' . $route, $contentFile);
        }

        fwrite($file, $contentFile);
        fclose($file);
        return true;
    }

    /**
     * Escapa un valor para incrustarlo en config.php como literal entre comillas simples,
     * evitando que una comilla o barra invertida (p. ej. en una contraseña) rompa el fichero.
     */
    private function escapeConfig(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    private function saveInstall(): bool
    {
        $config = "<?php\n";
        $config .= $this->configLineInt('FS_COOKIES_EXPIRE', $this->request->input('fs_cookie_expire', 31536000));
        $config .= $this->configLineString('FS_ROUTE', $this->request->input('fs_route', $this->getUri()));
        $config .= $this->configLineString('FS_DB_TYPE', $this->db_type);
        $config .= $this->configLineString('FS_DB_HOST', $this->db_host);
        $config .= $this->configLineInt('FS_DB_PORT', $this->db_port);
        $config .= $this->configLineString('FS_DB_NAME', $this->db_name);
        $config .= $this->configLineString('FS_DB_USER', $this->db_user);
        $config .= $this->configLineString('FS_DB_PASS', $this->db_pass);
        $config .= $this->configLineBool('FS_DB_FOREIGN_KEYS', true);
        $config .= $this->configLineBool('FS_DB_TYPE_CHECK', true);

        // clave secreta de la instalación, para firmar los tokens
        $config .= $this->configLineString('FS_APP_KEY', Tools::env('FS_APP_KEY', AppKey::generate()));

        if ($this->use_new_mysql) {
            // for new databases, we use utf8mb4
            $config .= $this->configLineString('FS_MYSQL_CHARSET', 'utf8mb4');
            $config .= $this->configLineString('FS_MYSQL_COLLATE', 'utf8mb4_unicode_520_ci');
        } elseif ($this->db_type === 'mysql') {
            // for existing databases, we use utf8
            $config .= $this->configLineString('FS_MYSQL_CHARSET', 'utf8');
            $config .= $this->configLineString('FS_MYSQL_COLLATE', 'utf8_bin');
        }

        if ($this->db_type === 'mysql' && $this->request->input('mysql_socket', '') !== '') {
            $config .= "\nini_set('mysqli.default_socket', '" . $this->escapeConfig($this->request->input('mysql_socket', '')) . "');\n";
        } elseif ($this->db_type === 'postgresql') {
            $config .= $this->configLineString('FS_PGSQL_SSL', $this->request->input('pgsql_ssl_mode', ''));
            $config .= $this->configLineString('FS_PGSQL_ENDPOINT', $this->request->input('pgsql_endpoint', ''));
        }

        $fields = [
            'lang' => Tools::env('FS_LANG', 'es_ES'),
            'timezone' => 'Europe/Madrid',
            'hidden_plugins' => ''
        ];
        foreach ($fields as $field => $default) {
            $config .= $this->configLineString('FS_' . strtoupper($field), $this->request->input('fs_' . $field, $default));
        }

        $booleanFields = ['disable_add_plugins', 'disable_rm_plugins'];
        foreach ($booleanFields as $field) {
            $config .= $this->configLineBool('FS_' . strtoupper($field), $this->request->input('fs_' . $field, 'false'));
        }
        $config .= $this->configLineBool('FS_DEBUG', $this->debug);

        if ($this->request->input('fs_gtm', false)) {
            $config .= $this->configLineString('GOOGLE_TAG_MANAGER', 'GTM-53H8T9BL');
        }

        if (!empty($this->initial_user)) {
            $config .= $this->configLineString('FS_INITIAL_USER', $this->initial_user);
        }

        if (!empty($this->initial_pass)) {
            $config .= $this->configLineString('FS_INITIAL_PASS', $this->initial_pass);
        }

        // escribimos el fichero de una vez para no dejar un config.php incompleto si algo falla
        if (false === file_put_contents(FS_FOLDER . '/config.php', $config)) {
            Tools::log()->critical('cant-save-install');
            return false;
        }

        return true;
    }

    private function searchErrors(): bool
    {
        $errors = false;

        if ((float)'3,1' >= (float)'3.1') {
            Tools::log()->critical('wrong-decimal-separator');
            $errors = true;
        }

        foreach (PhpExtensions::missing() as $extension) {
            Tools::log()->critical('php-extension-not-found', ['%extension%' => $extension]);
            $errors = true;
        }

        if (function_exists('apache_get_modules') && false === in_array('mod_rewrite', apache_get_modules())) {
            Tools::log()->critical('apache-module-not-found', ['%module%' => 'mod_rewrite']);
            $errors = true;
        }

        if (false === is_writable(FS_FOLDER)) {
            Tools::log()->critical('folder-not-writable');
            $errors = true;
        }

        if (!empty($this->initial_user) && 1 !== preg_match("/^[A-Z0-9_@\+\.\-]{3,50}$/i", $this->initial_user)) {
            Tools::log()->warning('invalid-admin-username', ['%min%' => '3', '%max%' => '50']);
            $errors = true;
        }

        return $errors === false;
    }

    private function testMysql(array $dbData): bool
    {
        if (false === class_exists('mysqli')) {
            Tools::log()->critical('php-extension-not-found', ['%extension%' => 'mysqli']);
            return false;
        }

        if ($dbData['socket'] !== '') {
            ini_set('mysqli.default_socket', $dbData['socket']);
        }

        try {
            // Omit the DB name because it will be checked on a later stage
            $connection = @new mysqli($dbData['host'], $dbData['user'], $dbData['pass'], '', $dbData['port']);
            if ($connection->connect_error) {
                Tools::log()->critical('cant-connect-database');
                Tools::log()->critical($connection->connect_errno . ': ' . $connection->connect_error);
                return false;
            }
        } catch (Exception $e) {
            Tools::log()->critical('cant-connect-database');
            Tools::log()->critical($e->getMessage());
            return false;
        }

        // if mysql version is too old, we can't continue
        if ($connection->server_version < 50700) {
            Tools::log()->critical('mysql-version-too-old');
            return false;
        }

        // create the database if it doesn't exist
        $sqlCrearBD = 'CREATE DATABASE IF NOT EXISTS ' . $connection->escape_string($dbData['name']) . ';';
        try {
            if (!$connection->query($sqlCrearBD)) {
                Tools::log()->critical('cant-create-database');
                Tools::log()->critical($connection->errno . ': ' . $connection->error);
                return false;
            }
        } catch (Exception $e) {
            // desde PHP 8.1 mysqli lanza excepciones, p. ej. con un nombre de base de datos no válido
            Tools::log()->critical('cant-create-database');
            Tools::log()->critical($e->getMessage());
            return false;
        }

        // for mysql >= 8 or mariadb >= 10.2, we use utf8mb4
        $version = $connection->server_version;
        $this->use_new_mysql = $version >= 100200 || ($version >= 80000 && $version < 100000);

        // except if there is a previous installation, with te table co_cuentas
        $sql = 'SHOW TABLES FROM ' . $connection->escape_string($dbData['name']) . ';';
        $result = $connection->query($sql);
        if (false !== $result) {
            while ($row = $result->fetch_row()) {
                if ('co_cuentas' === $row[0]) {
                    $this->use_new_mysql = false;
                    break;
                }
            }
        }

        return true;
    }

    private function testPostgresql(array $dbData): bool
    {
        if (false === function_exists('pg_connect')) {
            Tools::log()->critical('php-extension-not-found', ['%extension%' => 'postgresql']);
            return false;
        }

        $connectionStr = 'host=' . $dbData['host'] . ' port=' . $dbData['port']
            . ' user=' . $dbData['user'] . ' password=' . $dbData['pass'];

        if ($dbData['pgsql-ssl'] !== '') {
            $connectionStr .= ' sslmode=' . $dbData['pgsql-ssl'];
        }

        if ($dbData['pgsql-endpoint'] !== '') {
            $connectionStr .= " options='endpoint=" . $dbData['pgsql-endpoint'] . "'";
        }

        // try to connect to the database
        $connection = @pg_connect($connectionStr . ' dbname=' . $dbData['name']);
        if ($connection !== false) {
            // if postgresql version is too old, we can't continue
            if ($this->versionPostgres($connection) < 10) {
                Tools::log()->critical('postgresql-version-too-old');
                return false;
            }

            return true;
        }

        // can't connect to the database, try to connect to the default database
        error_clear_last();
        $connection = @pg_connect($connectionStr . ' dbname=postgres');
        if ($connection !== false) {
            // if postgresql version is too old, we can't continue
            if ($this->versionPostgres($connection) < 10) {
                Tools::log()->critical('postgresql-version-too-old');
                return false;
            }

            // create the database
            $sqlCreateBD = 'CREATE DATABASE ' . pg_escape_string($connection, $dbData['name']) . ';';
            if (false !== @pg_query($connection, $sqlCreateBD)) {
                return true;
            }

            if (pg_last_error($connection) != false) {
                Tools::log()->critical(pg_last_error($connection));
                return false;
            }

            Tools::log()->critical('cant-create-database');
            return false;
        }

        // sin conexión no hay pg_last_error(), así que mostramos el aviso que ha generado pg_connect(),
        // que con html_errors activado ya viene escapado como HTML
        Tools::log()->critical('cant-connect-database');
        $error = error_get_last();
        if ($error !== null) {
            $message = html_entity_decode(strip_tags($error['message']), ENT_QUOTES);
            Tools::log()->critical(str_replace('pg_connect(): ', '', $message));
        }

        return false;
    }

    /**
     * Si no se indica una carpeta, la base de datos sqlite va a la suya propia y con un nombre que no se
     * pueda adivinar, porque es un fichero que el servidor web podría llegar a servir.
     */
    private function sqliteName(string $name): string
    {
        if ($name === ':memory:' || strpbrk($name, '/\\') !== false) {
            return $name;
        }

        $base = basename($name === '' ? 'facturascripts' : $name, '.sqlite');
        return 'MyFiles/Database/' . $base . '_' . Tools::randomString(20) . '.sqlite';
    }

    private function testSqlite(array $dbData): bool
    {
        if (false === class_exists('PDO') || false === in_array('sqlite', PDO::getAvailableDrivers(), false)) {
            Tools::log()->critical('php-extension-not-found', ['%extension%' => 'pdo_sqlite']);
            return false;
        }

        try {
            $database = SqliteEngine::getDatabasePath($dbData['name']);
        } catch (KernelException $e) {
            Tools::log()->critical($e->getMessage());
            return false;
        }

        // en memoria se perdería en cada petición, y en la raíz de MyFiles es donde llegan los ficheros subidos
        $directory = dirname($database);
        if ($database === ':memory:' || $directory === Tools::folder('MyFiles')) {
            Tools::log()->critical('cant-connect-database');
            Tools::log()->critical('Invalid SQLite database path.');
            return false;
        }

        if (false === is_dir($directory) && false === @mkdir($directory, 0755, true)) {
            Tools::log()->critical('cant-create-folder', ['%folderName%' => $directory]);
            return false;
        }

        try {
            $connection = new PDO('sqlite:' . $database);
            $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // abrir el fichero no comprueba nada: hay que leer y reservar la escritura
            $connection->query('SELECT COUNT(*) FROM sqlite_master;')->fetchAll();
            $connection->exec('BEGIN IMMEDIATE; ROLLBACK;');
            return true;
        } catch (Exception $e) {
            Tools::log()->critical('cant-connect-database');
            Tools::log()->critical($e->getMessage());
            return false;
        }
    }

    private function versionPostgres($connection): float
    {
        $version = pg_version($connection);
        $parts = explode(' ', $version['server']);
        return (float)$parts[0];
    }
}
