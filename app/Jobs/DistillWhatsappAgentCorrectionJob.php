<?php

namespace App\Jobs;

use App\Http\Controllers\Helpers\WhatsappAgentLearningHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Destila una corrección hecha al agente de WhatsApp (misión aprendizajes-agente-wpp): la manda a la IA y,
 * según lo que conteste, propone una regla, agrupa con una existente, deja un aviso de dato o la descarta.
 *
 * Corre aparte del envío del mensaje para no frenarlo y es tolerante a fallos: `distill()` no lanza, y si la
 * IA falla la corrección queda en `error` (con el motivo) para reintentarla desde la pantalla de Aprendizajes.
 * Sin `$tries`: un reintento automático gastaría una llamada paga más por una falla que seguramente se repite.
 */
class DistillWhatsappAgentCorrectionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var int Id de la corrección a destilar. */
    protected $correction_id;

    /**
     * @param  int  $correction_id  Id de `whatsapp_agent_corrections`.
     */
    public function __construct($correction_id)
    {
        $this->correction_id = (int) $correction_id;
    }

    /**
     * Destila la corrección. Nunca lanza: cualquier falla queda registrada en la corrección y en el log.
     *
     * @return void
     */
    public function handle()
    {
        try {

            WhatsappAgentLearningHelper::distill($this->correction_id);

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('DistillWhatsappAgentCorrectionJob: falló el destilado.', [
                'correction_id' => $this->correction_id,
                'error'         => $e->getMessage(),
            ]);
        }
    }
}
