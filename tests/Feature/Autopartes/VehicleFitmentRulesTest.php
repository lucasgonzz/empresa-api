<?php

namespace Tests\Feature\Autopartes;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Http\Controllers\Helpers\VehicleFitmentHelper;
use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * CA2 y CA9 — reglas de coincidencia por versión (R1), herencia por equivalencias (R3) y «sirve para» (R4)
 * del helper único `VehicleFitmentHelper`, más la configuración `users.equivalences_share_vehicles`.
 *
 * Antes de implementar fallan por clase inexistente (VehicleFitmentHelper), tabla/columna inexistente
 * (vehicle_versions, article_reference_codes, vehicle_version_id, equivalences_share_vehicles).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class VehicleFitmentRulesTest extends AutopartesTestCase
{
    /** @var int Modelo Gol del comercio. */
    private $gol_id;

    /** @var int Versión 1.6 8V del Gol. */
    private $version_16_id;

    /** @var int Versión 1.4 del Gol. */
    private $version_14_id;

    /**
     * Arma el catálogo Volkswagen / Gol con dos versiones.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $brand_id = $this->make_brand('Volkswagen');
        $this->gol_id = $this->make_model($brand_id, 'Gol');
        $this->version_16_id = $this->make_version($this->gol_id, '1.6 8V');
        $this->version_14_id = $this->make_version($this->gol_id, '1.4');
    }

    /**
     * CA2 — P1: Gol 2008–2012 versión 1.6 8V; P2: Gol 2008–2012 todas; P3: Gol 2013–2015 todas.
     * Año 2010: con 1.6 8V → [P1, P2]; con 1.4 → [P2]; sin versión → [P1, P2]. Año 2014 sin versión → [P3].
     *
     * @return void
     */
    public function test_coincidencia_por_version(): void
    {
        $p1 = $this->make_article('P1 sólo 1.6 8V');
        $p2 = $this->make_article('P2 todas las versiones');
        $p3 = $this->make_article('P3 Gol 2013 a 2015');
        $this->add_fitment($p1->id, $this->gol_id, 2008, 2012, $this->version_16_id);
        $this->add_fitment($p2->id, $this->gol_id, 2008, 2012, VehicleFitmentHelper::VERSION_ALL);
        $this->add_fitment($p3->id, $this->gol_id, 2013, 2015);

        $this->assertSame(0, VehicleFitmentHelper::VERSION_ALL);
        $owner = $this->owner_id();

        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2010, $this->version_16_id));
        $this->assertSame([$p2->id], $this->fit_ids($owner, $this->gol_id, 2010, $this->version_14_id));
        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2010, null));
        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2010));
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2014, null));
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2014, $this->version_14_id));

        // La consulta R1 en sí devuelve las filas propias que coinciden (una por compatibilidad).
        $rows = VehicleFitmentHelper::fitments_query($owner, $this->gol_id, 2010, $this->version_14_id)->get();
        $this->assertSame([$p2->id], $this->sorted_ids($rows->pluck('article_id')->all()));

        // El mismo criterio aplicado sobre un Builder de artículos del comercio.
        $applied = VehicleFitmentHelper::apply_to_articles(
            Article::query()->where('user_id', $owner),
            $owner,
            $this->gol_id,
            2010,
            $this->version_16_id
        )->orderBy('id')->pluck('id')->all();
        $this->assertSame([$p1->id, $p2->id], array_map('intval', $applied));
    }

    /**
     * CA2 — los años desde y hasta son inclusivos; un año fuera del rango no coincide.
     *
     * @return void
     */
    public function test_extremos_de_anio_inclusivos(): void
    {
        $p1 = $this->make_article('P1 sólo 1.6 8V');
        $p2 = $this->make_article('P2 todas las versiones');
        $p3 = $this->make_article('P3 Gol 2013 a 2015');
        $this->add_fitment($p1->id, $this->gol_id, 2008, 2012, $this->version_16_id);
        $this->add_fitment($p2->id, $this->gol_id, 2008, 2012);
        $this->add_fitment($p3->id, $this->gol_id, 2013, 2015);
        $owner = $this->owner_id();

        $this->assertSame([], $this->fit_ids($owner, $this->gol_id, 2007));
        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2008));
        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2012));
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2013));
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2015));
        $this->assertSame([], $this->fit_ids($owner, $this->gol_id, 2016));
        // La versión 1.6 8V no deja pasar al P1 fuera de su rango de años.
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2013, $this->version_16_id));
        // Un modelo ajeno al comercio no devuelve nada.
        $other_owner = $this->make_other_owner();
        $other_brand = $this->make_brand('Marca de otro comercio', $other_owner->id);
        $this->assertSame([], $this->fit_ids($owner, $this->make_model($other_brand, 'Gol', $other_owner->id), 2010));
    }

    /**
     * Arma el escenario de CA9: A con vehículo propio y código 5U0 413 031; B con el mismo código sin vehículos;
     * C con el mismo código y vehículo propio (Palio); D equivalente sólo de B por «Z9» y sin vehículos.
     *
     * @return array [A, B, C, D] como artículos.
     */
    private function inheritance_scenario(): array
    {
        $palio_id = $this->make_model($this->make_brand('Fiat'), 'Palio');
        $a = $this->make_article('A 5U0 con Gol');
        $b = $this->make_article('B 5U0 sin vehículos');
        $c = $this->make_article('C 5U0 con Palio');
        $d = $this->make_article('D sólo por Z9');
        $this->add_code($a->id, '5U0 413 031');
        $this->add_code($b->id, '5U0413031');
        $this->add_code($b->id, 'Z9');
        $this->add_code($c->id, '5U0413031');
        $this->add_code($d->id, 'Z9');
        $this->add_fitment($a->id, $this->gol_id, 2008, 2012);
        $this->add_fitment($c->id, $palio_id, 2000, 2005);
        $this->palio_id = $palio_id;

        return [$a, $b, $c, $d];
    }

    /** @var int Modelo Palio creado por el escenario de herencia. */
    private $palio_id;

    /**
     * Apaga o enciende la herencia en la fila del comercio, como lo haría la configuración.
     *
     * @param bool $enabled
     * @return void
     */
    private function set_share(bool $enabled): void
    {
        DB::table('users')->where('id', $this->owner_id())->update(['equivalences_share_vehicles' => $enabled ? 1 : 0]);
    }

    /**
     * CA9 — Gol 2010: con la configuración encendida → [A, B]; apagada → [A]. La configuración se lee de la
     * fila del comercio y el parámetro $share la fuerza.
     *
     * @return void
     */
    public function test_herencia_por_equivalencias_encendida_y_apagada(): void
    {
        list($a, $b) = $this->inheritance_scenario();
        $owner = $this->owner_id();

        $this->set_share(true);
        $this->assertTrue(VehicleFitmentHelper::shares_vehicles_by_equivalence($owner));
        $this->assertSame([$a->id, $b->id], $this->fit_ids($owner, $this->gol_id, 2010));
        $applied = VehicleFitmentHelper::apply_to_articles(Article::query()->where('user_id', $owner), $owner, $this->gol_id, 2010)
            ->orderBy('id')->pluck('id')->all();
        $this->assertSame([$a->id, $b->id], array_map('intval', $applied));

        $this->set_share(false);
        $this->assertFalse(VehicleFitmentHelper::shares_vehicles_by_equivalence($owner));
        $this->assertSame([$a->id], $this->fit_ids($owner, $this->gol_id, 2010));
        $applied = VehicleFitmentHelper::apply_to_articles(Article::query()->where('user_id', $owner), $owner, $this->gol_id, 2010)
            ->orderBy('id')->pluck('id')->all();
        $this->assertSame([$a->id], array_map('intval', $applied));

        // El parámetro explícito pisa la configuración del comercio (caso unitario).
        $this->assertSame([$a->id, $b->id], $this->fit_ids($owner, $this->gol_id, 2010, null, true));
        $this->set_share(true);
        $this->assertSame([$a->id], $this->fit_ids($owner, $this->gol_id, 2010, null, false));
    }

    /**
     * CA9 — un artículo con compatibilidades propias (de cualquier vehículo) usa sólo las suyas, y lo heredado
     * no se vuelve a heredar: C nunca aparece para el Gol, D tampoco.
     *
     * @return void
     */
    public function test_con_propias_valen_solo_las_suyas_y_un_solo_nivel(): void
    {
        list($a, $b, $c, $d) = $this->inheritance_scenario();
        $owner = $this->owner_id();
        $this->set_share(true);

        $gol_ids = $this->fit_ids($owner, $this->gol_id, 2010);
        $this->assertSame([$a->id, $b->id], $gol_ids);
        $this->assertNotContains($c->id, $gol_ids, 'C tiene propias (Palio): no hereda el Gol de A.');
        $this->assertNotContains($d->id, $gol_ids, 'D es equivalente sólo de B, que no tiene propias: un solo nivel.');

        // Para el Palio 2003: C por sus propias y B por heredar de su equivalente C. A no (tiene propias del Gol).
        $palio_ids = $this->fit_ids($owner, $this->palio_id, 2003);
        $this->assertSame([$b->id, $c->id], $palio_ids);
        $this->assertNotContains($d->id, $palio_ids);
    }

    /**
     * CA9 — «sirve para» de B devuelve lo de sus equivalentes con la marca de dónde viene; con la configuración
     * apagada, nada. Lo heredado se deduplica y D (un solo nivel) no hereda nada.
     *
     * @return void
     */
    public function test_article_fitments_marca_lo_heredado(): void
    {
        list($a, $b, $c, $d) = $this->inheritance_scenario();
        $owner = $this->owner_id();
        $this->set_share(true);

        $own = VehicleFitmentHelper::article_fitments($owner, $a->id);
        $this->assertCount(1, $own);
        $this->assertSame(
            ['brand' => 'Volkswagen', 'model' => 'Gol', 'version' => null, 'year_from' => 2008, 'year_to' => 2012, 'observation' => null, 'inherited_from_article_id' => null],
            $this->normalize_fitment($own[0])
        );

        $inherited = VehicleFitmentHelper::article_fitments($owner, $b->id);
        $by_model = [];
        foreach ($inherited as $fitment) {
            $by_model[$fitment['model']] = $this->normalize_fitment($fitment);
        }
        ksort($by_model);
        $this->assertSame(['Gol', 'Palio'], array_keys($by_model));
        $this->assertSame($a->id, $by_model['Gol']['inherited_from_article_id']);
        $this->assertSame(2008, $by_model['Gol']['year_from']);
        $this->assertSame(2012, $by_model['Gol']['year_to']);
        $this->assertSame($c->id, $by_model['Palio']['inherited_from_article_id']);
        $this->assertSame('Fiat', $by_model['Palio']['brand']);

        // C tiene propias: sólo las suyas. D es equivalente de B, que no tiene propias: nada.
        $c_fitments = VehicleFitmentHelper::article_fitments($owner, $c->id);
        $this->assertCount(1, $c_fitments);
        $this->assertNull($c_fitments[0]['inherited_from_article_id']);
        $this->assertSame([], VehicleFitmentHelper::article_fitments($owner, $d->id));

        $this->set_share(false);
        $this->assertSame([], VehicleFitmentHelper::article_fitments($owner, $b->id));
        $this->assertCount(1, VehicleFitmentHelper::article_fitments($owner, $a->id));
    }

    /**
     * R4 — si dos equivalentes aportan el mismo vehículo (mismo modelo, versión y años) aparece una sola vez,
     * y la versión se devuelve con su nombre.
     *
     * @return void
     */
    public function test_article_fitments_deduplica_lo_heredado_y_nombra_la_version(): void
    {
        $owner = $this->owner_id();
        $this->set_share(true);
        $target = $this->make_article('Heredero sin vehículos');
        $first = $this->make_article('Equivalente uno');
        $second = $this->make_article('Equivalente dos');
        foreach ([$target, $first, $second] as $article) {
            $this->add_code($article->id, 'DUP-77');
        }
        $this->add_fitment($first->id, $this->gol_id, 2008, 2012, $this->version_16_id, 'Motor 1.6');
        $this->add_fitment($second->id, $this->gol_id, 2008, 2012, $this->version_16_id, 'Motor 1.6');

        $fitments = VehicleFitmentHelper::article_fitments($owner, $target->id);
        $this->assertCount(1, $fitments, 'Dos equivalentes con el mismo vehículo se muestran una sola vez.');
        $this->assertSame('1.6 8V', $fitments[0]['version']);
        $this->assertContains($fitments[0]['inherited_from_article_id'], [$first->id, $second->id]);
    }

    /**
     * CA9 — la configuración se guarda por PUT /api/user/{id} sólo si quien guarda es el dueño; un empleado
     * no la cambia (ni al encender ni al apagar) y un request sin la clave tampoco.
     *
     * @return void
     */
    public function test_solo_el_duenio_cambia_la_configuracion(): void
    {
        $owner = $this->owner;
        $stored = function () use ($owner) {
            return (int) DB::table('users')->where('id', $owner->id)->value('equivalences_share_vehicles');
        };

        $this->assertSame(1, $stored(), 'Por defecto la herencia está encendida.');

        $this->putJson('/api/user/' . $owner->id, $this->profile_payload($owner, ['equivalences_share_vehicles' => 0]))->assertOk();
        $this->assertSame(0, $stored());

        // Un request sin la clave no la cambia.
        $this->putJson('/api/user/' . $owner->id, $this->profile_payload($owner))->assertOk();
        $this->assertSame(0, $stored());

        $this->putJson('/api/user/' . $owner->id, $this->profile_payload($owner, ['equivalences_share_vehicles' => 1]))->assertOk();
        $this->assertSame(1, $stored());

        // Un empleado del comercio guarda su propio formulario: no toca la opción del dueño.
        $employee = User::create([
            'name' => 'Empleado de autopartes', 'email' => 'empleado-autopartes@example.test',
            'password' => bcrypt('secreto-de-prueba'), 'owner_id' => $owner->id, 'admin_access' => 1,
        ]);
        $this->actingAs($employee, 'web');
        $this->putJson('/api/user/' . $employee->id, $this->profile_payload($employee, ['equivalences_share_vehicles' => 0]))->assertOk();
        $this->assertSame(1, $stored(), 'El empleado no apaga la opción del dueño.');

        DB::table('users')->where('id', $owner->id)->update(['equivalences_share_vehicles' => 0]);
        $this->putJson('/api/user/' . $employee->id, $this->profile_payload($employee, ['equivalences_share_vehicles' => 1]))->assertOk();
        $this->assertSame(0, $stored(), 'El empleado tampoco la enciende.');
    }

    /**
     * El cambio de la opción queda en el registro de cambios del perfil con su etiqueta.
     *
     * @return void
     */
    public function test_el_cambio_queda_en_el_registro_de_cambios(): void
    {
        $owner = User::find($this->owner_id());
        $before = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($owner);
        $owner->equivalences_share_vehicles = 0;
        $after = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($owner);

        $lines = UserProfileChangeDescriptionHelper::build_change_descriptions($before, $after, null, null);
        $found = null;
        foreach ($lines as $line) {
            if (strpos($line, 'Las equivalencias comparten los vehículos compatibles') !== false) {
                $found = $line;
            }
        }
        $this->assertNotNull($found, 'El cambio tiene que figurar en el registro. Líneas: ' . json_encode($lines));
        $this->assertStringContainsString('de sí a no', $found);
    }

    /**
     * Ids de los artículos que sirven para un vehículo, como enteros y en el orden que devuelve el helper.
     *
     * @param mixed ...$arguments Los mismos argumentos de VehicleFitmentHelper::article_ids().
     * @return array
     */
    private function fit_ids(...$arguments): array
    {
        return array_map('intval', VehicleFitmentHelper::article_ids(...$arguments));
    }

    /**
     * Payload del formulario de perfil: el modelo entero más los cambios, sin la opción nueva salvo que se pida.
     *
     * @param User $user
     * @param array $changes
     * @return array
     */
    private function profile_payload(User $user, array $changes = []): array
    {
        $payload = User::find($user->id)->toArray();
        unset($payload['equivalences_share_vehicles']);

        return array_merge($payload, $changes);
    }

    /**
     * Deja la fila de «sirve para» con las claves del contrato en un orden fijo y tipos estrictos.
     *
     * @param array $fitment
     * @return array
     */
    private function normalize_fitment(array $fitment): array
    {
        return [
            'brand' => $fitment['brand'],
            'model' => $fitment['model'],
            'version' => $fitment['version'],
            'year_from' => (int) $fitment['year_from'],
            'year_to' => (int) $fitment['year_to'],
            'observation' => $fitment['observation'],
            'inherited_from_article_id' => $fitment['inherited_from_article_id'] === null ? null : (int) $fitment['inherited_from_article_id'],
        ];
    }
}
