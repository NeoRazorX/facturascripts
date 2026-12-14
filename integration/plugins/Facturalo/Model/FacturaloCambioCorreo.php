<?php
namespace FacturaScripts\Plugins\Facturalo\Model;

use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;

/** Cambio de correo pendiente de confirmar desde el correo NUEVO (solo el hash del token). */
class FacturaloCambioCorreo extends ModelClass
{
    use ModelTrait;

    public $tokenhash;
    public $nick;
    public $nuevo;
    public $expira;

    public static function primaryColumn(): string
    {
        return 'tokenhash';
    }

    public static function tableName(): string
    {
        return 'facturalo_cambio_correo';
    }
}
