<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\AvisosDelDuenoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Models\AiConversation;
use App\Models\AiTokenUsage;
use App\Models\Article;
use App\Models\Buyer;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Misión asistente-diario-20261218, unidad X2 — TESTS DE ACEPTACIÓN (CA6, CA7 y CA8): los avisos automáticos del
 * dueño no ofrecen una ayuda que el asistente no puede dar cuando el plan de IA está agotado.
 *
 * EL CASO REAL (Truvari, conversación 191): el aviso de «sin stock» terminó con «Si querés, te ayudo a reponerlo»; el
 * dueño contestó y la respuesta salió cortada por el tope de IA. El aviso ofrecía una ayuda que no iba a llegar.
 *
 * Qué fija este archivo:
 *   1. CA6: con el tope mensual (o el diario de interacciones) superado, el aviso de stock cero dice que se repone
 *      desde el sistema y no usa «te ayudo»; armar el aviso no registra consumo de IA.
 *   2. CA7: lo mismo para el resumen por hora («preguntame») y para el pedido de más de 15 renglones («respondeme»).
 *   3. CA8 (control, hoy ya pasa): sin tope superado los textos son los de siempre.
 *
 * Reloj fijo (RecordatoriosTestCase): viernes 16/10/2026 a las 10:30. Sin red.
 *
 * PHP 7.4: sin match, sin ?->, sin str_contains, sin argumentos nombrados, sin union types.
 */
class X18_2_Avisos_sin_saldo_de_ia_Test extends RecordatoriosTestCase
{
    /**
     * Deja el tope mensual de tokens superado para un dueño (mismo patrón que W17_1).
     *
     * @param  \App\Models\User  $dueno
     * @return void
     */
    protected function superar_el_tope_mensual(User $dueno)
    {
        $dueno->plan_ia_tope_tokens_mensual = 1000;
        $dueno->save();

        AiTokenUsage::create([
            'user_id'                     => $dueno->id,
            'auth_user_id'                => $dueno->id,
            'proceso'                     => TopeDeTokensHelper::PROCESO_CHAT,
            'proveedor'                   => 'deepseek',
            'modelo'                      => 'deepseek-flash',
            'input_tokens'                => 5000,
            'output_tokens'               => 100,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);
    }

    /**
     * Deja el tope diario de interacciones superado: una respuesta de hoy contra un tope de una (mismo patrón que W17_1).
     *
     * @param  \App\Models\User  $dueno
     * @return void
     */
    protected function superar_el_tope_diario(User $dueno)
    {
        $dueno->plan_ia_tope_interacciones_diarias = 1;
        $dueno->save();

        $conversation = AiConversation::create(['user_id' => $dueno->id, 'auth_user_id' => $dueno->id, 'origen' => AiConversation::ORIGEN_WHATSAPP]);
        $respuesta = $this->mensaje($conversation, 'assistant', 'listo');

        AiTokenUsage::create([
            'user_id'                     => $dueno->id,
            'auth_user_id'                => $dueno->id,
            'proceso'                     => TopeDeTokensHelper::PROCESO_CHAT,
            'proveedor'                   => 'deepseek',
            'modelo'                      => 'deepseek-flash',
            'input_tokens'                => 10,
            'output_tokens'               => 10,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'ai_conversation_id'          => $conversation->id,
            'referencia_id'               => $respuesta->id,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);
    }

    /**
     * Prende los avisos de un dueño. Sin cursor dado, arranca donde arranca la tarjeta (el id más alto de la tabla).
     *
     * @param  \App\Models\User  $dueno
     * @param  array  $columnas
     * @return void
     */
    protected function preferencias_de(User $dueno, array $columnas)
    {
        if (isset($columnas['agente_aviso_pedidos']) && !array_key_exists('agente_aviso_pedidos_cursor', $columnas)) {
            $columnas['agente_aviso_pedidos_cursor'] = AvisosDelDuenoIaHelper::ultimo_id('orders');
        }

        if (!empty($columnas['agente_aviso_stock_cero']) && !array_key_exists('agente_aviso_stock_cursor', $columnas)) {
            $columnas['agente_aviso_stock_cursor'] = AvisosDelDuenoIaHelper::ultimo_id('stock_movements');
        }

        DB::table('users')->where('id', $dueno->id)->update($columnas);
    }

    /**
     * Un dueño nuevo con su comprador, para cada escena que necesita su propio estado de avisos.
     *
     * @return array{0: \App\Models\User, 1: \App\Models\Buyer}
     */
    protected function otro_dueno()
    {
        $dueno = User::create([
            'name'         => 'Comercio X18 ' . uniqid(),
            'company_name' => 'Comercio X18',
            'email'        => 'x18-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        // Sin la extensión de Agentes de IA los avisos del dueño quedan apagados.
        $this->dar_extension(self::SLUG_ASISTENTE, $dueno);

        $comprador = Buyer::create([
            'name'    => 'Gabriel',
            'surname' => 'Domínguez',
            'email'   => 'comprador-x18-' . uniqid() . '@testing.local',
            'user_id' => $dueno->id,
        ]);

        return [$dueno, $comprador];
    }

    /**
     * Un artículo con su stock y un movimiento que lo bajó a esa hora (de 3 unidades: antes tenía stock).
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $nombre
     * @param  string  $movido_a
     * @return \App\Models\Article
     */
    protected function sin_stock_de(User $dueno, $nombre, $movido_a)
    {
        $articulo = Article::create(['name' => $nombre, 'user_id' => $dueno->id, 'status' => 'active']);
        DB::table('articles')->where('id', $articulo->id)->update(['stock' => 0]);

        DB::table('stock_movements')->insert([
            'article_id'       => $articulo->id,
            'user_id'          => $dueno->id,
            'concepto'         => 'Venta',
            'amount'           => -3,
            'stock_resultante' => 0,
            'created_at'       => $movido_a,
            'updated_at'       => $movido_a,
        ]);

        return $articulo;
    }

    /**
     * Un pedido de la tienda con sus renglones (nombre, precio, cantidad), creado a esa hora.
     *
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\Buyer  $comprador
     * @param  int  $num
     * @param  string  $creado_a
     * @param  array  $renglones
     * @return \App\Models\Order
     */
    protected function pedido_de(User $dueno, Buyer $comprador, $num, $creado_a, array $renglones)
    {
        Carbon::setTestNow(Carbon::parse($creado_a));

        $estado = OrderStatus::first();

        $pedido = Order::create([
            'num'             => $num,
            'status'          => 'unconfirmed',
            'deliver'         => 0,
            'buyer_id'        => $comprador->id,
            'order_status_id' => is_null($estado) ? 1 : $estado->id,
            'user_id'         => $dueno->id,
            'total'           => 0,
        ]);

        foreach ($renglones as $renglon) {

            $articulo = Article::create(['name' => $renglon[0], 'user_id' => $dueno->id, 'status' => 'active']);
            $pedido->articles()->attach($articulo->id, ['price' => $renglon[1], 'amount' => $renglon[2]]);
        }

        Carbon::setTestNow(Carbon::parse(self::AHORA));

        return $pedido->fresh();
    }

    /**
     * Los textos de los avisos propios que ofrece recordatorios-pendientes (endpoint real) para el comercio del test.
     *
     * @return array<int,string>
     */
    protected function textos_de_avisos()
    {
        $respuesta = $this->pendientes();
        $respuesta->assertStatus(200);

        $textos = [];

        foreach ($respuesta->json('recordatorios') as $item) {

            if (AvisosDelDuenoIaHelper::es_id_propio($item['id'])) {
                $textos[] = $item['texto'];
            }
        }

        return $textos;
    }

    /**
     * Los textos de los avisos que arma el helper para otro dueño (sin pasar por el endpoint).
     *
     * @param  \App\Models\User  $dueno
     * @return array<int,string>
     */
    protected function textos_del_helper(User $dueno)
    {
        $textos = [];

        foreach (AvisosDelDuenoIaHelper::pendientes(User::find($dueno->id)) as $aviso) {
            $textos[] = $aviso['item']['texto'];
        }

        return $textos;
    }

    // ------------------------------------------------------------------------------------ CA6

    /**
     * 🔴 CA6: con el tope mensual superado, uno y dos artículos sin stock dicen que se reponen desde el sistema y no
     * ofrecen «te ayudo». Armar el aviso no consume IA.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca6_stock_en_cero_sin_saldo_no_ofrece_ayuda()
    {
        $this->preferencias_de($this->comercio, ['agente_aviso_stock_cero' => 1, 'agente_aviso_stock_desde' => '2026-10-16 09:00:00']);
        $this->superar_el_tope_mensual($this->comercio);

        $this->sin_stock_de($this->comercio, 'Aceite X18', '2026-10-16 10:10:00');

        $textos = $this->textos_de_avisos();

        $this->assertCount(1, $textos);
        $this->assertSame("📦 Se quedó sin stock *Aceite X18* (stock 0).\nPodés reponerlo desde el sistema.", $textos[0]);
        $this->assertStringNotContainsString('te ayudo', $textos[0]);

        // Otro dueño con dos artículos: la forma plural.
        list($otro, $comprador) = $this->otro_dueno();
        $this->preferencias_de($otro, ['agente_aviso_stock_cero' => 1, 'agente_aviso_stock_desde' => '2026-10-16 09:00:00']);
        $this->superar_el_tope_mensual($otro);
        $consumos_antes = AiTokenUsage::count();

        $this->sin_stock_de($otro, 'Alambre X18', '2026-10-16 10:10:00');
        $this->sin_stock_de($otro, 'Bisagra X18', '2026-10-16 10:12:00');

        $textos = $this->textos_del_helper($otro);

        $this->assertCount(1, $textos);
        $this->assertSame("📦 Se quedaron sin stock: Alambre X18 y Bisagra X18.\nPodés reponerlos desde el sistema.", $textos[0]);
        $this->assertStringNotContainsString('te ayudo', $textos[0]);

        $this->assertSame($consumos_antes, AiTokenUsage::count(), 'Armar el aviso no registra ningún consumo de IA.');
    }

    /**
     * 🔴 CA6: con el tope diario de interacciones superado el aviso tampoco ofrece ayuda.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca6_con_el_tope_diario_tampoco_ofrece_ayuda()
    {
        $this->preferencias_de($this->comercio, ['agente_aviso_stock_cero' => 1, 'agente_aviso_stock_desde' => '2026-10-16 09:00:00']);
        $this->superar_el_tope_diario($this->comercio);

        $this->sin_stock_de($this->comercio, 'Cinta X18', '2026-10-16 10:10:00');

        $textos = $this->textos_de_avisos();

        $this->assertCount(1, $textos);
        $this->assertSame("📦 Se quedó sin stock *Cinta X18* (stock 0).\nPodés reponerlo desde el sistema.", $textos[0]);
        $this->assertStringNotContainsString('te ayudo', $textos[0]);
    }

    // ------------------------------------------------------------------------------------ CA7

    /**
     * 🔴 CA7: con el tope superado, el resumen por hora (uno y varios pedidos) manda al sistema en vez de «preguntame»,
     * y un pedido de 16 renglones dice que el resto se ve en el sistema en vez de «respondeme».
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca7_resumen_por_hora_y_pedido_largo_sin_saldo()
    {
        $horas = ['agente_aviso_pedidos' => 'horas', 'agente_aviso_pedidos_horas' => '08:00,10:00,16:00,22:00', 'agente_aviso_pedidos_desde' => '2026-10-16 07:00:00'];

        // Un pedido en la hora.
        list($uno, $comprador_uno) = $this->otro_dueno();
        $this->preferencias_de($uno, $horas);
        $this->superar_el_tope_mensual($uno);
        $this->pedido_de($uno, $comprador_uno, 91, '2026-10-16 09:45:00', [['Vino X18', 1000, 1]]);

        $textos = $this->textos_del_helper($uno);

        $this->assertCount(1, $textos);
        $this->assertStringContainsString('entró *1 pedido nuevo*', $textos[0]);
        $this->assertStringEndsWith("\nEl detalle lo ves en el sistema.", $textos[0]);
        $this->assertStringNotContainsString('preguntame', $textos[0]);

        // Varios pedidos en la hora.
        list($varios, $comprador_varios) = $this->otro_dueno();
        $this->preferencias_de($varios, $horas);
        $this->superar_el_tope_mensual($varios);
        $this->pedido_de($varios, $comprador_varios, 92, '2026-10-16 09:40:00', [['Vino X18 A', 1000, 1]]);
        $this->pedido_de($varios, $comprador_varios, 93, '2026-10-16 09:45:00', [['Vino X18 B', 2000, 1]]);

        $textos = $this->textos_del_helper($varios);

        $this->assertCount(1, $textos);
        $this->assertStringContainsString('entraron *2 pedidos nuevos*', $textos[0]);
        $this->assertStringEndsWith("\nEl detalle de cada uno lo ves en el sistema.", $textos[0]);
        $this->assertStringNotContainsString('preguntame', $textos[0]);

        // Un pedido de 16 renglones «al toque».
        list($largo, $comprador_largo) = $this->otro_dueno();
        $this->preferencias_de($largo, ['agente_aviso_pedidos' => 'al_toque', 'agente_aviso_pedidos_desde' => '2026-10-16 09:00:00']);
        $this->superar_el_tope_mensual($largo);

        $renglones = [];

        for ($i = 1; $i <= 16; $i++) {
            $renglones[] = ['Art ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 100, 1];
        }

        $this->pedido_de($largo, $comprador_largo, 94, '2026-10-16 10:05:00', $renglones);

        $textos = $this->textos_del_helper($largo);

        $this->assertCount(1, $textos);
        $this->assertStringContainsString('… y 1 artículo más (los ves en el sistema).', $textos[0]);
        $this->assertStringNotContainsString('respondeme', $textos[0]);
    }

    // ------------------------------------------------------------------------------------ CA8

    /**
     * CA8 (control, hoy ya pasa): sin tope superado los textos son los de siempre.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca8_sin_tope_el_texto_es_el_de_siempre()
    {
        $this->preferencias_de($this->comercio, ['agente_aviso_stock_cero' => 1, 'agente_aviso_stock_desde' => '2026-10-16 09:00:00']);
        $this->sin_stock_de($this->comercio, 'Tornillo X18', '2026-10-16 10:10:00');

        $textos = $this->textos_de_avisos();

        $this->assertCount(1, $textos);
        $this->assertSame("📦 Se quedó sin stock *Tornillo X18* (stock 0).\nSi querés, te ayudo a reponerlo.", $textos[0]);

        list($uno, $comprador) = $this->otro_dueno();
        $this->preferencias_de($uno, ['agente_aviso_pedidos' => 'horas', 'agente_aviso_pedidos_horas' => '08:00,10:00,16:00,22:00', 'agente_aviso_pedidos_desde' => '2026-10-16 07:00:00']);
        $this->pedido_de($uno, $comprador, 95, '2026-10-16 09:45:00', [['Vino X18', 1000, 1]]);

        $textos = $this->textos_del_helper($uno);

        $this->assertCount(1, $textos);
        $this->assertStringEndsWith("\nSi querés el detalle, preguntame.", $textos[0]);
    }
}
