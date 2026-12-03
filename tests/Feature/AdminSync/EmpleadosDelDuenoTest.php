<?php

namespace Tests\Feature\AdminSync;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-empleados (3/12/2026) — CA11: `GET api/admin-sync/employees` devuelve SÓLO los
 * empleados del dueño de la instancia y avisa que filtró con la marca `filtrado_por_dueno`.
 *
 * 🔴 QUÉ PROTEGE ESTE ARCHIVO. Antes la ruta traía los empleados de TODOS los comercios de una base
 * compartida (`whereNotNull('owner_id')` sin más). El admin ahora sincroniza esa lista cada hora para
 * saber qué teléfonos son de empleados que pueden hablar con el asistente: si aplicara los empleados
 * de otro comercio, le abriría el asistente de un negocio a gente de otro. Por eso el admin nuevo
 * EXIGE `filtrado_por_dueno === true` (estricto) y no escribe nada si falta o es false; y por eso acá
 * se fija cuándo vale true y cuándo false:
 *
 *  - la instancia resuelve a su dueño (USER_ID, o un único dueño en la base): filtra y manda `true`;
 *  - no se puede resolver (varios dueños y sin USER_ID): mantiene lo de siempre y manda `false`.
 *
 * El campo es aditivo: `models[]` conserva su forma (`id`, `name`, `phone`).
 *
 * IMPORTANTE: código compatible con PHP 7.4 (el de empresa-api).
 *
 * @group admin-sync
 * @group asistente-empleados
 */
class EmpleadosDelDuenoTest extends EmpresaTestCase
{
    /** Ruta del contrato con admin-api. */
    const RUTA = 'api/admin-sync/employees';

    /** Clave de admin de la instancia, mandada en el header. */
    const CLAVE = 'clave-de-admin-del-test-de-empleados';

    /** @var User Primer dueño de la escena. */
    protected $dueno_uno;

    /** @var User Segundo dueño de la escena (otro comercio de la misma base). */
    protected $dueno_dos;

    /** @var User Empleado del primer dueño. */
    protected $empleado_uno;

    /** @var User Empleado del segundo dueño. */
    protected $empleado_dos;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.admin_api.api_key' => self::CLAVE]);
        $this->withHeader('X-Admin-Api-Key', self::CLAVE);

        // Dos comercios en la misma base, cada uno con su empleado y su teléfono.
        $this->dueno_uno = $this->crear_dueno('Comercio uno');
        $this->dueno_dos = $this->crear_dueno('Comercio dos');

        $this->empleado_uno = $this->crear_empleado($this->dueno_uno, 'Empleado del uno', '3411111111');
        $this->empleado_dos = $this->crear_empleado($this->dueno_dos, 'Empleado del dos', '3412222222');
    }

    /**
     * Un dueño (sin owner_id).
     *
     * @param  string  $nombre
     * @return \App\Models\User
     */
    protected function crear_dueno($nombre)
    {
        return User::create([
            'name'         => $nombre,
            'company_name' => $nombre,
            'email'        => 'empleados-dueno-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
    }

    /**
     * Un empleado del dueño dado.
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $nombre
     * @param  string  $telefono
     * @return \App\Models\User
     */
    protected function crear_empleado($dueno, $nombre, $telefono)
    {
        return User::create([
            'name'     => $nombre,
            'phone'    => $telefono,
            'email'    => 'empleados-emp-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $dueno->id,
        ]);
    }

    /**
     * Los ids de `models[]` de una respuesta, como enteros.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return array<int, int>
     */
    protected function ids_de($respuesta)
    {
        $ids = [];

        foreach ($respuesta->json('models') as $fila) {
            $ids[] = (int) $fila['id'];
        }

        return $ids;
    }

    /**
     * CA11 — con el dueño de la instancia resuelto por USER_ID: sólo trae a SUS empleados (ni los del
     * otro comercio ni los de la ferretería del fixture), con su forma de siempre y la marca `true`.
     *
     * @test
     */
    public function test_filtra_por_el_dueno_de_la_instancia_con_marca()
    {
        config(['app.USER_ID' => $this->dueno_uno->id]);

        $respuesta = $this->getJson(self::RUTA)->assertStatus(200);

        $this->assertSame([(int) $this->empleado_uno->id], $this->ids_de($respuesta), 'Sólo el empleado del dueño de la instancia.');

        // La forma de cada fila no cambia: id, name y phone.
        $this->assertSame(
            ['id' => (int) $this->empleado_uno->id, 'name' => 'Empleado del uno', 'phone' => '3411111111'],
            $respuesta->json('models.0')
        );

        $this->assertSame(true, $respuesta->json('filtrado_por_dueno'), 'La marca es el booleano true (el admin la compara estricta).');
    }

    /**
     * CA11 — sin USER_ID y con varios dueños en la base no se sabe cuál es el de la instancia: se
     * mantiene el comportamiento de antes (todos los empleados) y la marca dice `false`, para que el
     * admin no aplique esa lista en el sync automático.
     *
     * @test
     */
    public function test_sin_user_id_dos_duenos_marca_false()
    {
        config(['app.USER_ID' => null]);

        $respuesta = $this->getJson(self::RUTA)->assertStatus(200);

        $ids = $this->ids_de($respuesta);

        $this->assertContains((int) $this->empleado_uno->id, $ids, 'Como hoy: trae los empleados de todos.');
        $this->assertContains((int) $this->empleado_dos->id, $ids, 'Como hoy: trae los empleados de todos.');

        $this->assertSame(false, $respuesta->json('filtrado_por_dueno'), 'No se pudo resolver el dueño: la marca es false.');
    }

    /**
     * CA11 — con UN solo dueño en la base y sin USER_ID, el dueño se resuelve solo: filtra por él y
     * manda `true`.
     *
     * La base de testing tiene varios dueños (el fixture de la ferretería, y las tablas tienen claves
     * foráneas que impiden borrarlos), así que los demás dueños se convierten en usuarios de este
     * dueño DENTRO de la transacción del test (se revierte sola): queda un único usuario sin
     * `owner_id`. El empleado del otro comercio sigue colgado de SU dueño y por eso no tiene que salir.
     *
     * @test
     */
    public function test_un_solo_dueno_sin_user_id_marca_true()
    {
        config(['app.USER_ID' => null]);

        DB::table('users')
            ->whereNull('owner_id')
            ->where('id', '<>', $this->dueno_uno->id)
            ->update(['owner_id' => $this->dueno_uno->id]);

        $this->assertSame(1, User::whereNull('owner_id')->count(), 'Quedó un único dueño en la base.');

        $respuesta = $this->getJson(self::RUTA)->assertStatus(200);

        $esperados = User::where('owner_id', $this->dueno_uno->id)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $ids = $this->ids_de($respuesta);

        sort($esperados);
        sort($ids);

        $this->assertSame($esperados, $ids, 'Con un solo dueño: sólo lo que cuelga de él.');
        $this->assertContains((int) $this->empleado_uno->id, $ids);
        $this->assertNotContains((int) $this->empleado_dos->id, $ids, 'El empleado del otro comercio (colgado de otro usuario) no sale.');

        $this->assertSame(true, $respuesta->json('filtrado_por_dueno'));
    }
}
