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

use Closure;
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Contract\ControllerInterface;
use FacturaScripts\Core\DataSrc\Empresas;
use FacturaScripts\Core\Html;
use FacturaScripts\Core\Lib\MultiRequestProtection;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\Empresa;
use FacturaScripts\Dinamic\Model\User;

/**
 * Controlador de la pantalla de login. Es el unico controlador que se ejecuta sin sesion previa,
 * por lo que concentra todos los puntos de entrada anonimos: alta de sesion (login), validacion
 * del segundo factor (2FA), cierre de sesion (logout) y cambio de contrasena por emergencia
 * usando la contrasena de base de datos.
 *
 * Incluye la proteccion contra fuerza bruta basada en listas por IP y por usuario en cache,
 * con un umbral de MAX_INCIDENT_COUNT incidentes en una ventana de INCIDENT_EXPIRATION_TIME
 * segundos. Cada intento se reserva como incidente antes de verificar las credenciales, bajo un
 * bloqueo exclusivo, y se libera si son correctas: así las peticiones simultáneas no pueden
 * superar el umbral. El flujo de 2FA exige un nonce escrito por loginAction tras validar la contrasena,
 * para evitar que el endpoint de validacion del codigo se use como puerta trasera sin password.
 */
class Login implements ControllerInterface
{
    const INCIDENT_EXPIRATION_TIME = 600;
    const IP_LIST = 'login-ip-list';
    const MAX_INCIDENT_COUNT = 6;
    const TWO_FACTOR_PENDING_TTL = 300;
    const USER_LIST = 'login-user-list';

    // Hash bcrypt fijo para igualar tiempos cuando el usuario no existe.
    // Nunca podrá verificarse contra ninguna contraseña real.
    const DUMMY_PASSWORD_HASH = '$2y$12$ye/68ONwKIM9/446.2a5G.GFcYDXB0hxLxQr2YFl1BhQ1wjoHM6Fu';

    /** @var Empresa */
    public $empresa;

    /** @var string */
    private $template = 'Login/Login.html.twig';

    /** @var string */
    public $title = 'Login';

    /** @var string */
    public $two_factor_user;

    public function __construct(string $className, string $url = '')
    {
    }

    public function clearIncidents(): void
    {
        $this->withIncidentsLock(function () {
            Cache::delete(self::IP_LIST);
            Cache::delete(self::USER_LIST);
        });
    }

    public function getPageData(): array
    {
        return [];
    }

    /**
     * Libera un intento reservado con reserveAttempt() cuando las credenciales son correctas,
     * para que los accesos legítimos no cuenten como incidentes.
     */
    public function releaseAttempt(string $id): void
    {
        // los incidentes sin reserva no tienen identificador
        if ('' === $id) {
            return;
        }

        $this->withIncidentsLock(function () use ($id) {
            $filter = fn(array $item) => ($item['id'] ?? '') !== $id;
            Cache::set(self::IP_LIST, array_values(array_filter($this->getIpList(), $filter)));
            Cache::set(self::USER_LIST, array_values(array_filter($this->getUserList(), $filter)));
        });
    }

    /**
     * Comprueba el umbral de incidentes y registra el intento como incidente en una sola operación
     * bloqueada, antes de verificar las credenciales, para que los intentos en curso también cuenten.
     * Devuelve el identificador del intento, o null si la IP o el usuario están bloqueados.
     */
    public function reserveAttempt(string $ip, string $user = ''): ?string
    {
        return $this->withIncidentsLock(function () use ($ip, $user) {
            if ($this->userHasManyIncidents($ip, $user)) {
                return null;
            }

            $id = bin2hex(random_bytes(8));
            $this->addIncident($ip, $user, time(), $id);
            return $id;
        });
    }

    public function run(): void
    {
        $this->empresa = Empresas::default();

        // hasta completar el asistente (que guarda la página de inicio) la empresa tiene un nombre provisional
        $this->title = Tools::settings('default', 'homepage') ? $this->empresa->nombrecorto : 'FacturaScripts';

        $request = Request::createFromGlobals();
        $action = $request->inputOrQuery('action', '');
        if ('' === $action && $request->query('logout', '') === '1') {
            Tools::log()->notice('logout-ok');
        }

        switch ($action) {
            case 'change-password':
                $this->changePasswordAction($request);
                break;

            case 'login':
                $this->loginAction($request);
                break;

            case 'logout':
                $this->logoutAction($request);
                break;

            case 'two-factor-validation':
                $this->twoFactorValidationAction($request);
                break;
        }

        echo Html::render($this->template, [
            'controllerName' => 'Login',
            'debugBarRender' => false,
            'fsc' => $this,
            'template' => $this->template,
        ]);
    }

    public function saveIncident(string $ip, string $user = '', ?int $time = null): void
    {
        $this->withIncidentsLock(function () use ($ip, $user, $time) {
            $this->addIncident($ip, $user, $time ?? time());
        });
    }

    public function userHasManyIncidents(string $ip, string $username = ''): bool
    {
        // contamos los incidentes para la IP
        $ipCount = 0;
        foreach ($this->getIpList() as $item) {
            if ($item['ip'] === $ip) {
                $ipCount++;
            }
        }
        if ($ipCount >= self::MAX_INCIDENT_COUNT) {
            return true;
        }

        // contamos los incidentes para el usuario
        $userCount = 0;
        foreach ($this->getUserList() as $item) {
            if ($item['user'] === $username) {
                $userCount++;
            }
        }
        return $userCount >= self::MAX_INCIDENT_COUNT;
    }

    protected function changePasswordAction(Request $request): void
    {
        if (false === $this->validateFormToken($request)) {
            return;
        }

        // reservamos el intento antes de comprobar la contraseña de la base de datos
        $username = (string)$request->input('fsNewUserPasswd');
        $attempt = $this->reserveAttempt(Session::getClientIp(), $username);
        if (null === $attempt) {
            Tools::log()->warning('ip-banned');
            return;
        }

        // sin contraseña de base de datos ni clave de recuperación no hay secreto que comprobar
        $secret = $this->getRecoverySecret();
        if ('' === $secret) {
            $this->releaseAttempt($attempt);
            Tools::log()->warning('login-recovery-pass-needed');
            return;
        }

        // si la contraseña no es correcta, el intento reservado queda como incidente
        $dbPassword = (string)$request->input('fsDbPasswd');
        if (false === hash_equals($secret, $dbPassword)) {
            Tools::log()->warning('login-invalid-db-password');
            return;
        }

        $this->releaseAttempt($attempt);

        $password = $request->input('fsNewPasswd');
        $password2 = $request->input('fsNewPasswd2');
        if (empty($username) || empty($password) || empty($password2)) {
            Tools::log()->warning('login-empty-fields');
            return;
        }

        if ($password !== $password2) {
            Tools::log()->warning('different-passwords', ['%userNick%' => htmlspecialchars($username)]);
            return;
        }

        $user = new User();
        if (false === $user->load($username) || false === $user->enabled) {
            Tools::log()->warning('login-password-fail');
            $this->saveIncident(Session::getClientIp(), $username);
            return;
        }

        if (false === $user->setPassword($password)) {
            Tools::log()->warning('weak-password', ['%userNick%' => htmlspecialchars($username)]);
            return;
        }

        // desactivamos el 2FA si estaba activado
        if ($user->two_factor_enabled) {
            $user->disableTwoFactor();
        }

        if (false === $user->save()) {
            Tools::log()->warning('login-user-not-saved');
            $this->saveIncident(Session::getClientIp(), $username);
            return;
        }

        Tools::log()->notice('login-password-changed');
    }

    protected function validateFormToken(Request $request): bool
    {
        // los formularios de esta página se generan sin sesión, así que su token no lleva el nick,
        // aunque el navegador conserve la cookie fsNick de una sesión anterior
        return $this->checkFormToken($request, '');
    }

    private function addIncident(string $ip, string $user, int $time, string $id = ''): void
    {
        // anadimos la IP actual a la lista
        $ipList = $this->getIpList();
        $ipList[] = [
            'id' => $id,
            'ip' => $ip,
            'time' => $time
        ];

        // guardamos la lista en cache
        Cache::set(self::IP_LIST, $ipList);

        // si el usuario esta vacio (incidente solo por IP), no tocamos la lista de usuarios
        if (empty($user)) {
            return;
        }

        // anadimos el usuario actual a la lista
        $userList = $this->getUserList();
        $userList[] = [
            'id' => $id,
            'user' => $user,
            'time' => $time
        ];

        // guardamos la lista en cache
        Cache::set(self::USER_LIST, $userList);
    }

    private function checkFormToken(Request $request, string $seed): bool
    {
        $multiRequestProtection = new MultiRequestProtection();
        $multiRequestProtection->clearSeed();
        if ($seed) {
            $multiRequestProtection->addSeed($seed);
        }

        // comprobamos el token
        $token = $request->inputOrQuery('multireqtoken', '');
        if (empty($token) || false === $multiRequestProtection->validate($token)) {
            Tools::log()->warning('invalid-request');
            return false;
        }

        // comprobamos que el token no se haya usado antes
        if ($multiRequestProtection->tokenExist($token)) {
            // doble envío del formulario (doble clic, Intro y clic, reintento del navegador): si el
            // primer envío ya abrió la sesión, llevamos al usuario a su inicio en lugar de mostrar
            // "Petición duplicada" en la pantalla de acceso estando ya identificado
            if ($this->redirectIfLoggedIn($request)) {
                return false;
            }

            Tools::log()->warning('duplicated-request');
            return false;
        }

        return true;
    }

    /**
     * Si las cookies del navegador corresponden a una sesión válida, redirige a la página de inicio del usuario.
     */
    private function redirectIfLoggedIn(Request $request): bool
    {
        $cookieNick = $request->cookie('fsNick', '');
        $cookieLogkey = $request->cookie('fsLogkey', '');
        if (empty($cookieNick) || empty($cookieLogkey)) {
            return false;
        }

        $user = new User();
        if (false === $user->load($cookieNick) || false === $user->enabled || false === $user->verifyLogkey($cookieLogkey)) {
            return false;
        }

        header('Location: ' . $user->homepageUrl());
        return true;
    }

    protected function getIpList(): array
    {
        $ipList = Cache::get(self::IP_LIST);
        if (false === is_array($ipList)) {
            return [];
        }

        // descartamos los incidentes ya expirados
        $newList = [];
        foreach ($ipList as $item) {
            if (time() - $item['time'] < self::INCIDENT_EXPIRATION_TIME) {
                $newList[] = $item;
            }
        }
        return $newList;
    }

    /**
     * Devuelve el secreto que autoriza el cambio de contraseña desde el login: la contraseña
     * de la base de datos o, si está vacía, la clave de recuperación (FS_RECOVERY_PASS)
     * definida en config.php. Devuelve una cadena vacía si no hay ninguna de las dos.
     */
    protected function getRecoverySecret(): string
    {
        $dbPassword = (string)Tools::config('db_pass', '');
        return '' !== $dbPassword ? $dbPassword : (string)Tools::config('recovery_pass', '');
    }

    protected function getUserList(): array
    {
        $userList = Cache::get(self::USER_LIST);
        if (false === is_array($userList)) {
            return [];
        }

        // descartamos los incidentes ya expirados
        $newList = [];
        foreach ($userList as $item) {
            if (time() - $item['time'] < self::INCIDENT_EXPIRATION_TIME) {
                $newList[] = $item;
            }
        }
        return $newList;
    }

    protected function loginAction(Request $request): void
    {
        if (false === $this->validateFormToken($request)) {
            return;
        }

        $userName = $request->input('fsNick');
        $password = $request->input('fsPassword');
        if (empty($userName) || empty($password)) {
            Tools::log()->warning('login-error-empty-fields');
            return;
        }

        // reservamos el intento antes de verificar la contraseña;
        // si la IP o el usuario acumulan demasiados incidentes recientes, bloqueamos
        $attempt = $this->reserveAttempt(Session::getClientIp(), $userName);
        if (null === $attempt) {
            Tools::log()->warning('ip-banned');
            return;
        }

        // en los fallos, el intento reservado queda como incidente
        $user = new User();
        if (false === $user->load($userName)) {
            // ejecutamos un password_verify falso para igualar tiempos
            // y evitar enumeración de usuarios por timing
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            Tools::log()->warning('login-password-fail');
            return;
        }

        if (false === $user->enabled || false === $user->verifyPassword($password)) {
            Tools::log()->warning('login-password-fail');
            return;
        }

        $this->releaseAttempt($attempt);

        if ($user->two_factor_enabled) {
            Cache::set($this->twoFactorPendingKey(Session::getClientIp(), $user->nick), time());
            $this->two_factor_user = $user->nick;
            $this->template = 'Login/TwoFactor.html.twig';
            return;
        }

        $this->updateUserAndRedirect($user, Session::getClientIp(), $request);
    }

    protected function twoFactorPendingKey(string $ip, string $userName): string
    {
        return 'login-2fa-pending-' . sha1($ip . '|' . $userName);
    }

    protected function twoFactorValidationAction(Request $request): void
    {
        if (false === $this->validateFormToken($request)) {
            return;
        }

        $userName = (string)$request->input('fsNick');
        $ip = Session::getClientIp();

        // rate-limit antes de hacer cualquier trabajo: reservamos el intento
        $attempt = $this->reserveAttempt($ip, $userName);
        if (null === $attempt) {
            Tools::log()->warning('ip-banned');
            return;
        }

        // exigimos que loginAction se haya completado con éxito recientemente;
        // en los fallos, el intento reservado queda como incidente
        $pendingKey = $this->twoFactorPendingKey($ip, $userName);
        $pendingAt = Cache::get($pendingKey);
        if (!is_int($pendingAt) || time() - $pendingAt > self::TWO_FACTOR_PENDING_TTL) {
            Tools::log()->warning('login-password-fail');
            return;
        }

        $user = new User();
        if (
            !$user->load($userName) || false === $user->enabled
            || !$user->verifyTwoFactorCode($request->input('fsTwoFactorCode'))
        ) {
            Tools::log()->warning('two-factor-code-invalid');
            return;
        }

        // consumimos el nonce: un único intento exitoso por password-step
        Cache::delete($pendingKey);
        $this->releaseAttempt($attempt);

        $this->updateUserAndRedirect($user, $ip, $request);
    }

    protected function updateUserAndRedirect(User $user, string $ip, Request $request): void
    {
        // actualizamos los datos del usuario y abrimos sesion
        Session::set('user', $user);
        $browser = $request->userAgent();
        $user->newLogkey($ip, $browser);
        if (false === $user->save()) {
            Tools::log()->warning('login-user-not-saved');
            return;
        }

        // guardamos las cookies de sesion
        $this->saveCookies($user, $request);

        // redirigimos a la pagina de inicio del usuario; homepageUrl() devuelve un nombre de controlador seguro
        header('Location: ' . $user->homepageUrl());
    }

    protected function logoutAction(Request $request): void
    {
        // el enlace de cerrar sesión se genera en páginas con sesión, cuyo token lleva el nick
        if (false === $this->checkFormToken($request, $request->cookie('fsNick', ''))) {
            return;
        }

        // invalidamos la logkey en el servidor para que la cookie robada no siga siendo válida
        $cookieNick = $request->cookie('fsNick', '');
        $cookieLogkey = $request->cookie('fsLogkey', '');
        if ($cookieNick && $cookieLogkey) {
            $user = new User();
            if ($user->load($cookieNick) && $user->verifyLogkey($cookieLogkey)) {
                $user->newLogkey(Session::getClientIp(), $request->userAgent());
                $user->save();
            }
        }

        // limpiamos la sesión del lado servidor
        Session::set('user', null);

        // borramos las cookies con los mismos atributos que en saveCookies para que el navegador acepte el borrado
        $path = Tools::config('route', '/');
        $secure = $request->isSecure();
        $options = [
            'expires' => time() - 3600,
            'path' => $path,
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        setcookie('fsNick', '', $options);
        setcookie('fsLogkey', '', $options);
        setcookie('fsLang', '', $options);

        // regeneramos la semilla del token anti-CSRF
        $multiRequestProtection = new MultiRequestProtection();
        $multiRequestProtection->clearSeed();

        // redirigimos a la pantalla de acceso sin el token en la URL: así, al recargar la página
        // o al volver a ella con el navegador, no se reenvía un token ya usado ("Petición duplicada")
        header('Location: ' . rtrim($path, '/') . '/login?logout=1');
    }

    protected function saveCookies(User $user, Request $request): void
    {
        $options = [
            'expires' => time() + (int)Tools::config('cookies_expire', 31536000),
            'path' => Tools::config('route', '/'),
            'domain' => '',
            'secure' => $request->isSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        setcookie('fsNick', $user->nick, $options);
        setcookie('fsLogkey', $user->logkey, $options);
        setcookie('fsLang', $user->langcode, $options);
    }

    /**
     * Ejecuta $callback con un bloqueo exclusivo sobre las listas de incidentes, para que la lectura,
     * la comprobación y la escritura de las peticiones simultáneas no se mezclen.
     *
     * @return mixed
     */
    private function withIncidentsLock(Closure $callback)
    {
        $folder = Tools::folder('MyFiles', 'Tmp');
        Tools::folderCheckOrCreate($folder);

        // creamos el fichero de bloqueo con permisos de escritura para otros procesos (CLI, etc.)
        $lockFile = $folder . DIRECTORY_SEPARATOR . 'login-incidents.lock';
        $exists = file_exists($lockFile);
        $handle = fopen($lockFile, 'c');
        if (false === $handle) {
            return $callback();
        }
        if (false === $exists) {
            chmod($lockFile, 0666);
        }

        flock($handle, LOCK_EX);
        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
