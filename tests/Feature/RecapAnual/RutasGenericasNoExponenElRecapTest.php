<?php

namespace Tests\Feature\RecapAnual;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Misión recap-anual-link, ronda 2: las rutas genéricas por `{model_name}` (search, global-search, search-from-modal,
 * update, delete, papelera) resuelven cualquier clase `App\Models\X` por nombre. `annual_recaps` no tiene `user_id`,
 * así que si existiera un modelo con ese nombre, esas rutas devolverían o tocarían los links de TODOS los dueños.
 *
 * Con un recap de cada dueño en la base, ni un empleado sin permisos ni el otro dueño pueden leer una `url` ni
 * cambiar o borrar la fila por esas rutas, en las variantes `annual_recap`, `AnnualRecap` y `annual-recap`.
 * Se mira el cuerpo de la respuesta y la base, no sólo el código HTTP.
 *
 * PHP 7.4: nada de sintaxis de PHP 8.
 */
class RutasGenericasNoExponenElRecapTest extends TestCase
{
    use DatabaseTransactions;

    /** Contraseña de los usuarios de prueba. */
    const PASSWORD = 'clave-de-testing-del-recap';

    /** Fragmento que delata un link de recap en cualquier cuerpo de respuesta. */
    const MARCA = 'SECRETO';

    /** @var User */
    protected $dueno;

    /** @var User */
    protected $otro_dueno;

    /** @var User */
    protected $empleado;

    /**
     * Dos dueños en la misma base, cada uno con su recap, y un empleado sin permisos del primero.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.FOR_USER' => 'empresa']);

        $this->dueno      = $this->crear('dueno-a');
        $this->otro_dueno = $this->crear('dueno-b');
        $this->empleado   = $this->crear('empleado', $this->dueno->id);
        config(['app.USER_ID' => $this->dueno->id]);

        foreach ([$this->dueno, $this->otro_dueno] as $i => $dueno) {
            DB::table('annual_recaps')->insert([
                'owner_id'      => $dueno->id,
                'year'          => 2026,
                'url'           => 'https://api-admin.comerciocity.com/' . 'recap/' . self::MARCA . 'DUENO' . $i,
                'viewed_at'     => null,
                'state_version' => 1,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        $this->withHeader('Referer', rtrim((string) config('app.url'), '/') . '/');
    }

    /**
     * @param  string   $prefijo
     * @param  int|null $owner_id
     * @return User
     */
    protected function crear($prefijo, $owner_id = null)
    {
        return User::create([
            'name'       => 'Usuario ' . $prefijo,
            'email'      => uniqid($prefijo . '-') . '@test.local',
            'password'   => bcrypt(self::PASSWORD),
            'doc_number' => (string) random_int(10000000000, 99999999999),
            'owner_id'   => $owner_id,
        ]);
    }

    /**
     * Foto de la tabla para comprobar que nada cambió ni se borró.
     *
     * @return array
     */
    protected function foto()
    {
        return DB::table('annual_recaps')->orderBy('id')->get()->map(function ($fila) {
            return (array) $fila;
        })->all();
    }

    /**
     * Usuarios que intentan: el empleado del primer dueño y el otro dueño.
     *
     * @return array
     */
    public function intrusos()
    {
        return [['empleado'], ['otro_dueno']];
    }

    /**
     * Cada ruta genérica, en cada variante del nombre, no devuelve ninguna url ni toca la fila.
     *
     * @dataProvider intrusos
     * @param  string $quien Propiedad de este test con el usuario que intenta.
     * @return void
     */
    public function test_las_rutas_genericas_no_exponen_ni_tocan_el_recap($quien)
    {
        $antes = $this->foto();
        $id    = $antes[0]['id'];

        foreach (['annual_recap', 'AnnualRecap', 'annual-recap'] as $nombre) {
            $pedidos = [
                ['POST', '/api/search/' . $nombre, []],
                ['POST', '/api/global-search/' . $nombre, ['query' => 'recap']],
                ['POST', '/api/search-from-modal/' . $nombre, ['query' => 'recap']],
                ['PUT', '/api/update/' . $nombre, ['models_id' => [$id], 'update_form' => ['url' => 'https://malo.test/x']]],
                ['PUT', '/api/delete/' . $nombre, ['models_id' => [$id]]],
                ['GET', '/api/papelera/' . $nombre, []],
            ];

            foreach ($pedidos as $pedido) {
                $this->app['auth']->forgetGuards();
                DB::table('users')->where('id', $this->{$quien}->id)->update(['session_id' => null, 'last_activity' => null]);
                $this->app['session']->forget(['auth_user', 'owner']);

                $respuesta = $this->actingAs($this->{$quien}->fresh(), 'web')
                    ->json($pedido[0], $pedido[1], $pedido[2]);

                $this->assertStringNotContainsString(
                    self::MARCA,
                    (string) $respuesta->getContent(),
                    $quien . ' ' . $pedido[0] . ' ' . $pedido[1] . ' devolvió un link de recap.'
                );
                $this->assertSame($antes, $this->foto(), $quien . ' ' . $pedido[0] . ' ' . $pedido[1] . ' cambió o borró la tabla.');
            }
        }
    }
}
