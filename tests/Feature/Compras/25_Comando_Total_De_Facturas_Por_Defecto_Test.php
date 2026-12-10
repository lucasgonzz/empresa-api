<?php

namespace Tests\Feature\Compras;

use App\Models\ProviderOrder;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Misión `total-facturas-por-defecto` (CA7): el comando
 * `provider_orders:enable-total-from-afip-tickets-default {user_id}`, con el que la actualización de
 * Ferre Total le prende la preferencia a su dueño.
 *
 * Corre sobre la base de un cliente en producción, así que lo que más se fija es lo que NO hace: sin
 * un id de dueño válido no escribe ninguna fila y sale con 1; con un dueño toca sólo esa fila y
 * ninguna compra; repetirlo no rompe nada.
 *
 * Se usa `Artisan::call()` (código de salida + salida de texto) en vez de `$this->artisan()` porque
 * además del código hay que mirar el mensaje que lee quien corre el despliegue.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group compras
 */
class Comando_Total_De_Facturas_Por_Defecto_Test extends ComprasTestCase
{
    /** Comando bajo prueba. */
    const COMANDO = 'provider_orders:enable-total-from-afip-tickets-default';

    /** Columna de la preferencia en `users`. */
    const COLUMNA = 'provider_order_total_from_afip_tickets_default';

    /**
     * El dueño del fixture, releído de la base.
     *
     * @return \App\Models\User
     */
    protected function dueno()
    {
        return User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
    }

    /**
     * Foto de la preferencia de TODOS los usuarios (id => valor), para comprobar que una corrida
     * rechazada no escribió nada.
     *
     * @return array<int,int>
     */
    protected function preferencias()
    {
        return DB::table('users')->orderBy('id')->pluck(self::COLUMNA, 'id')->map(function ($valor) {
            return (int) $valor;
        })->all();
    }

    /**
     * Foto de la bandera de todas las compras (id => valor).
     *
     * @return array<int,mixed>
     */
    protected function banderas_de_las_compras()
    {
        return DB::table('provider_orders')->orderBy('id')->pluck('total_from_provider_order_afip_tickets', 'id')->all();
    }

    /**
     * Crea un usuario de prueba (se revierte con la transacción del test).
     *
     * @param  string    $email
     * @param  int|null  $owner_id null = otro dueño; un id = empleado de ese dueño.
     * @return \App\Models\User
     */
    protected function crear_usuario($email, $owner_id = null)
    {
        return User::create([
            'name'     => 'zz Usuario del comando de total de facturas',
            'email'    => $email,
            'password' => bcrypt('secreto-de-prueba'),
            'owner_id' => $owner_id,
        ]);
    }

    /**
     * Corre el comando y devuelve código de salida y texto.
     *
     * @param  array<string,string>  $argumentos
     * @return array{0:int,1:string}
     */
    protected function correr($argumentos = [])
    {
        $codigo = Artisan::call(self::COMANDO, $argumentos);

        return [$codigo, Artisan::output()];
    }

    /**
     * CA7 — sin argumento: sale con 1, pide el id del dueño y no escribe nada.
     *
     * @test
     */
    public function test_sin_argumento_no_hace_nada()
    {
        $antes = $this->preferencias();

        list($codigo, $salida) = $this->correr();

        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('dueño', $salida, 'El mensaje tiene que pedir el id del dueño.');
        $this->assertSame($antes, $this->preferencias(), 'Ninguna fila de users cambia.');
    }

    /**
     * Argumentos que no son el id de ningún usuario.
     *
     * @return array<string,array<int,string>>
     */
    public function argumentos_invalidos()
    {
        return [
            'texto'          => ['abc'],
            'cero'           => ['0'],
            'id inexistente' => ['999999999'],
        ];
    }

    /**
     * CA7 — un argumento que no es un id existente: sale con 1 y no escribe nada.
     *
     * @dataProvider argumentos_invalidos
     * @test
     *
     * @param  string  $argumento
     */
    public function test_un_argumento_invalido_no_hace_nada($argumento)
    {
        $antes = $this->preferencias();

        list($codigo) = $this->correr(['user_id' => $argumento]);

        $this->assertSame(1, $codigo);
        $this->assertSame($antes, $this->preferencias(), 'Ninguna fila de users cambia.');
    }

    /**
     * CA7 — con el id de un empleado: sale con 1 y no toca ni al empleado ni a su dueño.
     *
     * @test
     */
    public function test_con_el_id_de_un_empleado_no_hace_nada()
    {
        $empleado = $this->crear_usuario('zz-empleado-comando-total@example.test', $this->dueno()->id);

        $antes = $this->preferencias();

        list($codigo) = $this->correr(['user_id' => (string) $empleado->id]);

        $this->assertSame(1, $codigo);
        $this->assertSame($antes, $this->preferencias(), 'Ni el empleado ni su dueño cambian.');
    }

    /**
     * CA7 — con el id del dueño: sale con 0, le prende la preferencia sólo a él y no cambia ninguna
     * compra.
     *
     * @test
     */
    public function test_con_el_id_del_dueno_la_prende_solo_a_el()
    {
        $dueno = $this->dueno();

        $otro_dueno = $this->crear_usuario('zz-otro-dueno-comando-total@example.test');

        $antes = $this->preferencias();

        $this->assertSame(0, $antes[$dueno->id], 'Punto de partida: apagada.');

        $banderas = $this->banderas_de_las_compras();

        list($codigo) = $this->correr(['user_id' => (string) $dueno->id]);

        $this->assertSame(0, $codigo);

        $esperado = $antes;
        $esperado[$dueno->id] = 1;

        $this->assertSame($esperado, $this->preferencias(), 'Cambia sólo la fila del dueño pedido.');
        $this->assertSame(0, $this->preferencias()[$otro_dueno->id], 'Otro dueño sigue en 0.');
        $this->assertSame($banderas, $this->banderas_de_las_compras(), 'Ninguna compra cambia de bandera.');
    }

    /**
     * CA7 — la segunda corrida con el mismo id sale con 0, avisa que ya estaba y no la apaga.
     *
     * @test
     */
    public function test_la_segunda_corrida_avisa_que_ya_estaba()
    {
        $dueno = $this->dueno();

        list($codigo) = $this->correr(['user_id' => (string) $dueno->id]);

        $this->assertSame(0, $codigo);

        list($codigo, $salida) = $this->correr(['user_id' => (string) $dueno->id]);

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('ya estaba', $salida);
        $this->assertSame(1, $this->preferencias()[$dueno->id]);
    }
}
