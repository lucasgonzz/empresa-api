<?php

namespace App\Services\ProductFacts;

/**
 * El negocio ya usó todo el saldo de IA de su plan en el mes (misión saldo-mensual-agentes, 14/12/2026).
 * La tira TopeSerperDemo::ejecutar() ANTES de llamar a Serper: no se salió a la red ni se registró un evento.
 *
 * Extiende TopeSerperDemoAgotado a propósito: todos los `catch (TopeSerperDemoAgotado …)` que ya cortan una
 * búsqueda por el tope de la demo la atajan sin cambiar de flujo (el buscador de imágenes la convierte en cupo
 * agotado, la ficha por código deja el mensaje en la tarea `failed`). Lo único que cambia es el texto, que es
 * el del saldo (TopeSerperDemo::MENSAJE_SALDO) y no el de la demo.
 */
class SaldoDeIaAgotado extends TopeSerperDemoAgotado
{
}
