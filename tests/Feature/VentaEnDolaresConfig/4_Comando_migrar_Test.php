<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Misión venta-en-dolares (14/12/2026) — CA7: el comando `ventas-en-dolares:migrar`, que corre en el
 * despliegue y deja en 1 a quien ya trabaja en dólares y en 0 a los demás (D5).
 *
 * Se corre de verdad con `Artisan::call` sobre dueños creados en el test (la transacción lo revierte
 * todo, también lo que el comando le haga a los dueños del fixture):
 *   a) con la extensión                                  -> 1
 *   b) sin extensión, con una venta en USD               -> 1 (y siembra las filas por moneda)
 *   c) con una venta en USD BORRADA y nada más           -> 0
 *   d) con un movimiento de cuenta corriente en USD      -> 1 (y siembra)
 *   e) con una credit_account USD de saldo 0 y nada más  -> 0 (todo cliente tiene las dos cuentas)
 *   f) con filas USD en article_price_type_monedas       -> 1
 *   g) sin nada                                          -> 0
 *   h) con la extensión pero que ya eligió 0             -> 0, no se toca
 * y un empleado, que no se toca.
 *
 * @group venta-en-dolares-config
 */
class Comando_migrar_Test extends VentaEnDolaresBase
{
    const COMANDO = 'ventas-en-dolares:migrar';

    /** @var string Salida del último correr(). */
    protected $salida = '';

    /**
     * Corre el comando (exige que exista) y guarda su salida.
     *
     * @param  array  $opciones
     * @return int  Código de salida.
     */
    protected function correr(array $opciones = [])
    {
        $this->assertArrayHasKey(self::COMANDO, Artisan::all(), 'No existe el comando ' . self::COMANDO . ' (D5 del plan).');

        $codigo = Artisan::call(self::COMANDO, $opciones);

        $this->salida = Artisan::output();

        return $codigo;
    }

    /**
     * Un dueño con una lista (margen 30 %) y un artículo ya calculado: sirve para ver que la siembra
     * crea las filas por moneda sin mover la pivot.
     *
     * @param  \App\Models\User  $dueno
     * @return array  ['articulo', 'lista', 'pivot']
     */
    protected function con_lista_y_articulo($dueno)
    {
        $lista = $this->otra_lista($dueno, 'zz Lista comando', 30, 1);

        $articulo = $this->articulo($dueno, 'comando', ['cost' => 10000, 'percentage_gain' => 30, 'iva_id' => self::IVA_21, 'aplicar_iva' => 1]);

        ArticlePriceTypeHelper::attach_price_types($articulo, [
            ['id' => $lista->id, 'pivot' => ['percentage' => 30, 'setear_precio_final' => 0]],
        ]);

        $this->recalcular($articulo, $dueno);

        return ['articulo' => $articulo, 'lista' => $lista, 'pivot' => (float) $this->pivote($articulo, $lista)->final_price];
    }

    /**
     * Arma los ocho dueños del criterio y el empleado.
     *
     * @return array  Por letra: ['dueno' => User, ...extras].
     */
    protected function armar_duenos()
    {
        $this->exigir_columna();

        $d = [];

        $d['a'] = ['dueno' => $this->con_ventas_en_dolares($this->dueno_de_dolares('cmd-a'))];

        $d['b'] = ['dueno' => $this->dueno_de_dolares('cmd-b')];
        $d['b'] += $this->con_lista_y_articulo($d['b']['dueno']);
        DB::table('sales')->insert(['user_id' => $d['b']['dueno']->id, 'moneda_id' => self::DOLARES, 'created_at' => now(), 'updated_at' => now()]);

        $d['c'] = ['dueno' => $this->dueno_de_dolares('cmd-c')];
        DB::table('sales')->insert(['user_id' => $d['c']['dueno']->id, 'moneda_id' => self::DOLARES, 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $d['d'] = ['dueno' => $this->dueno_de_dolares('cmd-d')];
        $d['d'] += $this->con_lista_y_articulo($d['d']['dueno']);
        DB::table('current_acounts')->insert(['user_id' => $d['d']['dueno']->id, 'moneda_id' => self::DOLARES, 'status' => 'sin_pagar', 'debe' => 100, 'saldo' => 100, 'created_at' => now(), 'updated_at' => now()]);

        $d['e'] = ['dueno' => $this->dueno_de_dolares('cmd-e')];
        DB::table('credit_accounts')->insert(['model_name' => 'client', 'model_id' => 1, 'saldo' => 0, 'moneda_id' => self::DOLARES, 'user_id' => $d['e']['dueno']->id, 'created_at' => now(), 'updated_at' => now()]);

        $d['f'] = ['dueno' => $this->dueno_de_dolares('cmd-f')];
        $d['f'] += $this->con_lista_y_articulo($d['f']['dueno']);
        DB::table('article_price_type_monedas')->insert([
            'article_id' => $d['f']['articulo']->id, 'price_type_id' => $d['f']['lista']->id, 'moneda_id' => self::DOLARES,
            'final_price' => 30, 'percentage' => 50, 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $d['g'] = ['dueno' => $this->dueno_de_dolares('cmd-g')];

        $d['h'] = ['dueno' => $this->con_ventas_en_dolares($this->dueno_de_dolares('cmd-h'))];
        $this->fijar_flag($d['h']['dueno']->id, 0);

        $d['empleado'] = ['dueno' => $this->empleado_de($d['a']['dueno'])];

        return $d;
    }

    /**
     * Las columnas de todos los dueños y empleados que importan: lo que `--simular` no puede tocar.
     *
     * @return array  user_id => flag
     */
    protected function foto_de_flags()
    {
        return DB::table('users')->orderBy('id')->pluck('vende_en_dolares', 'id')->toArray();
    }

    /**
     * CA7: `--simular` no escribe nada (ni flags ni filas por moneda) y cuenta, dueño por dueño, qué
     * haría: valor 1 o 0 con su motivo.
     *
     * @test
     */
    public function simular_no_escribe()
    {
        $d = $this->armar_duenos();

        $flags_antes = $this->foto_de_flags();
        $filas_antes = DB::table('article_price_type_monedas')->count();

        $this->assertSame(0, $this->correr(['--simular' => true]));

        $this->assertSame($flags_antes, $this->foto_de_flags(), '--simular no puede escribir users.vende_en_dolares.');
        $this->assertSame($filas_antes, DB::table('article_price_type_monedas')->count(), '--simular no puede sembrar filas por moneda.');

        foreach (['a' => 1, 'b' => 1, 'c' => 0, 'd' => 1, 'e' => 0, 'f' => 1, 'g' => 0] as $letra => $valor) {
            $this->assertMatchesRegularExpression(
                '/VENTAS_EN_DOLARES dueno=' . $d[$letra]['dueno']->id . ' valor=' . $valor . ' motivo=\S+/',
                $this->salida,
                'La simulación tiene que decir que el dueño ' . $letra . ' queda en ' . $valor . '. Salida: ' . substr($this->salida, 0, 400)
            );
        }
    }

    /**
     * CA7: la corrida real deja a=1, b=1, c=0, d=1, e=0, f=1, g=0; al que ya eligió (h) y al empleado
     * no los toca; y b y d quedan con filas sembradas y su pivot idéntica.
     *
     * @test
     */
    public function criterio_por_dueno_y_siembra_sin_mover_la_pivot()
    {
        $d = $this->armar_duenos();

        $this->assertSame(0, $this->correr());

        foreach (['a' => 1, 'b' => 1, 'c' => 0, 'd' => 1, 'e' => 0, 'f' => 1, 'g' => 0] as $letra => $esperado) {
            $this->assertSame($esperado, $this->flag_de($d[$letra]['dueno']->id), 'El dueño ' . $letra . ' tenía que quedar en ' . $esperado . '.');
        }

        $this->assertSame(0, $this->flag_de($d['h']['dueno']->id), 'El dueño que ya eligió 0 no se toca aunque tenga la extensión.');
        $this->assertNull($this->flag_de($d['empleado']['dueno']->id), 'Los empleados no se tocan.');

        foreach (['b', 'd'] as $letra) {

            $this->assertNotNull($this->fila_moneda($d[$letra]['articulo'], $d[$letra]['lista'], self::PESOS), 'Falta la fila en pesos sembrada del dueño ' . $letra . '.');
            $this->assertNotNull($this->fila_moneda($d[$letra]['articulo'], $d[$letra]['lista'], self::DOLARES), 'Falta la fila en dólares sembrada del dueño ' . $letra . '.');

            $this->assertMismoPrecio(
                $d[$letra]['pivot'],
                (float) $this->pivote($d[$letra]['articulo'], $d[$letra]['lista'])->final_price,
                'Sembrar no puede mover la pivot (dueño ' . $letra . ').'
            );
        }

        $this->assertStringContainsString('VENTAS_EN_DOLARES dueno=' . $d['b']['dueno']->id . ' valor=1', $this->salida);
    }

    /**
     * CA7: la segunda corrida no cambia nada (ni flags ni filas).
     *
     * @test
     */
    public function es_idempotente()
    {
        $this->armar_duenos();

        $this->correr();

        $flags_despues_de_la_primera = $this->foto_de_flags();
        $filas_despues_de_la_primera = DB::table('article_price_type_monedas')->count();

        $this->assertSame(0, $this->correr());

        $this->assertSame($flags_despues_de_la_primera, $this->foto_de_flags(), 'La segunda corrida no puede cambiar ningún flag.');
        $this->assertSame($filas_despues_de_la_primera, DB::table('article_price_type_monedas')->count(), 'La segunda corrida no puede sembrar nada.');
    }
}
