<?php
namespace FacturaScripts\Plugins\Facturalo\Controller;

use FacturaScripts\Core\Contract\ControllerInterface;
use FacturaScripts\Core\Html;
use FacturaScripts\Core\Request;
use FacturaScripts\Plugins\Facturalo\Lib\CuentaAcceso;

/**
 * Confirmación del correo nuevo (enlace enviado a ese correo). Pública: el token es el secreto.
 * GET solo muestra el botón (un antivirus que abre el enlace no confirma nada); el cambio se hace por POST.
 */
class ConfirmarCorreo implements ControllerInterface
{
    /** @var string confirm|ok|invalido|ocupado|rechazado|reintentar */
    public $step = 'invalido';

    /** @var string */
    public $token = '';

    public function __construct(string $className, string $url = '')
    {
    }

    public function getPageData(): array
    {
        return [];
    }

    public function run(): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $request = Request::createFromGlobals();
        $this->token = (string)$request->inputOrQuery('t', '');
        if ('POST' === ($_SERVER['REQUEST_METHOD'] ?? '')) {
            $this->step = CuentaAcceso::confirmarCorreo($this->token);
        } elseif (null !== CuentaAcceso::buscar($this->token)) {
            $this->step = 'confirm';
        }
        echo Html::render('ConfirmarCorreo.html.twig', [
            'controllerName' => 'ConfirmarCorreo',
            'debugBarRender' => false,
            'fsc' => $this,
        ]);
    }
}
