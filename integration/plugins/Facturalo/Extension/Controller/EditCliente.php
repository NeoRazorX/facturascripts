<?php
namespace FacturaScripts\Plugins\Facturalo\Extension\Controller;

use Closure;
use FacturaScripts\Core\Where;

/**
 * Pestaña «Persona de contacto» justo tras los datos del cliente (antes de Términos comerciales no cabe una lista dentro del formulario principal).
 * Reutiliza el modelo Contacto del nucleo (tabla contactos, ligada a codcliente): sin tablas nuevas y sin tocar el envio de facturas.
 */
class EditCliente
{
    public function createViews(): Closure
    {
        return function () {
            $this->addEditListView('EditPersonaContacto', 'Contacto', 'contact-person', 'fa-solid fa-user-tie');
            // colocarla la segunda, detras de la ficha principal
            $v = $this->views;
            $nueva = ['EditPersonaContacto' => $v['EditPersonaContacto']];
            unset($v['EditPersonaContacto']);
            $this->views = array_slice($v, 0, 1, true) + $nueva + array_slice($v, 1, null, true);
        };
    }

    public function loadData(): Closure
    {
        return function ($viewName, $view) {
            if ('EditPersonaContacto' === $viewName) {
                $view->loadData('', [Where::eq('codcliente', $this->mainTabModelValue('codcliente'))], ['idcontacto' => 'ASC']);
            }
        };
    }
}
