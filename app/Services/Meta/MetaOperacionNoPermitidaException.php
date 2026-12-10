<?php

namespace App\Services\Meta;

use RuntimeException;

/**
 * Se lanza cuando algo intenta una ESCRITURA a Graph que no está en la lista blanca de `MetaGraphClient`
 * (misión meta-conexion-clientes, 10/12/2026, decisión 6).
 *
 * Es la garantía mecánica de que el agente no puede gastar plata: crear campañas, conjuntos o anuncios,
 * activar, pausar, tocar presupuestos o borrar objetos queda para otra misión y se corta ANTES de que salga
 * el pedido. No es un error de Meta: es un error de programación (o un intento) que nunca debería llegar a
 * producción, así que no se captura como `MetaGraphException`.
 */
class MetaOperacionNoPermitidaException extends RuntimeException
{
}
