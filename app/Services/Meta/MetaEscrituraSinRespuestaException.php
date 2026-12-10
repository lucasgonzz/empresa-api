<?php

namespace App\Services\Meta;

/**
 * Una ESCRITURA a Graph (publicar en Facebook, publicar el contenedor de Instagram) que no tuvo respuesta: se cortó
 * la conexión o Meta demoró más que el tiempo máximo (misión meta-conexion-clientes, ronda 2).
 *
 * No se sabe si Meta la procesó: puede haber publicado igual. Por eso NUNCA se reintenta sola (se duplicaría el
 * posteo); se le dice al dueño que revise en su Página o en Instagram si salió antes de volver a intentar.
 */
class MetaEscrituraSinRespuestaException extends MetaGraphException
{
}
