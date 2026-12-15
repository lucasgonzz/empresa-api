<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Brand;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215, REVISIÓN 1 (ronda 2) — U4, el presupuesto desde una lista.
 *
 *  5. `marca`: palabra completa normalizada, nunca subcadena (IPS no es PHILIPS; Ace no es ACERO ni Palace). Lo que no cumple queda `dudoso`.
 *  6. Modo directo: `sin_incluir` y `nota_sin_incluir` sobreviven a la auto-confirmación y el detalle de la tarjeta dice, en todos los modos, qué quedó afuera.
 *  7. La nota manda sumar lo aclarado al MISMO presupuesto (`proponer_cambios_en_presupuesto`); y volver a armar el mismo presupuesto para el mismo cliente con
 *     los mismos renglones devuelve un aviso en vez de crear otro (salvo `reemplaza_a`).
 *  8. Cada renglón dice su motivo real (sin precio, cantidad, no encontrado…); una cantidad vacía es `dudoso`, nunca un 1 callado.
 *
 * @group chat-ia
 */
class A9_Presupuesto_ronda_2_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var array<string, Article> */
    protected $a = [];

    /** @var array<int, ExtencionEmpresa> */
    protected $extensiones = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-a9p', 'broadcasting.default' => 'null']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        foreach (['agentes_ia', PropuestaPresupuestoIaHelper::EXTENSION] as $slug) {
            $e = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
            $this->dueno->extencions()->syncWithoutDetaching([$e->id]);
            $this->extensiones[] = $e;
        }

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->actingAs($this->dueno, 'web');

        Client::create(['name' => 'CONSUMIDOR A9', 'user_id' => $this->dueno->id]);

        $ips = Brand::create(['name' => 'IPS', 'user_id' => $this->dueno->id]);
        $philips = Brand::create(['name' => 'Philips', 'user_id' => $this->dueno->id]);
        $palace = Brand::create(['name' => 'Palace', 'user_id' => $this->dueno->id]);

        $this->a['cano'] = $this->art_a9('CAÑO PVC 40 X 4M', 4000, null);
        $this->a['lampara'] = $this->art_a9('LAMPARA PHILIPS 9W', 1200, $philips->id);
        $this->a['acero'] = $this->art_a9('CAÑO ACERO 1/2', 5000, null);
        $this->a['pintura'] = $this->art_a9('PINTURA LATEX 4L', 9000, $palace->id);
        $this->a['sin_precio'] = Article::create(['name' => 'VALVULA SIN PRECIO A9', 'user_id' => $this->dueno->id, 'status' => 'active', 'stock' => 5, 'iva_id' => 2]);
        $this->a['rejilla_1'] = $this->art_a9('REJILLA PVC 10x10', 1500, null);
        $this->a['rejilla_2'] = $this->art_a9('REJILLAS PVC P/PIL.PATIO 10x10', 2500, null);
        $this->a['codo'] = $this->art_a9('CODO PVC 40 90 GRADOS', 800, null);
    }

    protected function tearDown(): void
    {
        foreach ($this->extensiones as $e) {
            $this->dueno->extencions()->detach($e->id);
        }

        parent::tearDown();
    }

    protected function art_a9($nombre, $precio, $brand_id)
    {
        return Article::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active', 'final_price' => $precio, 'cost' => $precio / 2, 'stock' => 100, 'iva_id' => 2, 'brand_id' => $brand_id]);
    }

    protected function conv($pedido, $c = null)
    {
        $c = $c ?: AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $c->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $m = AiMessage::create(['ai_conversation_id' => $c->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$c, $m];
    }

    protected function pres($c, $m, array $input)
    {
        $r = HerramientasDeCarga::ejecutar('proponer_presupuesto', array_merge(['cliente' => 'consumidor a9'], $input), $c, $m);

        return json_decode($r['content'], true);
    }

    protected function listas()
    {
        return [
            ['articulo' => 'caño pvc 40 x 4m', 'cantidad' => 3],
            ['articulo' => 'rejilla 10x10', 'cantidad' => 2],
            ['articulo' => 'tanque de fibrocemento 500 litros', 'cantidad' => 1],
        ];
    }

    // ------------------------------------------------------------------ 5. la marca, por palabra completa

    /** 🔴 5: «IPS» no es «PHILIPS»: la lámpara Philips no es segura para la marca IPS (queda dudosa y no se arma nada). */
    public function test_la_marca_ips_no_es_philips()
    {
        list($c, $m) = $this->conv('todo marca IPS');

        $r = $this->pres($c, $m, ['marca' => 'IPS', 'items' => [['articulo_id' => $this->a['cano']->id, 'cantidad' => 3], ['articulo' => 'lampara 9w', 'cantidad' => 2]]]);

        $this->assertFalse($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame('dudoso', $r['lectura'][1]['estado']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $c->id)->count());
    }

    /** 🔴 5: «Ace» no es «ACERO» ni «Palace»: ni el nombre ni la marca la cumplen por subcadena. */
    public function test_la_marca_ace_no_es_acero_ni_palace()
    {
        list($c, $m) = $this->conv('todo marca Ace');

        $r = $this->pres($c, $m, ['marca' => 'Ace', 'items' => [['articulo' => 'caño acero', 'cantidad' => 1], ['articulo' => 'pintura latex', 'cantidad' => 1]]]);

        $this->assertFalse($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['dudoso', 'dudoso'], array_column($r['lectura'], 'estado'));
        $this->assertNotContains('seguro', array_column($r['lectura'], 'estado'));
    }

    // ------------------------------------------------------------------ 6. modo directo

    /** 🔴 6: en modo directo la tarjeta se confirma sola y la respuesta conserva `sin_incluir` y `nota_sin_incluir`; la tarjeta dice qué quedó afuera en todos los modos. */
    public function test_el_modo_directo_conserva_lo_que_quedo_afuera()
    {
        list($c, $m) = $this->conv('armalo con lo seguro');

        $r = $this->pres($c, $m, ['solo_lo_seguro' => true, 'items' => $this->listas()]);

        $accion = AiMessageAction::where('ai_conversation_id', $c->id)->first();

        $this->assertStringContainsString('afuera', mb_strtolower((string) $accion->presentacion['aviso']), 'El detalle de la tarjeta lo dice (modo cauteloso).');
        $this->assertCount(2, $r['sin_incluir']);

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'directo']);
        $this->dueno = User::find($this->dueno->id);

        list($c2, $m2) = $this->conv('armalo con lo seguro', null);

        $d = $this->pres($c2, $m2, ['solo_lo_seguro' => true, 'items' => $this->listas()]);

        $this->assertSame('confirmada', AiMessageAction::where('ai_conversation_id', $c2->id)->first()->estado, 'Se confirmó en el acto.');
        $this->assertCount(2, $d['sin_incluir'], json_encode($d, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($d['nota_sin_incluir']);
        $this->assertStringContainsString('afuera', mb_strtolower((string) AiMessageAction::where('ai_conversation_id', $c2->id)->first()->presentacion['aviso']));
    }

    // ------------------------------------------------------------------ 7. se suma al mismo presupuesto

    /** 🔴 7: las notas mandan sumar lo aclarado al MISMO presupuesto con proponer_cambios_en_presupuesto. */
    public function test_las_notas_mandan_a_proponer_cambios_en_presupuesto()
    {
        list($c, $m) = $this->conv('presupuesto de la lista');

        $r = $this->pres($c, $m, ['items' => $this->listas()]);

        $this->assertStringContainsString('proponer_cambios_en_presupuesto', $r['nota_de_lectura']);

        list($c2, $m2) = $this->conv('armalo con lo seguro');

        $d = $this->pres($c2, $m2, ['solo_lo_seguro' => true, 'items' => $this->listas()]);

        $this->assertStringContainsString('proponer_cambios_en_presupuesto', $d['nota_sin_incluir']);
    }

    /** 🔴 7: volver a armar el mismo presupuesto (mismo cliente, mismos renglones) después de uno creado con solo_lo_seguro devuelve un aviso y no crea otro; con reemplaza_a sí. */
    public function test_no_se_crea_un_segundo_presupuesto_con_los_mismos_renglones()
    {
        list($c, $m) = $this->conv('armalo con lo seguro');

        $this->pres($c, $m, ['solo_lo_seguro' => true, 'items' => $this->listas()]);

        $m->contenido = 'Te dejé el presupuesto con lo seguro.';
        $m->estado = 'listo';
        $m->save();

        list($c, $m2) = $this->conv('dale, armalo', $c);

        $r = $this->pres($c, $m2, ['items' => [['articulo' => 'caño pvc 40 x 4m', 'cantidad' => 3]]]);

        $this->assertFalse($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('proponer_cambios_en_presupuesto', (string) $r['error']);
        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $c->id)->count(), 'No se creó otra.');

        $vieja = AiMessageAction::where('ai_conversation_id', $c->id)->first();

        $explicito = $this->pres($c, $m2, ['reemplaza_a' => (int) $vieja->id, 'items' => [['articulo' => 'caño pvc 40 x 4m', 'cantidad' => 3]]]);

        $this->assertTrue(!empty($explicito['ok']), json_encode($explicito, JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------------ 8. el motivo real de cada renglón

    /** 🔴 8: «sin precio» dice que no tiene precio, no «no lo encontré»; «no encontrado» sí dice que no se encontró. */
    public function test_cada_renglon_dice_su_motivo_real()
    {
        list($c, $m) = $this->conv('lista');

        $r = $this->pres($c, $m, ['items' => [
            ['articulo' => 'valvula sin precio a9', 'cantidad' => 1],
            ['articulo' => 'tanque de fibrocemento 500 litros', 'cantidad' => 1],
            ['articulo' => 'caño pvc 40 x 4m', 'cantidad' => 3],
        ]]);

        $sin_precio = $r['lectura'][0];

        $this->assertNotSame('seguro', $sin_precio['estado']);
        $this->assertStringContainsString('precio', mb_strtolower($sin_precio['motivo']));
        $this->assertStringNotContainsString('no lo encontré', mb_strtolower(json_encode($sin_precio, JSON_UNESCAPED_UNICODE)));

        $this->assertSame('no_encontrado', $r['lectura'][1]['estado']);
        $this->assertStringContainsString('encontr', mb_strtolower($r['lectura'][1]['motivo']));

        $faltan = mb_strtolower(implode(' | ', $r['faltan']));

        $this->assertStringContainsString('precio', $faltan);
    }

    /** 🔴 8: una cantidad vacía (ilegible en la foto) es `dudoso`, no un 1 callado: el renglón no entra a lo seguro. */
    public function test_la_cantidad_vacia_es_dudosa()
    {
        list($c, $m) = $this->conv('lista');

        $r = $this->pres($c, $m, ['solo_lo_seguro' => true, 'items' => [
            ['articulo' => 'caño pvc 40 x 4m', 'cantidad' => 3],
            ['articulo' => 'codo pvc 40 90 grados', 'cantidad' => null],
        ]]);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $r['sin_incluir']);
        $this->assertSame('dudoso', $r['sin_incluir'][0]['estado']);
        $this->assertStringContainsString('cantidad', mb_strtolower($r['sin_incluir'][0]['motivo']));
    }
}
