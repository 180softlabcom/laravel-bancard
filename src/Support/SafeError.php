<?php

namespace Softlab180\Bancard\Support;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * Describe un error para el log sin filtrar datos: el mensaje de una QueryException trae el SQL
 * con sus valores (el alias_token entre ellos) y, en PostgreSQL, la fila entera que falló.
 *
 * @internal
 */
final class SafeError
{
    public static function describe(Throwable $e): string
    {
        return $e instanceof QueryException
            ? 'error de base de datos (SQLSTATE '.$e->getCode().')'
            : $e->getMessage();
    }
}
