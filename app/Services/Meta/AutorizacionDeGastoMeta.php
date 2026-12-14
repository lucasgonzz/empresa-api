<?php

namespace App\Services\Meta;

use App\Models\AiConversation;
use App\Models\AiMessageAction;
use InvalidArgumentException;

/**
 * Autorización de gasto de Meta (misión meta-campanas-agente, 14/12/2026, etapa E1): el único permiso que deja
 * a `MetaGraphClient` tocar lo que mueve plata de un objeto que YA existe (activar, presupuesto diario, tope,
 * fecha de fin).
 *
 * 🔴 NACE SÓLO DE UNA TARJETA `gasto_meta` CONFIRMADA POR EL DUEÑO. El constructor es privado y el único camino
 * público es `desde_tarjeta()`, que exige:
 *   - que la tarjeta sea del tipo `gasto_meta`;
 *   - que esté `en_curso` (el estado que el ejecutor le pone a la reserva cuando la persona confirmó, antes de
 *     ejecutar: ni `propuesta` ni `confirmada` ni `cancelada`);
 *   - que sea del dueño de la conversación (una tarjeta con otro `user_id` no sirve).
 *
 * Lleva una lista CERRADA de operaciones `[{objeto_id, campo, valor}]` que sale de `datos['operaciones']` de la
 * tarjeta: `permite()` dice que sí sólo si coinciden las tres cosas (id, campo y valor). Subir el presupuesto a
 * 1.000.000 no deja mandar 9.000.000.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class AutorizacionDeGastoMeta
{
    /** Lista cerrada de operaciones autorizadas: cada una `['objeto_id' => '123', 'campo' => 'status', 'valor' => 'ACTIVE']`. */
    protected $operaciones = [];

    /**
     * Constructor privado: no se construye con `new` desde afuera.
     *
     * @param  array  $operaciones  Operaciones ya normalizadas.
     */
    private function __construct(array $operaciones)
    {
        $this->operaciones = $operaciones;
    }

    /**
     * La única fábrica pública: arma la autorización desde una tarjeta `gasto_meta` en curso.
     *
     * @param  \App\Models\AiMessageAction  $accion  Tarjeta que la persona acaba de confirmar (reservada `en_curso`).
     * @return \App\Services\Meta\AutorizacionDeGastoMeta
     *
     * @throws \InvalidArgumentException  Si la tarjeta no es de gasto, no está en curso o no es del dueño.
     */
    public static function desde_tarjeta(AiMessageAction $accion)
    {
        if ((string) $accion->tipo !== AiMessageAction::TIPO_GASTO_META) {

            throw new InvalidArgumentException('La autorización de gasto sólo sale de una tarjeta de gasto en Meta.');
        }

        // El estado guardado, sin tocar el accesor: lo que importa es lo que dice la base.
        if ($accion->estado_guardado() !== AiMessageAction::ESTADO_EN_CURSO) {

            throw new InvalidArgumentException('La tarjeta de gasto en Meta no está confirmada y en curso.');
        }

        $conversacion = AiConversation::find((int) $accion->ai_conversation_id);

        if (is_null($conversacion) || (int) $conversacion->user_id !== (int) $accion->user_id) {

            throw new InvalidArgumentException('La tarjeta de gasto en Meta no es del dueño de la conversación.');
        }

        $datos = is_array($accion->datos) ? $accion->datos : [];
        $crudas = isset($datos['operaciones']) && is_array($datos['operaciones']) ? $datos['operaciones'] : [];

        $operaciones = [];

        foreach ($crudas as $operacion) {

            if (!is_array($operacion) || !isset($operacion['objeto_id'], $operacion['campo']) || !array_key_exists('valor', $operacion)) {
                continue;
            }

            $operaciones[] = [
                'objeto_id' => (string) $operacion['objeto_id'],
                'campo'     => (string) $operacion['campo'],
                'valor'     => $operacion['valor'],
            ];
        }

        if (!count($operaciones)) {

            throw new InvalidArgumentException('La tarjeta de gasto en Meta no trae operaciones para autorizar.');
        }

        return new self($operaciones);
    }

    /**
     * true si la autorización cubre exactamente ese campo con ese valor para ese objeto.
     *
     * @param  string  $objeto_id  Id del objeto de Meta.
     * @param  string  $campo  Clave del cuerpo (`status`, `daily_budget`...).
     * @param  mixed  $valor  Valor que se quiere mandar (se compara como texto: 1000000 == "1000000").
     * @return bool
     */
    public function permite($objeto_id, $campo, $valor)
    {
        if (!is_scalar($valor)) {
            return false;
        }

        foreach ($this->operaciones as $operacion) {

            if ($operacion['objeto_id'] === (string) $objeto_id
                && $operacion['campo'] === (string) $campo
                && is_scalar($operacion['valor'])
                && (string) $operacion['valor'] === (string) $valor) {

                return true;
            }
        }

        return false;
    }
}
