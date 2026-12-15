<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappAgentLearningHelper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Misión aprendizajes-agente-wpp, ronda 2: sin tablas la pantalla responde 404 (no 500) y una corrección
 * trabada en `destilando` más de 10 minutos aparece entre las que se pueden reintentar.
 */
class Aprendizajes_ronda_2_Test extends TestCase
{
    use DatabaseTransactions;
    use AprendizajesDelAgenteFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparar_aprendizajes();
    }

    /**
     * Sin las tablas, el listado y las acciones del dueño dan 404.
     *
     * @test
     */
    public function test_sin_tablas_responde_404()
    {
        $this->afirmar_tablas_de_aprendizajes();

        $this->sin_la_tabla('whatsapp_agent_rules', function () {
            $this->preparar_aprendizajes();
            WhatsappAgentLearningHelper::reset_cache();
            $this->como_dueno();

            $this->getJson('api/whatsapp-agent-learnings')->assertStatus(404);
            $this->putJson('api/whatsapp-agent-learnings/rules/1/status', ['status' => 'activa'])->assertStatus(404);
            $this->postJson('api/whatsapp-agent-learnings/corrections/1/retry')->assertStatus(404);
        });
    }

    /**
     * Una `destilando` vieja sale en `sin_procesar`; una reciente no.
     *
     * @test
     */
    public function test_destilando_trabada_se_lista_para_reintentar()
    {
        $trabada = $this->crear_correccion(['status' => 'destilando', 'classification' => null]);
        $reciente = $this->crear_correccion(['status' => 'destilando', 'classification' => null]);
        DB::table('whatsapp_agent_corrections')->where('id', $trabada)->update(['updated_at' => Carbon::now()->subMinutes(30)]);
        $this->como_dueno();

        $ids = collect($this->getJson('api/whatsapp-agent-learnings')->json('sin_procesar'))->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $this->assertContains($trabada, $ids);
        $this->assertNotContains($reciente, $ids);
    }
}
