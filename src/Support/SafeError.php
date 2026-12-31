<?php

namespace Softlab180\Bancard\Support;

use PDOException;
use RuntimeException;
use Throwable;

/**
 * Describe un error sin filtrar datos: el mensaje de una QueryException trae el SQL con sus
 * valores (el alias_token entre ellos) y, en PostgreSQL, la fila entera que falló. Se mira la
 * cadena completa: Laravel relanza un bloqueo como DeadlockException con ese mismo mensaje, y un
 * consumidor puede envolver el error en una excepción propia.
 *
 * @internal
 */
final class SafeError
{
    public static function describe(Throwable $e): string
    {
        $sqlState = self::sqlState($e);

        return $sqlState === null
            ? $e->getMessage()
            : 'error de base de datos (SQLSTATE '.$sqlState.')';
    }

    /**
     * La misma excepción, o una sin datos si viene de la base: quien la registre escribe también
     * los mensajes de sus causas.
     */
    public static function withoutData(Throwable $e): Throwable
    {
        return self::sqlState($e) === null
            ? $e
            : new RuntimeException(get_class($e).': '.self::describe($e));
    }

    /** SQLSTATE del error de base más profundo de la cadena; null si no hay ninguno. */
    private static function sqlState(Throwable $e): ?string
    {
        $state = null;

        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof PDOException) {
                $state = (string) $current->getCode();
            }
        }

        return $state;
    }
}
