<?php

namespace Softlab180\Bancard\Exceptions;

use Throwable;

/**
 * El cobro NO se mandó a Bancard: no se pudo dejar registrado antes de enviarlo (el alias con
 * que se valida el aviso, la transacción, el $beforeSend o el storeBancardPayment() del
 * consumidor). No se cobró nada: es seguro volver a intentar.
 *
 * Es lo contrario de BancardUnknownOutcomeException (el cobro salió y no se sabe cómo terminó).
 * Hereda de BancardException: el código que ya atrapa BancardException la sigue atrapando.
 */
class BancardChargeNotSentException extends BancardException
{
    public function __construct(
        string $message,
        public readonly string $shopProcessId,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, [], $previous);
    }
}
