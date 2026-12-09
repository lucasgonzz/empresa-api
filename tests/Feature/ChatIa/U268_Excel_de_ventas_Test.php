<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\LinkDePdfIaHelper;
use App\Models\Address;
use App\Models\AiArchivo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261208, unidad U268 (I4, alta) — la herramienta `exportar_ventas_excel`: el listado de ventas de un
 * período en Excel, armado por el SERVIDOR.
 *
 * 🔴 EL CASO REAL (San Blas): una empleada pidió el listado de 181 ventas; el asistente preguntó el formato, después el período y
 * ofreció «una tabla acá en el chat». No existía una herramienta de Excel de ventas: sólo `exportar_excel` (el modelo manda las filas,
 * con un tope de 1000) y `exportar_articulos_excel`.
 *
 * Contrato (CA10 del PLAN):
 *  - `exportar_ventas_excel` (desde, hasta obligatorios) arma el .xlsx con EL MISMO conjunto de ventas que `consultar_resumen_de_ventas`
 *    (número, fecha, cliente, sucursal, cargó, total, cuenta corriente, facturada) y devuelve `link`, `ventas`, `total`, `desde`, `hasta`.
 *  - Igual que la pantalla de Ventas, sólo el dueño o un administrador exporta: un empleado recibe EXACTAMENTE
 *    «Solo el dueño o un administrador puede exportar las ventas a Excel.».
 *  - El prompt manda un listado de más de 30 ventas DIRECTO a Excel, sin preguntar el formato.
 *
 * El archivo se guarda en un disco falso y se lee de vuelta con PhpSpreadsheet. Nada sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U268_Excel_de_ventas_Test extends EmpresaTestCase
{
    /** El nombre de la herramienta nueva. */
    const HERRAMIENTA = 'exportar_ventas_excel';

    /** Primer día del período de las ventas fijas del test. */
    const DESDE = '2026-12-01';

    /** Último día del período de las ventas fijas del test. */
    const HASTA = '2026-12-07';

    /** Mensaje exacto de la pantalla de Ventas para quien no puede exportar. */
    const MENSAJE_SIN_PERMISO = 'Solo el dueño o un administrador puede exportar las ventas a Excel.';

    /** @var User El dueño autenticado del fixture. */
    protected $dueno;

    /** @var float El total de las 35 ventas del período (conocido de antemano). */
    protected $total_esperado = 0.0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u268',
            'broadcasting.default'       => 'null',
        ]);

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        $this->dueno = auth()->user();

        // El link del Excel sale con la dirección pública de la API del dueño: sin ella la herramienta se niega (a propósito).
        User::where('id', $this->dueno->id)->update(['api_url' => 'https://api-test.comerciocity.com']);

        $this->dueno = $this->dueno->fresh();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->cargar_las_35_ventas();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * 35 ventas del 01/12 al 07/12 (5 por día) repartidas en dos sucursales y cargadas por el dueño y por una empleada, con totales
     * conocidos: la venta i vale 1000 + 10 × i. Guarda la suma en `total_esperado`.
     *
     * @return void
     */
    protected function cargar_las_35_ventas()
    {
        $centro = Address::create(['street' => 'Sucursal Centro U268', 'user_id' => $this->dueno->id]);
        $norte  = Address::create(['street' => 'Sucursal Norte U268', 'user_id' => $this->dueno->id]);

        $empleada = User::create([
            'name'     => 'EMPLEADA U268',
            'email'    => 'u268-empleada-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        $this->total_esperado = 0.0;

        for ($i = 1; $i <= 35; $i++) {

            $dia = (int) ceil($i / 5);
            $total = 1000 + (10 * $i);

            Sale::create([
                'user_id'     => $this->dueno->id,
                'num'         => 20000 + $i,
                'address_id'  => ($i % 2 === 0) ? $centro->id : $norte->id,
                'employee_id' => ($i % 3 === 0) ? $empleada->id : $this->dueno->id,
                'total'       => $total,
                'terminada'   => 1,
                'moneda_id'   => 1,
                'created_at'  => '2026-12-0' . $dia . ' 1' . ($i % 5) . ':30:00',
            ]);

            $this->total_esperado += $total;
        }
    }

    /**
     * Conversación de la persona con el assistant pendiente.
     *
     * @param  User|null  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion_de($persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Pasame el listado de ventas de la semana', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Corre una herramienta por el despacho real del bucle y devuelve el cuerpo decodificado.
     *
     * @param  string  $herramienta
     * @param  array  $input
     * @param  User|null  $persona
     * @return array
     */
    protected function llamar($herramienta, array $input, $persona = null)
    {
        list($conversation, $assistant) = $this->conversacion_de($persona);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u268_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * La hoja del .xlsx que dejó el link.
     *
     * @param  string  $link
     * @return \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
     */
    protected function hoja_del_link($link)
    {
        $uuid = basename((string) parse_url($link, PHP_URL_PATH));

        $archivo = AiArchivo::where('uuid', $uuid)->firstOrFail();

        return IOFactory::load(Storage::disk(ArchivosDelAgenteIaHelper::DISCO)->path($archivo->path))->getActiveSheet();
    }

    /**
     * Una etiqueta de columna sin tildes y en minúsculas, para comparar encabezados sin depender de cómo los escriba la herramienta.
     *
     * @param  mixed  $texto
     * @return string
     */
    protected function sin_tildes($texto)
    {
        return strtr(mb_strtolower((string) $texto), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    }

    /**
     * El índice (letra) de la columna cuyo encabezado contiene el texto, o null.
     *
     * @param  \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet  $hoja
     * @param  string  $contiene  En minúsculas y sin tildes.
     * @return string|null
     */
    protected function columna_de($hoja, $contiene)
    {
        foreach (range('A', 'L') as $letra) {
            if (strpos($this->sin_tildes($hoja->getCell($letra . '1')->getValue()), $contiene) !== false) {
                return $letra;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // CA10
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA10: el dueño pide del 01/12 al 07/12 y recibe `link`, `ventas` 35 y `total` = el del resumen de ventas del mismo rango; el
     * .xlsx trae 35 filas de datos con las columnas número, fecha, cliente, sucursal, cargó, total, cuenta corriente y facturada.
     *
     * @test
     */
    public function test_excel_con_las_mismas_ventas_que_el_resumen()
    {
        // Precondición: el resumen del mismo rango ve las 35 ventas y su total (si no, el fixture está mal, no la herramienta).
        $resumen = $this->llamar('consultar_resumen_de_ventas', ['desde' => self::DESDE, 'hasta' => self::HASTA]);

        $this->assertEquals(35, $resumen['cantidad_de_ventas'], 'Precondición: ' . json_encode($resumen));
        $this->assertEqualsWithDelta($this->total_esperado, (float) $resumen['total'], 0.005, 'Precondición: el total conocido T.');

        $cuerpo = $this->llamar(self::HERRAMIENTA, ['desde' => self::DESDE, 'hasta' => self::HASTA]);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));
        $this->assertArrayHasKey('link', $cuerpo, json_encode($cuerpo));

        $base = LinkDePdfIaHelper::base_publica($this->dueno->id);

        $this->assertStringStartsWith($base, $cuerpo['link'], 'El link empieza con la dirección pública de la API.');
        $this->assertRegExp('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', basename((string) parse_url($cuerpo['link'], PHP_URL_PATH)), 'El link termina en el uuid del archivo.');

        $this->assertSame(35, (int) $cuerpo['ventas']);
        $this->assertEqualsWithDelta($this->total_esperado, (float) $cuerpo['total'], 0.005);
        $this->assertEqualsWithDelta((float) $resumen['total'], (float) $cuerpo['total'], 0.005, 'Es EL MISMO total que el resumen de ventas.');
        $this->assertSame(self::DESDE, $cuerpo['desde']);
        $this->assertSame(self::HASTA, $cuerpo['hasta']);

        $hoja = $this->hoja_del_link($cuerpo['link']);

        $this->assertSame(36, $hoja->getHighestDataRow(), 'El encabezado y 35 filas de datos.');

        // Las ocho columnas, en este orden.
        $letras = [];

        foreach (['numero', 'fecha', 'cliente', 'sucursal', 'cargo', 'total', 'cuenta corriente', 'facturada'] as $etiqueta) {

            $letra = $this->columna_de($hoja, $etiqueta);

            $this->assertNotNull($letra, 'Falta la columna «' . $etiqueta . '».');

            $letras[$etiqueta] = $letra;
        }

        $ordenadas = array_values($letras);
        $copia = $ordenadas;
        sort($copia);

        $this->assertSame($copia, $ordenadas, 'Las columnas van en el orden pedido: ' . json_encode($letras));

        // Los números de las 35 ventas y su total.
        $numeros = [];
        $suma = 0.0;
        $sucursales = [];
        $quienes = [];

        for ($fila = 2; $fila <= 36; $fila++) {

            $numeros[] = (int) preg_replace('/\D/', '', (string) $hoja->getCell($letras['numero'] . $fila)->getValue());
            $suma += (float) $hoja->getCell($letras['total'] . $fila)->getValue();
            $sucursales[(string) $hoja->getCell($letras['sucursal'] . $fila)->getValue()] = true;
            $quienes[(string) $hoja->getCell($letras['cargo'] . $fila)->getValue()] = true;
        }

        sort($numeros);

        $this->assertSame(range(20001, 20035), $numeros, 'Están las 35 ventas del período.');
        $this->assertEqualsWithDelta($this->total_esperado, $suma, 0.005, 'La columna total suma lo mismo que el resumen.');
        $this->assertArrayHasKey('Sucursal Centro U268', $sucursales, json_encode(array_keys($sucursales)));
        $this->assertArrayHasKey('Sucursal Norte U268', $sucursales, json_encode(array_keys($sucursales)));
        $this->assertArrayHasKey('EMPLEADA U268', $quienes, 'Quién cargó cada venta: ' . json_encode(array_keys($quienes)));
    }

    /**
     * 🔴 CA10: igual que la pantalla de Ventas, un empleado (que no es administrador) no exporta: recibe EXACTAMENTE el mensaje de la
     * pantalla y no se crea ningún archivo.
     *
     * @test
     */
    public function test_empleado_no_exporta()
    {
        $empleado = User::create([
            'name'     => 'EMPLEADO SIN EXPORTAR U268',
            'email'    => 'u268-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        $permiso = PermissionEmpresa::where('slug', 'sale.index')->first()
            ?: PermissionEmpresa::forceCreate(['slug' => 'sale.index', 'name' => 'sale.index', 'model_name' => 'Asistente']);

        $empleado->permissions()->sync([$permiso->id]);
        $empleado->load('permissions');

        $antes = AiArchivo::where('user_id', $this->dueno->id)->count();

        $cuerpo = $this->llamar(self::HERRAMIENTA, ['desde' => self::DESDE, 'hasta' => self::HASTA], $empleado);

        $this->assertStringContainsString(self::MENSAJE_SIN_PERMISO, json_encode($cuerpo, JSON_UNESCAPED_UNICODE), 'El mensaje de la pantalla, tal cual: ' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('link', $cuerpo);
        $this->assertSame($antes, AiArchivo::where('user_id', $this->dueno->id)->count(), 'No se creó ningún archivo.');
    }

    /**
     * 🔴 CA10: el prompt manda el listado de ventas de más de 30 DIRECTO a Excel (sin preguntar el formato) y la herramienta está
     * registrada justo después de `consultar_movimientos_de_stock` (el orden del registro es el prefijo del caché).
     *
     * @test
     */
    public function test_regla_del_prompt()
    {
        list($conversation) = $this->conversacion_de();

        $servicio = new AsistenteIaService();

        $prompt = $servicio->build_system_prompt($conversation, $this->dueno, true, false, false);

        $this->assertTrue(strpos($prompt, 'exportar_ventas_excel, sin preguntar formato') !== false, 'Falta «exportar_ventas_excel, sin preguntar formato» en el system.');

        $nombres = array_column($servicio->build_tools(false), 'name');

        $this->assertContains('consultar_movimientos_de_stock', $nombres, 'Precondición: la herramienta anterior de la misión.');
        $this->assertContains(self::HERRAMIENTA, $nombres, 'La herramienta está registrada.');
        $this->assertSame(
            array_search('consultar_movimientos_de_stock', $nombres, true) + 1,
            array_search(self::HERRAMIENTA, $nombres, true),
            'Va al final del registro de lectura, justo después de consultar_movimientos_de_stock.'
        );
    }
}
