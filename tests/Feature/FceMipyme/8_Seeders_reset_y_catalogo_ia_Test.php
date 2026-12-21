<?php

namespace Tests\Feature\FceMipyme;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as CatalogoIa;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\ExtencionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - CA16: la extension `fce_mipyme` cumple la regla del repo
 * (seeder general mas standalone idempotente, padron de descripciones de 102), las dos tablas nuevas estan
 * clasificadas en el reset de datos de negocio y `fce_trackings` esta excluida de la escritura del asistente de IA.
 * Tambien fija el esquema de las tablas (PLAN §2.2): sin foreign keys, un unico unique de una columna int e
 * indices de nombre corto.
 *
 * Los tres tests de conteo del padron (101 a 102) se actualizan en este mismo commit:
 * `Extenciones/2_...`, `Contabilidad/18_...` y `FormulasProduccion/9_...`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Seeders_reset_y_catalogo_ia_Test extends FceMipymeTestCase
{
    /** Parte de una base de produccion "vieja": sin la extension. */
    protected $con_extension_fce = false;

    /**
     * Corre un seeder por Artisan, como en produccion (`php artisan db:seed --class=...`).
     *
     * @param string $clase
     * @return void
     */
    protected function sembrar($clase)
    {
        Artisan::call('db:seed', ['--class' => $clase]);
    }

    /**
     * CA16: el seeder standalone crea la extension una sola vez (dos corridas = 1 fila) con nombre, modulo y
     * descripcion; el seeder general y el padron la incluyen.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_extension_idempotente()
    {
        $this->assertStringContainsString(
            "'fce_mipyme'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug fce_mipyme.'
        );

        $entrada = null;

        foreach (ExtencionEmpresaDescriptionSeeder::padron() as $fila) {

            if ($fila['slug'] === 'fce_mipyme') {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padron de descripciones tiene que traer fce_mipyme.');
        $this->assertNotEmpty($entrada['description'], 'La extension lleva descripcion.');
        $this->assertSame('Ventas y comprobantes', $entrada['modulo']);
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extension esta vigente.');
        $this->assertCount(109, ExtencionEmpresaDescriptionSeeder::padron(), 'El padron suma fce_mipyme, aviso_precio_compras y bienes_de_uso y centros_de_costo e importaciones y multiempresa (101 a 108) y nota_credito_proveedor_a_compra (109).');

        /* Precondicion armada dentro de la transaccion: una base que todavia no la tiene. */
        ExtencionEmpresa::where('slug', 'fce_mipyme')->delete();

        $this->assertSame(0, ExtencionEmpresa::where('slug', 'fce_mipyme')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionFceMipymeSeeder');
        $this->sembrar('ExtencionFceMipymeSeeder');

        $extensiones = ExtencionEmpresa::where('slug', 'fce_mipyme')->get();

        $this->assertCount(1, $extensiones, 'Dos corridas dejan UNA extension.');
        $this->assertSame('Facturas de crédito MiPyME', $extensiones[0]->name);
        $this->assertSame('Ventas y comprobantes', $extensiones[0]->modulo);
        $this->assertNotEmpty($extensiones[0]->description, 'La extension lleva descripcion en la base.');
        $this->assertSame(0, DB::table('extencion_empresa_user')->where('extencion_empresa_id', $extensiones[0]->id)->count(), 'El seeder crea la fila del catalogo, no la asigna a ningun comercio.');
    }

    /**
     * CA16: las dos tablas nuevas son datos de negocio: el reset las vacia (y la guarda de clasificacion de tablas,
     * que corre sobre la base migrada, las ve clasificadas).
     *
     * @group fce_mipyme
     * @test
     */
    public function test_las_tablas_del_seguimiento_se_vacian_en_el_reset()
    {
        $this->assertContains('fce_trackings', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, 'fce_trackings se vacia en el reset.');
        $this->assertContains('fce_tracking_events', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, 'fce_tracking_events se vacia en el reset.');

        $this->assertTrue(Schema::hasTable('fce_trackings'), 'La tabla esta migrada.');
        $this->assertTrue(Schema::hasTable('fce_tracking_events'), 'La tabla esta migrada.');
    }

    /**
     * CA16: `fce_trackings` esta en las EXCLUIDAS del catalogo de escritura del asistente de IA, con un motivo
     * (las filas nacen solas de cada factura autorizada y el estado lo registra el usuario mirando ARCA).
     *
     * @group fce_mipyme
     * @test
     */
    public function test_el_seguimiento_esta_excluido_de_la_escritura_del_asistente()
    {
        $this->assertArrayHasKey('fce_trackings', CatalogoIa::EXCLUIDAS, 'fce_trackings tiene que estar en EXCLUIDAS.');
        $this->assertNotEmpty(CatalogoIa::EXCLUIDAS['fce_trackings'], 'La exclusion lleva su motivo.');
        $this->assertFalse(CatalogoIa::existe('fce_trackings'), 'El asistente no escribe seguimientos de FCE.');
        $this->assertArrayNotHasKey('fce_trackings', CatalogoIa::entidades());
        $this->assertSame([], CatalogoIa::entidades_sin_revisar(), 'Ninguna ruta de recurso queda sin revisar.');
    }

    /**
     * PLAN §2.2: columnas, indices y reglas de las migraciones (sin foreign keys, un unico unique de UNA columna
     * int, nombres de indice cortos) mas los modelos con `scopeWithAll`.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_esquema_de_las_tablas_nuevas()
    {
        $this->assertTrue(Schema::hasColumns('fce_trackings', [
            'id', 'user_id', 'afip_ticket_id', 'sale_id', 'client_id', 'acceptance_status', 'acceptance_status_date',
            'rejection_reason', 'transferred_to_agent', 'transferred_at', 'agent_name', 'payment_due_date',
            'payment_due_date_estimated', 'acceptance_deadline', 'manual_collected_at', 'notes', 'origin',
            'employee_id', 'created_at', 'updated_at',
        ]), 'Columnas de fce_trackings segun el plan.');

        $this->assertTrue(Schema::hasColumns('fce_tracking_events', [
            'id', 'user_id', 'fce_tracking_id', 'action', 'from_status', 'to_status', 'detail', 'employee_id',
            'created_at', 'updated_at',
        ]), 'Columnas de fce_tracking_events segun el plan.');

        $base = DB::connection()->getDatabaseName();

        $indices = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['fce_trackings', 'fce_tracking_events'])
            ->get();

        $por_nombre = [];

        foreach ($indices as $indice) {
            $por_nombre[$indice->TABLE_NAME.'.'.$indice->INDEX_NAME][] = $indice;
        }

        $this->assertArrayHasKey('fce_trackings.fcet_ticket_uq', $por_nombre, 'Unique del comprobante.');
        $this->assertCount(1, $por_nombre['fce_trackings.fcet_ticket_uq'], 'El unique es de UNA sola columna.');
        $this->assertSame('afip_ticket_id', $por_nombre['fce_trackings.fcet_ticket_uq'][0]->COLUMN_NAME);
        $this->assertSame(0, (int) $por_nombre['fce_trackings.fcet_ticket_uq'][0]->NON_UNIQUE, 'Es unique de verdad.');
        $this->assertArrayHasKey('fce_trackings.fcet_user_due_idx', $por_nombre, 'Indice por dueño y vencimiento.');
        $this->assertSame(['user_id', 'payment_due_date'], array_column($por_nombre['fce_trackings.fcet_user_due_idx'], 'COLUMN_NAME'));
        $this->assertArrayHasKey('fce_tracking_events.fcete_trk_idx', $por_nombre, 'Indice del historial por seguimiento.');

        /* Sin foreign keys en la base ni en el codigo de las migraciones. */
        $claves = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['fce_trackings', 'fce_tracking_events'])
            ->count();

        $this->assertSame(0, $claves, 'Las tablas no llevan foreign keys.');

        foreach (['2026_12_06_100000_create_fce_trackings_table.php', '2026_12_06_100100_create_fce_tracking_events_table.php'] as $archivo) {

            $ruta = database_path('migrations/'.$archivo);

            $this->assertFileExists($ruta);

            $fuente = file_get_contents($ruta);

            $this->assertDoesNotMatchRegularExpression('/->foreign\(|foreignId|constrained\(|->references\(/', $fuente, $archivo.' no usa claves foraneas.');
            $this->assertStringNotContainsString('Schema::table(', $fuente, $archivo.' solo crea tablas: no altera ninguna existente.');
        }

        $this->assertTrue(method_exists(\App\Models\FceTracking::class, 'scopeWithAll'), 'FceTracking declara scopeWithAll.');
        $this->assertTrue(method_exists(\App\Models\FceTrackingEvent::class, 'scopeWithAll'), 'FceTrackingEvent declara scopeWithAll.');
    }
}
