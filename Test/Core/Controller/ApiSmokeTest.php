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

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Http;
use FacturaScripts\Core\Internal\RateLimiter;
use FacturaScripts\Core\Kernel;
use FacturaScripts\Core\Model\ApiKey;
use FacturaScripts\Core\Model\LogMessage;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Template\ApiController;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Core\WorkQueue;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class ApiSmokeTest extends TestCase
{
    use LogErrorsTrait;

    public function testApiRateLimitRespondsThroughHttp(): void
    {
        $previousApiEnabled = Tools::settings('default', 'enable_api', false);
        $apiKey = new ApiKey();
        $pipes = [];
        $process = null;

        // el límite se define con una constante, así que usamos un router que la define antes del index.php
        $router = Tools::folder('MyFiles', 'api-rate-limit-router.php');
        $code = "<?php define('FS_API_RATE_LIMIT', 1); require " . var_export(FS_FOLDER . '/index.php', true) . ';';
        file_put_contents($router, $code);

        try {
            Tools::settingsSet('default', 'enable_api', true);
            Tools::settingsSave();
            Cache::deleteMulti(ApiController::IP_LIST);

            $apiKey->description = 'api-rate-limit-test';
            $apiKey->fullaccess = true;
            $this->assertTrue($apiKey->save(), 'can-not-create-api-key');

            $port = $this->getFreePort();
            $process = $this->startServer($port, $pipes, $router);
            $url = 'http://127.0.0.1:' . $port . '/api/3';

            // con 1 petición por minuto, la segunda petición debe ser rechazada
            $statuses = [];
            $limited = null;
            for ($attempt = 0; $attempt < 30; $attempt++) {
                $request = Http::get($url)
                    ->setToken($apiKey->apikey)
                    ->setTimeout(2)
                    ->setCurlOption(CURLOPT_CONNECTTIMEOUT_MS, 200);
                $status = $request->status();
                if ($status === 0) {
                    // el servidor todavía está arrancando
                    usleep(100000);
                    continue;
                }

                $statuses[] = $status;
                if ($status === 429) {
                    $limited = $request;
                    break;
                }
            }

            $diagnostic = implode(',', $statuses) . PHP_EOL . $this->getServerOutput($pipes);
            $this->assertNotNull($limited, 'rate-limit-not-applied: ' . $diagnostic);
            $this->assertSame(Response::HTTP_OK, $statuses[0], 'first-request-must-be-allowed: ' . $diagnostic);
            $this->assertSame([Response::HTTP_OK, 429], $statuses, 'second-request-must-be-blocked');
            $this->assertGreaterThanOrEqual(1, (int)$limited->header('Retry-After'));
            $this->assertLessThanOrEqual(ApiController::RATE_LIMIT_WINDOW, (int)$limited->header('Retry-After'));
            $this->assertStringStartsWith('application/json', $limited->header('Content-Type'));

            $data = json_decode($limited->body(), true);
            $this->assertIsArray($data, 'api-error-response-is-not-json');
            $this->assertSame('error', $data['status'] ?? null);
            $this->assertNotEmpty($data['message'] ?? '');
        } finally {
            $this->stopServer($process, $pipes);
            unlink($router);

            if ($apiKey->exists()) {
                RateLimiter::clear(ApiController::RATE_LIMIT_PREFIX . 'key-' . $apiKey->id);
                $apiKey->delete();
            }

            Tools::settingsSet('default', 'enable_api', $previousApiEnabled);
            Tools::settingsSave();
            Cache::deleteMulti(ApiController::IP_LIST);
        }
    }

    public function testApiRootAndAuthenticationRespondThroughHttp(): void
    {
        $previousApiEnabled = Tools::settings('default', 'enable_api', false);
        $apiKey = new ApiKey();
        $pipes = [];
        $process = null;

        try {
            Tools::settingsSet('default', 'enable_api', true);
            Tools::settingsSave();
            Cache::deleteMulti(ApiController::IP_LIST);

            $apiKey->description = 'api-smoke-test';
            $apiKey->fullaccess = true;
            $this->assertTrue($apiKey->save(), 'can-not-create-api-key');

            $port = $this->getFreePort();
            $process = $this->startServer($port, $pipes);
            $url = 'http://127.0.0.1:' . $port . '/api/3';

            $status = 0;
            $error = '';
            $request = null;
            for ($attempt = 0; $attempt < 30; $attempt++) {
                $request = Http::get($url)
                    ->setToken($apiKey->apikey)
                    ->setTimeout(2)
                    ->setCurlOption(CURLOPT_CONNECTTIMEOUT_MS, 200);
                $status = $request->status();
                $error = $request->errorMessage();
                if ($status !== 0) {
                    break;
                }

                usleep(100000);
            }

            $serverOutput = $this->getServerOutput($pipes);
            $responseBody = $status === 0 ? '' : $request->body();
            $diagnostic = trim($error . PHP_EOL . $responseBody . PHP_EOL . $serverOutput);
            $this->assertSame(Response::HTTP_OK, $status, $diagnostic);
            $this->assertStringStartsWith('application/json', $request->header('Content-Type'));

            $data = json_decode($responseBody, true);
            $this->assertIsArray($data, 'api-response-is-not-json');
            $this->assertArrayHasKey('resources', $data);
            $this->assertContains('divisas', $data['resources']);

            // los recursos con controlador propio se siguen anunciando
            $this->assertContains('attachedfiles', $data['resources']);
            $this->assertContains('productoimagenes', $data['resources']);

            // la versión debe ser exactamente 3: las variantes numéricas no encajan con las rutas
            // de los controladores propios y llegarían al controlador genérico
            foreach (['03', '3.0', '+3', '3e0', '3%20'] as $version) {
                foreach (['', '/productoimagenes', '/attachedfiles'] as $resource) {
                    $badUrl = 'http://127.0.0.1:' . $port . '/api/' . $version . $resource;
                    $badRequest = $this->getWithRetry($badUrl, $apiKey->apikey);
                    $this->assertSame(Response::HTTP_BAD_REQUEST, $badRequest->status(), $badUrl);
                }
            }

            // las claves con acceso completo también registran la última actividad, la IP y el user agent
            $this->assertTrue($apiKey->load($apiKey->id), 'can-not-reload-api-key');
            $this->assertNotEmpty($apiKey->lastactivity, 'api-key-lastactivity-not-saved');
            $this->assertSame('127.0.0.1', $apiKey->lastip, 'api-key-lastip-not-saved');
            $this->assertStringStartsWith('FacturaScripts ', $apiKey->lastuseragent, 'api-key-user-agent-not-saved');

            // los mensajes del canal api identifican la API key que hizo la petición
            $missingUri = '/api/3/divisas/' . Tools::randomString(8);
            $missingRequest = $this->getWithRetry('http://127.0.0.1:' . $port . $missingUri, $apiKey->apikey);
            $this->assertSame(Response::HTTP_NOT_FOUND, $missingRequest->status(), $missingRequest->body());
            $logWhere = [
                Where::eq('channel', 'api'),
                Where::eq('uri', $missingUri)
            ];
            // el log se guarda después de enviar la respuesta, así que puede tardar un instante.
            // En MySQL cerramos la lectura consistente para ver las filas que guarda el servidor
            $db = new DataBase();
            $logMessage = new LogMessage();
            for ($attempt = 0; $attempt < 30; $attempt++) {
                $db->commit();
                if ($logMessage->loadWhere($logWhere)) {
                    break;
                }

                usleep(100000);
            }
            $this->assertTrue($logMessage->exists(), 'api-error-not-logged');
            $this->assertSame((string)$apiKey->id, $logMessage->context()[ApiController::LOG_CONTEXT_KEY] ?? null);
            $this->assertTrue($logMessage->delete(), 'can-not-delete-log-message');

            $this->assertUnauthorized($url, 'invalid-' . $apiKey->apikey);
            $this->assertUnauthorized($url, null);
        } finally {
            $this->stopServer($process, $pipes);

            if ($apiKey->exists()) {
                $apiKey->delete();
            }

            Tools::settingsSet('default', 'enable_api', $previousApiEnabled);
            Tools::settingsSave();
            Cache::deleteMulti(ApiController::IP_LIST);
        }
    }

    public function testApiRootOnlyListsAllowedResources(): void
    {
        $previousApiEnabled = Tools::settings('default', 'enable_api', false);
        $apiKey = new ApiKey();
        $pipes = [];
        $process = null;

        try {
            Tools::settingsSet('default', 'enable_api', true);
            Tools::settingsSave();
            Cache::deleteMulti(ApiController::IP_LIST);

            $apiKey->description = 'api-root-access-test';
            $apiKey->fullaccess = false;
            $this->assertTrue($apiKey->save(), 'can-not-create-api-key');

            $port = $this->getFreePort();
            $process = $this->startServer($port, $pipes);
            $url = 'http://127.0.0.1:' . $port . '/api/3';

            // esperamos a que arranque el servidor
            for ($attempt = 0; $attempt < 30; $attempt++) {
                if ($this->getWithRetry($url, $apiKey->apikey)->status() !== 0) {
                    break;
                }

                usleep(100000);
            }

            // sin permisos, la lista está vacía
            $this->assertSame([], $this->getRootResources($url, $apiKey->apikey));

            // un registro sin ningún permiso activo no da acceso, y basta con uno para aparecer
            $permissions = [
                'almacenes' => [false, false, false, false],
                'divisas' => [true, false, false, false],
                'crearFacturaCliente' => [false, true, false, false],
                'pais' => [false, false, true, false],
                'series' => [false, false, false, true],
                'recurso-inexistente' => [true, true, true, true]
            ];
            foreach ($permissions as $resource => [$get, $post, $put, $delete]) {
                $this->assertTrue($apiKey->addAccess($resource), 'can-not-add-access');
                $access = $apiKey->getAccess($resource);
                $access->allowget = $get;
                $access->allowpost = $post;
                $access->allowput = $put;
                $access->allowdelete = $delete;
                $this->assertTrue($access->save(), 'can-not-save-access');
            }

            $expected = ['crearFacturaCliente', 'divisas', 'pais', 'series'];
            $this->assertSame($expected, $this->getRootResources($url, $apiKey->apikey));
        } finally {
            $this->stopServer($process, $pipes);

            if ($apiKey->exists()) {
                $apiKey->delete();
            }

            Tools::settingsSet('default', 'enable_api', $previousApiEnabled);
            Tools::settingsSave();
            Cache::deleteMulti(ApiController::IP_LIST);
        }
    }

    private function assertUnauthorized(string $url, ?string $token): void
    {
        $request = Http::get($url)->setTimeout(2);
        if ($token !== null) {
            $request->setToken($token);
        }

        $status = $request->status();
        $body = $status === 0 ? '' : $request->body();
        $diagnostic = trim($request->errorMessage() . PHP_EOL . $body);
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $status, $diagnostic);
        $this->assertStringStartsWith('application/json', $request->header('Content-Type'));

        $data = json_decode($body, true);
        $this->assertIsArray($data, 'api-error-response-is-not-json');
        $this->assertSame('error', $data['status'] ?? null);
        $this->assertNotEmpty($data['message'] ?? '');
    }

    private function getFreePort(): int
    {
        $errorCode = 0;
        $errorMessage = '';
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $this->assertIsResource($socket, $errorMessage);

        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int)substr($address, strrpos($address, ':') + 1);
    }

    private function getRootResources(string $url, string $token): array
    {
        $request = $this->getWithRetry($url, $token);
        $this->assertSame(Response::HTTP_OK, $request->status(), $request->errorMessage());

        $data = json_decode($request->body(), true);
        $this->assertIsArray($data['resources'] ?? null, 'api-response-without-resources');

        return $data['resources'];
    }

    private function getServerOutput(array $pipes): string
    {
        $output = '';
        foreach ([1, 2] as $index) {
            if (isset($pipes[$index]) && is_resource($pipes[$index])) {
                $output .= stream_get_contents($pipes[$index]);
            }
        }

        return $output;
    }

    /**
     * Hace una petición GET y la repite si el servidor de pruebas no llega a responder (estado 0),
     * algo que ocurre de forma esporádica en máquinas lentas como las de integración continua.
     */
    private function getWithRetry(string $url, string $token): Http
    {
        $request = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $request = Http::get($url)->setToken($token)->setTimeout(5);
            if ($request->status() !== 0) {
                break;
            }

            usleep(200000);
        }

        return $request;
    }

    private function startServer(int $port, array &$pipes, string $router = FS_FOLDER . '/index.php')
    {
        $command = [
            PHP_BINARY,
            '-S',
            '127.0.0.1:' . $port,
            '-t',
            FS_FOLDER,
            $router
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];

        $process = proc_open($command, $descriptors, $pipes, FS_FOLDER);
        $this->assertIsResource($process, 'can-not-start-api-server');

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return $process;
    }

    private function stopServer($process, array $pipes): void
    {
        if (is_resource($process)) {
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process);
            }
        }

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($process)) {
            proc_close($process);
        }

        // si el servidor estaba procesando la cola de trabajos, al matarlo no ha liberado el bloqueo
        // y el resto de tests no podría ejecutarla
        Kernel::unlock(WorkQueue::LOCK_NAME);
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
