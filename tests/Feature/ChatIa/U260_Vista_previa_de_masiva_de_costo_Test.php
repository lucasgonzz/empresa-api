<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\FormatoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Brand;
use App\Models\PermissionEmpresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261207, unidad U6 (H6, media) — la vista previa de la masiva dice cómo cambia el campo que cambia.
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, Tica, msj 708-714): «subile el costo 7 %» a la marca Tica. La vista previa mostró
 * «Reel Tica: $187.550 → $187.550» y el asistente concluyó que el costo no se movía. En Tica el costo es igual al precio manual
 * (187.550): el costo sí subió 7 % (a 200.678,50) pero el precio de venta no se mueve porque es un precio manual. La vista
 * previa mostraba un campo derivado (el precio de venta) en lugar del que cambia (el costo).
 *
 * Contrato (CA15, CA16): con un cambio de `costo` y quien pide puede ver costos, cada ejemplo suma `costo_antes`, `costo_despues`
 * y `precio_manual` (bool: tiene precio manual y su precio de venta no se recalcula), y la línea lleva el sufijo «(costo $a →
 * $b)» o «(costo $a → $b; tiene precio manual: el precio de venta no se mueve)». Sin esas claves, la línea de siempre byte a
 * byte (el test 72 la fija con `assertStringStartsWith`).
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U260_Vista_previa_de_masiva_de_costo_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var Brand */
    protected $tica;

    /** @var Brand */
    protected $banax;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        $this->tica  = Brand::create(['name' => 'Tica U260', 'user_id' => $this->dueno->id]);
        $this->banax = Brand::create(['name' => 'Banax U260', 'user_id' => $this->dueno->id]);

        // Tica: el costo es el precio manual (187.550), como en Pesca.
        $reel_tica = Article::create([
            'name'            => 'Reel Tica U260',
            'user_id'         => $this->dueno->id,
            'status'          => 'active',
            'brand_id'        => $this->tica->id,
            'cost'            => 187550,
            'price'           => 187550,
            'percentage_gain' => 0,
            'apply_provider_percentage_gain' => 0,
        ]);

        DB::table('articles')->where('id', $reel_tica->id)->update(['cost' => 187550, 'price' => 187550, 'final_price' => 187550]);

        // Banax: sin precio manual, margen 0: el precio de venta sigue al costo.
        $reel_banax = Article::create([
            'name'            => 'Reel Banax U260',
            'user_id'         => $this->dueno->id,
            'status'          => 'active',
            'brand_id'        => $this->banax->id,
            'cost'            => 71610,
            'percentage_gain' => 0,
            'apply_provider_percentage_gain' => 0,
        ]);

        DB::table('articles')->where('id', $reel_banax->id)->update(['cost' => 71610, 'price' => null, 'final_price' => 71610]);
    }

    /**
     * La masiva «costo +7 %» a las dos marcas, con el nombre como filtro común.
     *
     * @param  string  $campo
     * @param  string  $operacion
     * @param  float  $valor
     * @return array
     */
    protected function input_de_masiva($campo = 'costo', $operacion = 'subir_porcentaje', $valor = 7)
    {
        return [
            'filtros' => [['campo' => 'nombre', 'operador' => 'contiene', 'valor' => 'U260']],
            'cambios' => [['campo' => $campo, 'operacion' => $operacion, 'valor' => $valor]],
        ];
    }

    /**
     * Propone la masiva por el helper, en la conversación que se pase (la del dueño, si no).
     *
     * @param  array  $input
     * @param  AiConversation|null  $conversation
     * @return array
     */
    protected function proponer(array $input, $conversation = null)
    {
        list($conversation, $assistant) = $this->vuelta('subile el costo 7 % a las marcas', $conversation, null);

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $input);

        $this->assertTrue(!empty($respuesta['ok']), 'La tarjeta tiene que salir: ' . json_encode($respuesta));

        return $respuesta;
    }

    /**
     * 🔴 CA15 (reproduce H6): la línea de Tica empieza con «Reel Tica U260: $ 187.550,00 → $ 187.550,00» y trae el costo
     * «$ 187.550,00 → $ 200.678,50» con «tiene precio manual: el precio de venta no se mueve»; la de Banax trae el costo
     * «$ 71.610,00 → $ 76.622,70» y no dice «precio manual». En los datos de la tarjeta: `costo_antes`, `costo_despues` y
     * `precio_manual`. Hoy la línea es sólo el precio.
     *
     * @test
     */
    public function test_la_vista_previa_dice_el_costo_y_el_precio_manual()
    {
        $respuesta = $this->proponer($this->input_de_masiva());

        $lineas = $respuesta['ejemplos_de_precio'];

        $this->assertCount(2, $lineas, json_encode($lineas));

        $tica  = '';
        $banax = '';

        foreach ($lineas as $linea) {
            if (strpos($linea, 'Reel Tica U260') === 0) {
                $tica = $linea;
            }

            if (strpos($linea, 'Reel Banax U260') === 0) {
                $banax = $linea;
            }
        }

        $this->assertStringStartsWith('Reel Tica U260: ' . FormatoIaHelper::monto(187550) . ' → ' . FormatoIaHelper::monto(187550), $tica, 'El principio de la línea es el de siempre.');
        $this->assertStringContainsString('costo ' . FormatoIaHelper::monto(187550) . ' → ' . FormatoIaHelper::monto(200678.5), $tica, 'Tica: la línea dice cómo cambia el costo: ' . $tica);
        $this->assertStringContainsString('tiene precio manual: el precio de venta no se mueve', $tica);

        $this->assertStringContainsString('costo ' . FormatoIaHelper::monto(71610) . ' → ' . FormatoIaHelper::monto(76622.7), $banax, 'Banax: la línea dice cómo cambia el costo: ' . $banax);
        $this->assertStringNotContainsString('precio manual', $banax);

        // En los datos de la tarjeta.
        $datos = AiMessageAction::find($respuesta['tarjeta_id'])->datos[PropuestaActualizacionMasivaIaHelper::CLAVE_EJEMPLOS];

        $this->assertCount(2, $datos);

        foreach ($datos as $ejemplo) {
            $this->assertArrayHasKey('costo_antes', $ejemplo, json_encode($ejemplo));
            $this->assertArrayHasKey('costo_despues', $ejemplo);
            $this->assertArrayHasKey('precio_manual', $ejemplo);

            if ($ejemplo['nombre'] === 'Reel Tica U260') {
                $this->assertEqualsWithDelta(187550, (float) $ejemplo['costo_antes'], 0.01);
                $this->assertEqualsWithDelta(200678.5, (float) $ejemplo['costo_despues'], 0.01);
                $this->assertTrue((bool) $ejemplo['precio_manual']);
            } else {
                $this->assertEqualsWithDelta(71610, (float) $ejemplo['costo_antes'], 0.01);
                $this->assertEqualsWithDelta(76622.7, (float) $ejemplo['costo_despues'], 0.01);
                $this->assertFalse((bool) $ejemplo['precio_manual']);
            }
        }
    }

    /**
     * CA16: con un empleado sin `article.cost` las líneas no dicen nada del costo (sólo precio de venta, como hoy); y con un
     * cambio que no es de costo (margen), las líneas son las de hoy aunque quien pide vea costos.
     *
     * @test
     */
    public function test_sin_permiso_de_costo_o_sin_cambio_de_costo_la_linea_de_siempre()
    {
        // Un empleado que puede actualizar artículos pero NO ve costos.
        $empleado = User::create([
            'name'     => 'Empleado U260',
            'email'    => 'u260-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        $permiso = PermissionEmpresa::where('slug', 'article.update')->first()
            ?: PermissionEmpresa::forceCreate(['slug' => 'article.update', 'name' => 'article.update']);

        $empleado->permissions()->attach($permiso->id);
        $empleado->load('permissions');

        $conversacion_del_empleado = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $empleado->id]);

        $respuesta = $this->proponer($this->input_de_masiva(), $conversacion_del_empleado);

        $this->assertCount(2, $respuesta['ejemplos_de_precio']);

        foreach ($respuesta['ejemplos_de_precio'] as $linea) {
            $this->assertStringNotContainsString('costo', $linea, 'Sin article.cost no hay nada del costo: ' . $linea);
            $this->assertStringNotContainsString(FormatoIaHelper::monto(200678.5), $linea);
        }

        $datos = AiMessageAction::find($respuesta['tarjeta_id'])->datos[PropuestaActualizacionMasivaIaHelper::CLAVE_EJEMPLOS];

        foreach ($datos as $ejemplo) {
            $this->assertArrayNotHasKey('costo_antes', $ejemplo);
            $this->assertArrayNotHasKey('costo_despues', $ejemplo);
        }

        // Un cambio que no es de costo (margen): las líneas de hoy, aunque el dueño vea costos.
        $de_margen = $this->proponer($this->input_de_masiva('margen_de_ganancia', 'setear', 10));

        $this->assertNotEmpty($de_margen['ejemplos_de_precio']);

        foreach ($de_margen['ejemplos_de_precio'] as $linea) {
            $this->assertStringNotContainsString('costo', $linea, 'Con un cambio de margen la línea es la de siempre: ' . $linea);
            $this->assertMatchesRegularExpression('/^Reel (Tica|Banax) U260: \$ [\d\.,]+ → \$ [\d\.,]+$/u', $linea);
        }
    }
}
