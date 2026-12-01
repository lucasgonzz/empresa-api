<?php

namespace App\Exceptions;

/**
 * Falta en este sistema el certificado (o la clave privada) de ARCA del ambiente que se quiere usar.
 *
 * Se tira desde `AfipWSAAHelper` ANTES de abrir cualquier conexión: es un problema de configuración local,
 * no una respuesta incierta de ARCA. Por eso existe como tipo propio: `MakeAfipTicket::contactar_arca` tiene
 * que poder decirle al usuario «no se envió nada a ARCA» sin adivinar por el texto del mensaje.
 *
 * Extiende `\Exception`, así que cualquier `catch (\Exception $e)` existente sigue funcionando igual.
 */
class CertificadoDeArcaFaltanteException extends \Exception
{
}
