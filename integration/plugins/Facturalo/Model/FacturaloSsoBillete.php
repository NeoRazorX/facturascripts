<?php
namespace FacturaScripts\Plugins\Facturalo\Model;

use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;

/** Billetes SSO ya canjeados (un solo uso). */
class FacturaloSsoBillete extends ModelClass
{
    use ModelTrait;

    public $jti;
    public $expira;

    public static function primaryColumn(): string
    {
        return 'jti';
    }

    public static function tableName(): string
    {
        return 'facturalo_sso_billetes';
    }
}
