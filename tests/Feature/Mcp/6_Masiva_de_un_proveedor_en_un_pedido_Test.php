<?php

namespace Tests\Feature\Mcp;

use App\Jobs\ProcessMasiveUpdateJob;
use App\Models\AiMessageAction;
use App\Models\MasiveUpdate;
use App\Models\Provider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Misión mcp-masiva-un-pedido (CA1 y CA2 del plan): «actualizá todos los artículos de un proveedor»
 * desde un cliente MCP (Claude Code) es UN pedido en bloque, no uno por artículo.
 *
 * El flujo son tres llamadas por `tools/call` real contra POST api/mcp: contar, proponer (deja UNA
 * tarjeta) y confirmar (encola UNA masiva). El proveedor tiene 3.100 artículos: más que el tope que
 * tenía el asistente (3.000) y menos que el techo del motor (50.000).
 *
 * 🔴 Sin red: la clave de Anthropic va en null (McpTestCase) y la cola se falsea ANTES de confirmar
 * (el motor por tandas rechaza la cola sync).
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Masiva_de_un_proveedor_en_un_pedido_Test extends McpTestCase
{
    /** Nombre del proveedor del caso. */
    const PROVEEDOR = 'Mayorista MCP';

    /** Artículos del proveedor: pasa los 3.000 que tenía el tope viejo. */
    const DEL_PROVEEDOR = 3100;

    /** Tamaño de cada insert de la siembra. */
    const TANDA_DE_SIEMBRA = 2000;

    /** Tope de peso (bytes) del `result` de cada llamada: no viajan 3.100 filas. */
    const PESO_MAXIMO = 16384;

    /**
     * Siembra por insert directo (sin observers ni precios) artículos activos de un proveedor.
     *
     * @param  int  $cantidad
     * @param  int  $provider_id
     * @param  string  $prefijo  Prefijo del nombre.
     * @return void
     */
    protected function sembrar($cantidad, $provider_id, $prefijo)
    {
        $filas = [];

        for ($i = 0; $i < $cantidad; $i++) {
            $filas[] = [
                'name'        => $prefijo . ' ' . $i,
                'user_id'     => $this->dueno->id,
                'provider_id' => $provider_id,
                'status'      => 'active',
            ];
        }

        foreach (array_chunk($filas, self::TANDA_DE_SIEMBRA) as $tanda) {
            DB::table('articles')->insert($tanda);
        }
    }

    /**
     * 🔴 CA1 y CA2: contar → proponer → confirmar deja UNA tarjeta, UNA masiva con los 3.100 ids del
     * proveedor (y de nadie más) y UN job, aunque el dueño esté en «directo» (el default): la masiva
     * nunca se auto-confirma. Y ninguna de las tres respuestas pesa 16 KB.
     *
     * @test
     */
    public function todos_los_articulos_de_un_proveedor_son_una_tarjeta_y_una_masiva()
    {
        $proveedor = Provider::create(['name' => self::PROVEEDOR, 'user_id' => $this->dueno->id]);
        $otro = Provider::create(['name' => 'Otro proveedor MCP', 'user_id' => $this->dueno->id]);

        $this->sembrar(self::DEL_PROVEEDOR, $proveedor->id, 'zz-mcp-masiva mayorista');
        $this->sembrar(5, $otro->id, 'zz-mcp-masiva otro');

        $sesion = $this->inicializar();

        $filtros = [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => self::PROVEEDOR]];

        // Llamada 1: cuántos son.
        $respuesta_contar = $this->tool('contar_articulos_por_filtro', ['filtros' => $filtros], $sesion, 'c1');
        $contar = $this->estructurado($respuesta_contar);

        $this->assertTrue($contar['ok'], json_encode($contar));
        $this->assertSame(self::DEL_PROVEEDOR, $contar['total']);
        $this->assertCount(5, $contar['muestra'], 'La muestra es de 5, no los 3.100.');

        // Llamada 2: UNA tarjeta con el filtro y el cambio.
        $respuesta_proponer = $this->tool('proponer_actualizacion_masiva', [
            'filtros' => $filtros,
            'cambios' => [['campo' => 'margen_de_ganancia', 'operacion' => 'setear', 'valor' => 40]],
        ], $sesion, 'p1');
        $propuesta = $this->estructurado($respuesta_proponer);

        $this->assertTrue($propuesta['ok'], 'Un proveedor de 3.100 tiene que poder actualizarse en bloque: ' . json_encode($propuesta));
        $this->assertSame(self::DEL_PROVEEDOR, $propuesta['articulos_alcanzados']);

        $tarjetas = AiMessageAction::where('tipo', AiMessageAction::TIPO_ACTUALIZACION_MASIVA)
            ->whereIn('ai_conversation_id', [$this->conversacion_de($sesion)->id])
            ->get();

        $this->assertCount(1, $tarjetas, 'EXACTAMENTE una tarjeta de actualización masiva.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjetas[0]->estado_guardado(), 'La masiva nunca se auto-confirma, ni en directo.');
        $this->assertSame(0, MasiveUpdate::where('user_id', $this->dueno->id)->count(), 'Proponer no encola nada.');

        // Llamada 3: la confirmación encola UNA masiva.
        Queue::fake();

        $respuesta_confirmar = $this->tool('confirmar_carga_pendiente', ['tarjeta_id' => $propuesta['tarjeta_id']], $sesion, 'k1');
        $confirmacion = $this->estructurado($respuesta_confirmar);

        $this->assertTrue($confirmacion['ok'], 'Motivo: ' . json_encode($confirmacion));
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $confirmacion['estado']);

        Queue::assertPushed(ProcessMasiveUpdateJob::class, 1);

        $masivas = MasiveUpdate::where('user_id', $this->dueno->id)->get();

        $this->assertCount(1, $masivas, 'EXACTAMENTE una masiva, no una por artículo.');

        $criteria = json_decode($masivas[0]->criteria_json, true);
        $ids = array_map('intval', $criteria['resolved_models_id']);

        $this->assertCount(self::DEL_PROVEEDOR, $ids);

        $del_proveedor = DB::table('articles')->where('user_id', $this->dueno->id)->where('provider_id', $proveedor->id)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        sort($ids);
        sort($del_proveedor);

        $this->assertSame($del_proveedor, $ids, 'Los ids de la masiva son los del proveedor y ninguno de otro.');

        // CA2: respuestas chicas.
        foreach (['contar' => $respuesta_contar, 'proponer' => $respuesta_proponer, 'confirmar' => $respuesta_confirmar] as $llamada => $respuesta) {
            $peso = strlen(json_encode($respuesta->json('result')));

            $this->assertLessThan(self::PESO_MAXIMO, $peso, 'La respuesta de ' . $llamada . ' pesa ' . $peso . ' bytes.');
        }
    }
}
