<?php
namespace FacturaScripts\Plugins\Facturalo\Controller;

use FacturaScripts\Core\Base\Controller;
use FacturaScripts\Core\Response;
use FacturaScripts\Plugins\Facturalo\Lib\Ayuda;

/**
 * Puente JSON del manual y del asistente de consultas (servicio central en Teleco).
 * POST /AyudaApi?accion=indice|seccion|buscar|preguntar con cuerpo JSON. Solo usuarios con sesion; el navegador nunca ve la firma
 * ni los errores de Teleco. Proteccion CSRF: cabecera propia X-Fz-Ayuda (un sitio ajeno no puede enviarla sin permiso CORS).
 */
class AyudaApi extends Controller
{
    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'admin';
        $data['title'] = 'Facturizate ayuda api';
        $data['icon'] = 'fa-solid fa-circle-question';
        $data['showonmenu'] = false;
        return $data;
    }

    public function privateCore(&$response, $user, $permissions)
    {
        $this->response = &$response;
        $this->user = $user;
        $this->setTemplate(false);
        $response->header('Cache-Control', 'no-store');
        $response->header('Referrer-Policy', 'no-referrer');

        $accion = (string)$this->request->query('accion', '');
        if ('POST' !== $this->request->method() || '1' !== (string)$this->request->header('X-Fz-Ayuda', '')
            || !in_array($accion, Ayuda::ACCIONES, true)) {
            $response->setHttpCode(Response::HTTP_BAD_REQUEST)->json(['error' => 'peticion']);
            return;
        }

        $in = json_decode((string)$this->request->getContent(), true);
        $cuerpo = Ayuda::cuerpo($accion, is_array($in) ? $in : []);
        if (null === $cuerpo) {
            $response->setHttpCode(Response::HTTP_UNPROCESSABLE_ENTITY)->json(['error' => 'datos']);
            return;
        }

        $res = Ayuda::llamar($accion, $cuerpo, (string)$user->nick, $user->admin ? 'admin' : 'usuario');
        if (null === $res || !in_array($res['status'], [200, 404, 429], true)) {   // 404: seccion inexistente o no visible para su rol
            $response->setHttpCode(Response::HTTP_SERVICE_UNAVAILABLE)->json(['error' => 'ayuda-no-disponible']);
            return;
        }
        $response->setHttpCode($res['status'])->json($res['data']);
    }
}
