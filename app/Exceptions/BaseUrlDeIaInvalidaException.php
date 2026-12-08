<?php

namespace App\Exceptions;

use Illuminate\Http\Client\ConnectionException;

/**
 * La URL base configurada para la IA (por ejemplo `DEEPSEEK_BASE_URL`) apunta a un host que el producto no puede
 * usar (Anthropic) o no se puede interpretar.
 *
 * Extiende ConnectionException a propósito: cada flujo de IA ya convierte una falla de conexión en su camino de error
 * existente (mensaje al usuario, estado de error, fail-open), así que un `.env` mal puesto se comporta como "la IA no
 * responde" y nunca sale un pedido. El mensaje nombra la variable mal configurada para que quede claro en el log.
 */
class BaseUrlDeIaInvalidaException extends ConnectionException
{
}
