<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\asistente_ia\ModelosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ProveedorIaHelper;
use App\Models\WhatsappAgentCorrection;
use Illuminate\Support\Facades\Log;

/**
 * La llamada a la IA que clasifica una corrección hecha al agente de WhatsApp (misión aprendizajes-agente-wpp).
 *
 * Usa el mismo proveedor y la misma resolución de modelo que el resumen del agente
 * (`ModelosIaHelper::resolver(..., TAREA_WHATSAPP)`), registra el consumo con el proceso `whatsapp_aprendizaje`
 * y nunca lanza: ante cualquier falla devuelve `['ok' => false, 'error' => <motivo>]` y quien llama deja la
 * corrección en `error` para poder reintentarla.
 *
 * Contrato de salida pedido a la IA (JSON):
 *   {"clasificacion":"estilo|politica|dato|puntual","regla":"<una línea>","misma_regla_id":<int|null>,"aviso_dato":"<texto>"}
 */
class WhatsappAgentLearningAiHelper
{
    /** Tiempo máximo de espera de la IA, en segundos. */
    const TIMEOUT_SECONDS = 60;

    /** Tope de tokens de la respuesta (el JSON es corto). */
    const MAX_TOKENS = 500;

    /** Clasificaciones válidas. */
    const CLASSIFICATIONS = ['estilo', 'politica', 'dato', 'puntual'];

    /** Instrucciones fijas para la IA. */
    const SYSTEM_PROMPT = <<<'PROMPT'
Sos un analista que mejora a un agente de ventas por WhatsApp de un comercio. Una persona del negocio corrigió una respuesta del agente. Tu tarea es decidir qué se puede aprender de esa corrección.

Clasificá la corrección en UNA de estas cuatro categorías:
- "estilo": es una forma de hablar o de redactar que el negocio prefiere (tono, saludo, largo, tuteo, emojis, cómo cerrar un mensaje) y que sirve para TODAS las conversaciones futuras.
- "politica": es una forma de proceder del negocio (por ejemplo ofrecer separar el producto, derivar a una persona, cómo tratar un reclamo) que sirve para todas las conversaciones futuras.
- "dato": el agente dijo un dato incorrecto o desactualizado (un precio, un horario, un stock, una dirección). Eso se arregla corrigiendo el dato en el sistema, no con una regla.
- "puntual": sólo vale para esta conversación o no se puede generalizar.

Reglas:
- Si es "estilo" o "politica", escribí en "regla" UNA sola línea, en castellano rioplatense, en imperativo y de hasta 250 caracteres, que explique cómo tiene que responder el agente en general. No incluyas datos de este cliente, precios ni nombres propios.
- Si ya existe una regla de la lista de reglas existentes que dice lo mismo (aunque con otras palabras), devolvé su id en "misma_regla_id"; si no, null.
- Si es "dato", escribí en "aviso_dato" una frase corta dirigida al dueño que diga qué dato revisar en el sistema.
- Nunca propongas una regla que obligue al agente a inventar precios, stock o a confirmar pagos.
- Respondé SOLO con un objeto JSON, sin texto antes ni después:
{"clasificacion":"estilo|politica|dato|puntual","regla":"","misma_regla_id":null,"aviso_dato":""}
PROMPT;

    /**
     * Le pide a la IA que clasifique la corrección.
     *
     * @param  WhatsappAgentCorrection  $correction  Corrección a clasificar (con `agent_text`, `human_text`, `customer_text`).
     * @param  array  $candidate_rules  Reglas del mismo dueño, cada una `['id' => int, 'text' => string]`.
     * @return array  `['ok' => true, 'data' => ['clasificacion','regla','misma_regla_id','aviso_dato']]` o
     *                `['ok' => false, 'error' => string]`.
     */
    public static function classify(WhatsappAgentCorrection $correction, array $candidate_rules)
    {
        try {

            $eleccion = ModelosIaHelper::resolver(ModelosIaHelper::dueno_de($correction->user_id), ModelosIaHelper::TAREA_WHATSAPP);

            if (is_null($eleccion)) {

                return ['ok' => false, 'error' => 'sin_configurar'];
            }

            $proveedor = $eleccion['proveedor'];

            [$response, $model] = ProveedorIaHelper::pedir_mensaje($proveedor, self::TIMEOUT_SECONDS, ProveedorIaHelper::agregar_thinking([
                'model'      => $eleccion['modelo'],
                'max_tokens' => self::MAX_TOKENS,
                'system'     => self::SYSTEM_PROMPT,
                'messages'   => [
                    ['role' => 'user', 'content' => self::build_user_message($correction, $candidate_rules)],
                ],
            ], $eleccion['thinking']));

            if ($response->failed()) {

                Log::channel('daily')->warning('WhatsappAgentLearningAiHelper: error HTTP de la IA.', [
                    'correction_id' => $correction->id,
                    'status'        => $response->status(),
                ]);

                return ['ok' => false, 'error' => 'http_' . $response->status()];
            }

            $body = $response->json();

            // El consumo se imputa al dueño y a la persona que corrigió. Nunca lanza.
            AiTokenUsageHelper::registrar([
                'user_id'       => (int) $correction->user_id,
                'proceso'       => 'whatsapp_aprendizaje',
                'body'          => is_array($body) ? $body : [],
                'proveedor'     => $proveedor,
                'modelo'        => $model,
                'auth_user_id'  => $correction->created_by_user_id,
                'referencia_id' => (int) $correction->id,
            ]);

            $data = ModelosIaHelper::extraer_json(ModelosIaHelper::texto_de_respuesta($body), function ($candidate) {
                return isset($candidate['clasificacion'])
                    && in_array((string) $candidate['clasificacion'], self::CLASSIFICATIONS, true);
            });

            if (is_null($data)) {

                return ['ok' => false, 'error' => 'respuesta_invalida'];
            }

            return ['ok' => true, 'data' => [
                'clasificacion'  => (string) $data['clasificacion'],
                'regla'          => isset($data['regla']) && is_string($data['regla']) ? trim($data['regla']) : '',
                'misma_regla_id' => isset($data['misma_regla_id']) && is_numeric($data['misma_regla_id']) ? (int) $data['misma_regla_id'] : null,
                'aviso_dato'     => isset($data['aviso_dato']) && is_string($data['aviso_dato']) ? trim($data['aviso_dato']) : '',
            ]];

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappAgentLearningAiHelper: excepción al clasificar.', [
                'correction_id' => $correction->id,
                'error'         => $e->getMessage(),
            ]);

            return ['ok' => false, 'error' => 'excepcion: ' . mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /**
     * Arma el mensaje de usuario: el caso (cliente / agente / persona) y las reglas existentes.
     *
     * @param  WhatsappAgentCorrection  $correction
     * @param  array  $candidate_rules  `[['id' => int, 'text' => string], ...]`.
     * @return string
     */
    private static function build_user_message(WhatsappAgentCorrection $correction, array $candidate_rules)
    {
        // Cómo se hizo la corrección, para que la IA interprete bien el «después».
        $kinds = [
            'edicion'    => 'La persona editó el borrador del agente antes de enviarlo; lo que escribió es el texto final enviado.',
            'descarte'   => 'La persona descartó el borrador del agente y respondió a mano; lo que escribió es su respuesta.',
            'correccion' => 'La persona marcó una respuesta ya enviada como mal; lo que escribió es cómo le hubiese gustado la respuesta o qué estuvo mal.',
        ];

        $lines = [];
        $lines[] = 'Cómo se corrigió: ' . (isset($kinds[$correction->kind]) ? $kinds[$correction->kind] : $correction->kind);

        if (trim((string) $correction->customer_text) !== '') {
            $lines[] = "Último mensaje del cliente:\n" . $correction->customer_text;
        }

        $lines[] = "Lo que dijo el agente:\n" . $correction->agent_text;
        $lines[] = "Lo que escribió la persona:\n" . $correction->human_text;

        if (empty($candidate_rules)) {
            $lines[] = 'Reglas existentes: ninguna.';
        } else {
            $rule_lines = [];
            foreach ($candidate_rules as $rule) {
                $rule_lines[] = '[' . $rule['id'] . '] ' . $rule['text'];
            }
            $lines[] = "Reglas existentes (id entre corchetes):\n" . implode("\n", $rule_lines);
        }

        return implode("\n\n", $lines);
    }
}
