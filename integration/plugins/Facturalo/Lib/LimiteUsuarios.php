<?php
namespace FacturaScripts\Plugins\Facturalo\Lib;

use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\User;

/** Reglas de usuarios del tenant: email único y límite user_limit del plan (0 o vacío = sin límite). */
final class LimiteUsuarios
{
    // shortcut: enlace genérico a la web; apuntar a la página del usuario adicional cuando exista
    public const URL_PLAN = 'https://facturizate.com';

    public static function limite(): int
    {
        return max(0, (int)Tools::config('user_limit', 0));
    }

    public static function alcanzado(): bool
    {
        $limite = self::limite();
        return $limite > 0 && (new User())->count() >= $limite;
    }

    /** ¿Otro usuario (distinto nick) ya usa ese email? Sin distinguir mayúsculas. */
    public static function emailRepetido(string $nick, string $email): bool
    {
        $email = mb_strtolower(trim($email));
        if ('' === $email) {
            return false;
        }
        foreach (User::all([Where::eq('email', $email)], [], 0, 5) as $otro) {
            if ($otro->nick !== $nick) {
                return true;
            }
        }
        return false;
    }
}
