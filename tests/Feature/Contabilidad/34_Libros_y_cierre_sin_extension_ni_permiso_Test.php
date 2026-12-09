<?php

namespace Tests\Feature\Contabilidad;

use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad (b2), CA19 y CA20 - quien no tiene la extension no ve ni sufre cambios, quien la tiene necesita
 * el permiso correcto, el TXT viejo de ARCA (regimen de informacion) sigue igual y las tablas nuevas estan
 * clasificadas en el reset de datos del negocio.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Libros_y_cierre_sin_extension_ni_permiso_Test extends LibrosYCierreTestCase
{
    /** Mensaje del 403 por falta de permiso (el mismo que usa b1). */
    const MENSAJE_SIN_PERMISO = 'No tenés permiso para esta acción de Contabilidad.';

    /**
     * Los doce endpoints nuevos como [metodo, ruta, necesita editar].
     *
     * @return array
     */
    protected function endpoints_nuevos()
    {
        return [
            ['GET', 'libro-iva/ventas?mes=2030-06', false],
            ['GET', 'libro-iva/compras?mes=2030-06', false],
            ['GET', 'libro-iva/ventas/txt?mes=2030-06&archivo=comprobantes', false],
            ['GET', 'libro-iva/compras/txt?mes=2030-06&archivo=alicuotas', false],
            ['GET', 'posicion-iva?mes=2030-06', false],
            ['GET', 'estado-de-resultados?desde=2030-06-01&hasta=2030-12-31', false],
            ['GET', 'balance?fecha=2030-12-31', false],
            ['GET', 'ejercicios', false],
            ['GET', 'ejercicios/1/vista-previa', false],
            ['PUT', 'libro-iva/compras/documento', true],
            ['PUT', 'ejercicios/1', true],
            ['POST', 'ejercicios/1/cerrar', true],
            ['POST', 'ejercicios/1/reabrir', true],
        ];
    }

    /**
     * Llama a un endpoint nuevo por su metodo, con cuerpo vacio y pidiendo JSON.
     *
     * @param string $metodo
     * @param string $ruta
     * @return \Illuminate\Testing\TestResponse
     */
    protected function llamar($metodo, $ruta)
    {
        return $this->json($metodo, 'api/contabilidad/'.$ruta, []);
    }

    /**
     * CA19: sin la extension `contabilidad` todos los endpoints nuevos contestan 403 (los de lectura, los de
     * escritura y los TXT).
     *
     * @group contabilidad
     * @test
     */
    public function test_endpoints_403_sin_extension()
    {
        $this->quitar_extension_contabilidad();

        foreach ($this->endpoints_nuevos() as $endpoint) {

            $respuesta = $this->llamar($endpoint[0], $endpoint[1]);

            $this->assertSame(403, $respuesta->getStatusCode(), $endpoint[0].' '.$endpoint[1].' sin la extension tiene que dar 403.');
        }
    }

    /**
     * CA19: con la extension pero sin `contabilidad.index` todo da 403 con el mensaje de permiso; con solo
     * `index` se lee pero no se escribe (completar, editar fechas, cerrar y reabrir piden `editar`).
     *
     * @group contabilidad
     * @test
     */
    public function test_403_sin_permiso()
    {
        $this->activar_contabilidad();

        $sin_permisos = $this->crear_empleado([]);

        $this->actuar_como($sin_permisos);

        foreach ($this->endpoints_nuevos() as $endpoint) {

            $respuesta = $this->llamar($endpoint[0], $endpoint[1]);

            $this->assertSame(403, $respuesta->getStatusCode(), $endpoint[0].' '.$endpoint[1].' sin permisos tiene que dar 403.');
            $this->assertSame(self::MENSAJE_SIN_PERMISO, $respuesta->json('message'), $endpoint[0].' '.$endpoint[1].': mensaje del 403.');
        }

        $this->volver_al_duenio();

        $solo_lectura = $this->crear_empleado(['contabilidad.index']);

        $this->actuar_como($solo_lectura);

        foreach ($this->endpoints_nuevos() as $endpoint) {

            if (!$endpoint[2]) {
                continue;
            }

            $respuesta = $this->llamar($endpoint[0], $endpoint[1]);

            $this->assertSame(403, $respuesta->getStatusCode(), $endpoint[0].' '.$endpoint[1].' con solo lectura tiene que dar 403.');
        }

        /* Con solo `index` las lecturas funcionan. */
        $this->getJson('api/contabilidad/ejercicios')->assertStatus(200);
        $this->getJson('api/contabilidad/libro-iva/ventas?mes=2030-06')->assertStatus(200);
        $this->getJson('api/contabilidad/balance?fecha=2030-06-30')->assertStatus(200);
    }

    /**
     * CA19: el TXT viejo del regimen de informacion (`afip-txt`) no cambia por tener o no la extension y
     * sigue siendo el de siempre: fechado por `created_at` (01/06/2030), no por la fecha de emision del
     * comprobante (10/06/2030) como el libro nuevo.
     *
     * @group contabilidad
     * @test
     */
    public function test_txt_viejo_identico()
    {
        $this->escenario_de_ventas_de_junio();

        $this->volver_al_duenio();

        $con_extension = $this->get('afip-txt/2030-06/2030-06');

        $con_extension->assertStatus(200);

        $texto_con_extension = $this->cuerpo_de_descarga($con_extension);

        $this->assertNotSame('', $texto_con_extension, 'Precondicion: el TXT viejo trae comprobantes del mes.');
        $this->assertStringStartsWith('20300601', $texto_con_extension, 'El TXT viejo se fecha por created_at.');

        $this->quitar_extension_contabilidad();

        $sin_extension = $this->get('afip-txt/2030-06/2030-06');

        $sin_extension->assertStatus(200);

        $this->assertSame($texto_con_extension, $this->cuerpo_de_descarga($sin_extension), 'El TXT viejo da lo mismo con y sin la extension.');

        $alicuotas_sin = $this->cuerpo_de_descarga($this->get('afip-txt-alicuotas/2030-06/2030-06')->assertStatus(200));

        $this->dar_extension_contabilidad();

        $alicuotas_con = $this->cuerpo_de_descarga($this->get('afip-txt-alicuotas/2030-06/2030-06')->assertStatus(200));

        $this->assertSame($alicuotas_sin, $alicuotas_con, 'El TXT viejo de alicuotas tampoco cambia.');
    }

    /**
     * CA20: las tres tablas nuevas existen y estan clasificadas en el reset de datos del negocio: se vacian
     * (son datos contables del negocio, como los asientos) y no figuran como configuracion ni de sistema.
     *
     * @group contabilidad
     * @test
     */
    public function test_tablas_nuevas_clasificadas_en_el_reset()
    {
        $tablas = ['accounting_fiscal_years', 'accounting_period_logs', 'accounting_vat_book_documents'];

        foreach ($tablas as $tabla) {

            $this->assertTrue(Schema::hasTable($tabla), 'Falta la tabla '.$tabla.' (migracion).');
            $this->assertContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, $tabla.' se vacia en el reset.');
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
            $this->assertTrue(Schema::hasColumn($tabla, 'user_id'), $tabla.' guarda el dueño.');
        }
    }

    /**
     * Roles nuevos del plan: el resultado del ejercicio (3.3) y los resultados no asignados (3.2) tienen su
     * rol para que el cierre los encuentre; un dueño ya activado los obtiene solo, sin seeder.
     *
     * @group contabilidad
     * @test
     */
    public function test_roles_nuevos_del_cierre()
    {
        $this->activar_contabilidad();

        $roles = $this->getJson('api/contabilidad/roles')->assertStatus(200)->json('models');

        $cuentas = [];

        foreach ($roles as $rol) {
            $cuentas[$rol['role']][] = (int) $rol['accounting_account_id'];
        }

        $this->assertArrayHasKey('fiscal_year_result', $cuentas, 'Existe el rol fiscal_year_result.');
        $this->assertArrayHasKey('retained_earnings', $cuentas, 'Existe el rol retained_earnings.');
        $this->assertSame([$this->cuenta_id('3.3')], $cuentas['fiscal_year_result'], 'fiscal_year_result es 3.3 Resultado del ejercicio.');
        $this->assertSame([$this->cuenta_id('3.2')], $cuentas['retained_earnings'], 'retained_earnings es 3.2 Resultados no asignados.');
    }
}
