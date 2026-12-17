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

namespace FacturaScripts\Core\Template;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Contract\ControllerInterface;
use FacturaScripts\Core\Internal\RateLimiter;
use FacturaScripts\Core\KernelException;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Session;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\ApiAccess;
use FacturaScripts\Dinamic\Model\ApiKey;

abstract class ApiController implements ControllerInterface
{
    const API_VERSION = 3;
    const INCIDENT_EXPIRATION_TIME = 600;
    const IP_LIST = 'api-ip-list';
    const LOG_CONTEXT_KEY = 'idapikey';
    const MAX_INCIDENT_COUNT = 5;
    const RATE_LIMIT_PREFIX = 'api-';
    const RATE_LIMIT_WINDOW = 60;

    /** @var ApiKey */
    protected $apiKey;

    /** @var DataBase */
    private $dataBase;

    /** @var Request */
    protected $request;

    /** @var Response */
    protected $response;

    /** @var string */
    protected $url;

    abstract protected function runResource(): void;

    public function __construct(string $className, string $url = '')
    {
        $this->request = Request::createFromGlobals();
        $this->response = new Response();
        $this->url = $url;

        Session::set('uri', $url);
    }

    public function getPageData(): array
    {
        return [];
    }

    public function run(): void
    {
        // si no hay constante api_key y la api está desactivada, no se puede acceder
        if (null === Tools::config('api_key') && false == Tools::settings('default', 'enable_api', false)) {
            throw new KernelException('DisabledApi', Tools::trans('api-disabled'));
        }

        if ($this->request->header('REQUEST_METHOD') == 'OPTIONS') {
            $allowHeaders = $this->request->header('HTTP_ACCESS_CONTROL_REQUEST_HEADERS', '');

            $this->response
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, PATCH, OPTIONS')
                ->header('Access-Control-Allow-Headers', $allowHeaders)
                ->header('Content-Type', 'application/json')
                ->send();
            return;
        }

        // comprobamos si la IP está bloqueada
        if ($this->clientHasManyIncidents()) {
            throw new KernelException('IpBannedOnApi', Tools::trans('ip-banned'));
        }

        // comprobamos el token
        $altToken = $this->request->header('Token', '');
        $token = $this->request->header('X-Auth-Token', $altToken);
        if (false === $this->validateApiToken($token)) {
            $this->saveIncident();
            throw new KernelException('InvalidApiToken', Tools::trans('auth-token-invalid'));
        }

        // identificamos la API key en el contexto de los mensajes del log de esta petición
        // (la clave de config.php no tiene registro)
        MiniLog::setContext(self::LOG_CONTEXT_KEY, $this->apiKey->id ? (string)$this->apiKey->id : 'config');

        // comprobamos el límite de peticiones por minuto
        $this->checkRateLimit();

        // actualizamos la última actividad de la API key (la clave de config.php no tiene registro)
        if ($this->apiKey->id) {
            $this->apiKey->updateActivity(Session::getClientIp(), $this->request->userAgent());
        }

        // comprobamos los permisos
        $resource = $this->getUriParam(2);
        if (false === $this->isAllowed($resource)) {
            $this->saveIncident();
            throw new KernelException('ForbiddenApiEndpoint', Tools::trans('forbidden'));
        }

        // comprobamos la versión de la api
        $version = $this->getUriParam(1);
        if (empty($version)) {
            throw new KernelException('MissingApiVersion', Tools::trans('api-version-not-found'));
        }
        // comparación estricta: 03, 3.0 o +3 no encajan con las rutas de los controladores
        // propios de cada recurso y acabarían en el controlador genérico
        if ($version !== (string)self::API_VERSION) {
            throw new KernelException('InvalidApiVersion', Tools::trans('api-version-invalid'));
        }

        $this->response
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, PATCH, OPTIONS')
            ->header('Content-Type', 'application/json');

        $this->runResource();

        $this->response->send();
    }

    protected function db(): DataBase
    {
        if (null === $this->dataBase) {
            $this->dataBase = new DataBase();
            $this->dataBase->connect();
        }

        return $this->dataBase;
    }

    /**
     * Lanza el error ApiRateLimitExceeded si la API key ha superado el máximo de peticiones
     * por minuto definido en la constante FS_API_RATE_LIMIT del config.php. Sin constante,
     * o con un valor menor que 1, no hay límite.
     *
     * El código de la excepción indica los segundos que faltan para poder volver a intentarlo.
     */
    private function checkRateLimit(): void
    {
        $limit = (int)Tools::config('api_rate_limit', 0);
        if ($limit < 1) {
            return;
        }

        $key = self::RATE_LIMIT_PREFIX . ($this->apiKey->id ? 'key-' . $this->apiKey->id : 'config');
        if (RateLimiter::attempt($key, $limit, self::RATE_LIMIT_WINDOW)) {
            return;
        }

        throw new KernelException(
            'ApiRateLimitExceeded',
            Tools::trans('api-rate-limit-exceeded'),
            RateLimiter::retryAfter($key, self::RATE_LIMIT_WINDOW)
        );
    }

    private function clientHasManyIncidents(): bool
    {
        // get ip count on the list
        $currentIp = Session::getClientIp();
        $ipCount = 0;
        foreach ($this->getIpList() as $item) {
            if ($item['ip'] === $currentIp) {
                $ipCount++;
            }
        }
        return $ipCount >= self::MAX_INCIDENT_COUNT;
    }

    private function getIpList(): array
    {
        $ipList = Cache::get(self::IP_LIST);
        if (false === is_array($ipList)) {
            return [];
        }

        // remove expired items
        $newList = [];
        foreach ($ipList as $item) {
            if (time() - $item['time'] < self::INCIDENT_EXPIRATION_TIME) {
                $newList[] = $item;
            }
        }
        return $newList;
    }

    protected function getUriParam(string $num): string
    {
        $params = explode('/', substr($this->url, 1));
        return $params[$num] ?? '';
    }

    private function isAllowed(string $resource): bool
    {
        if ($resource === '' || $this->apiKey->fullaccess) {
            return true;
        }

        $apiAccess = new ApiAccess();
        $where = [
            Where::eq('idapikey', $this->apiKey->id),
            Where::eq('resource', $resource)
        ];
        if ($apiAccess->loadWhere($where)) {
            switch ($this->request->method()) {
                case 'DELETE':
                    return $apiAccess->allowdelete;

                case 'GET':
                    return $apiAccess->allowget;

                case 'PATCH':
                case 'PUT':
                    return $apiAccess->allowput;

                case 'POST':
                    return $apiAccess->allowpost;
            }
        }

        return false;
    }

    private function saveIncident(): void
    {
        // add the current IP to the list
        $ipList = $this->getIpList();
        $ipList[] = [
            'ip' => Session::getClientIp(),
            'time' => time()
        ];

        // save the list in cache
        Cache::set(self::IP_LIST, $ipList);
    }

    private function validateApiToken(string $token): bool
    {
        $this->apiKey = new ApiKey();
        if (empty($token)) {
            return false;
        }

        $configKey = (string)Tools::config('api_key', '');
        if ($configKey !== '' && hash_equals($configKey, $token)) {
            $this->apiKey->apikey = $configKey;
            $this->apiKey->fullaccess = true;
            return true;
        }

        $where = [
            Where::eq('apikey', $token),
            Where::eq('enabled', true)
        ];
        return $this->apiKey->loadWhere($where);
    }
}
