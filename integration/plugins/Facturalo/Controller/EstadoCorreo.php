<?php
namespace FacturaScripts\Plugins\Facturalo\Controller;

use FacturaScripts\Core\Base\Controller;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\Facturalo\Lib\EstadoCorreo as Estado;

/** «Estado del correo»: semáforo de la configuración de correo, prueba SMTP real, correo de prueba y comprobación SPF/DKIM/DMARC. Solo administradores. */
class EstadoCorreo extends Controller
{
    /** @var array */
    public $resumen = [];
    /** @var array|null */
    public $resultado;
    /** @var array */
    public $dominio = [];

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'admin';
        $data['title'] = 'Estado del correo';
        $data['icon'] = 'fa-solid fa-envelope-circle-check';
        return $data;
    }

    public function privateCore(&$response, $user, $permissions)
    {
        parent::privateCore($response, $user, $permissions);
        if (false === $user->admin) {
            Tools::log()->warning('Solo los administradores pueden ver el estado del correo.');
            return;
        }
        $this->resumen = Estado::resumen();
        $action = (string)$this->request->input('action', '');
        if ('' === $action || false === $this->validateFormToken()) {
            return;
        }
        if ('conexion' === $action) {
            $this->resultado = Estado::probarConexion();
        } elseif ('prueba' === $action) {
            $this->resultado = Estado::enviarPrueba((string)$this->request->input('destino', $user->email));
        } elseif ('prueba-sistema' === $action) {
            $this->resultado = Estado::enviarPrueba((string)$this->request->input('destino', $user->email), true);
        } elseif ('dominio' === $action) {
            $remitente = (string)$this->resumen['remitente'];
            $this->dominio = Estado::comprobarDominio(substr(strrchr($remitente, '@') ?: '', 1));
        }
    }
}
