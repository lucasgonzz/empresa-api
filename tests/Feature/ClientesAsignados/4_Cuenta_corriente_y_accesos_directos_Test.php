<?php

namespace Tests\Feature\ClientesAsignados;

use App\Models\CurrentAcount;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 4 — CA9 y CA10: con la opción PRENDIDA, el acceso DIRECTO (por id) a la cuenta corriente y a los datos de
 * un cliente que no es del vendedor da 404 por cada entrada que expone esos datos, y el asignado muestra sus saldos
 * y movimientos correctos.
 *
 * Antes de implementar fallan por la columna inexistente y, una vez creada, porque ninguna de estas lecturas
 * chequea el vendedor (devolverían 200 con los datos del cliente ajeno).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Cuenta_corriente_y_accesos_directos_Test extends ClientesAsignadosTestCase
{
    /**
     * Entradas directas por id que exponen datos de un cliente o de su cuenta (PLAN §2.4). Cada una se prueba sobre
     * B1 (de otro vendedor), U1 (sin vendedor) y X1 (de otro comercio) y sobre A1 (asignado).
     *
     * @return array
     */
    public function entradas_directas()
    {
        return [
            'ficha del cliente'                   => ['ficha'],
            'abrir por id (previus-next-by-id)'   => ['previus_next_by_id'],
            'cuenta corriente'                    => ['cuenta_corriente'],
            'cuenta corriente con período'        => ['cuenta_corriente_periodo'],
            'PDF de la cuenta'                    => ['pdf_de_la_cuenta'],
            'PDF de un movimiento'                => ['pdf_de_un_movimiento'],
            'link firmado de la cuenta'           => ['link_de_la_cuenta'],
            'link firmado de un movimiento'       => ['link_de_un_movimiento'],
            'números de WhatsApp del cliente'     => ['whatsapp'],
            'terceros de facturación del cliente' => ['terceros'],
        ];
    }

    /**
     * Entradas que, sobre un cliente VISIBLE, arman un PDF real: el generador termina el proceso con `exit`, así que
     * la prueba no las pide sobre A1 (mataría a PHPUnit). Sobre un cliente ajeno el 404 sale antes de armar nada.
     */
    const ENTRADAS_CON_PDF_REAL = ['pdf_de_la_cuenta'];

    /**
     * Pide la entrada directa sobre un cliente con la persona actual.
     *
     * @param  string              $entrada
     * @param  \App\Models\Client  $cliente
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir($entrada, $cliente)
    {
        $cuenta = $this->cuenta_de($cliente);
        // El saldo inicial (el movimiento más viejo): su PDF no arma nada, así la prueba nunca llega al `exit` de un PDF real.
        $movimiento = CurrentAcount::where('credit_account_id', $cuenta->id)->orderBy('id', 'ASC')->first();

        switch ($entrada) {
            case 'ficha':
                return $this->getJson('api/client/'.$cliente->id);
            case 'previus_next_by_id':
                return $this->getJson('api/previus-next-by-id/client/'.$cliente->id);
            case 'cuenta_corriente':
                return $this->getJson('api/current-acount/'.$cuenta->id.'/50');
            case 'cuenta_corriente_periodo':
                return $this->getJson('api/current-acount/'.$cuenta->id.'/50?desde=2020-01-01');
            case 'pdf_de_la_cuenta':
                return $this->get('current-acount/pdf/'.$cuenta->id.'/50');
            case 'pdf_de_un_movimiento':
                return $this->get('current-acount/pdf/'.$movimiento->id);
            case 'link_de_la_cuenta':
                return $this->getJson('api/pdf-link/credit_account/'.$cuenta->id);
            case 'link_de_un_movimiento':
                return $this->getJson('api/pdf-link/current_acount/'.$movimiento->id);
            case 'whatsapp':
                return $this->getJson('api/client/'.$cliente->id.'/whatsapp-numbers');
            case 'terceros':
                return $this->getJson('api/client/'.$cliente->id.'/billing-third-parties');
        }

        $this->fail('Entrada desconocida: '.$entrada);
    }

    /**
     * CA9 — V1 sobre B1, U1 y X1 recibe 404 (o `model: null` al abrir por id) en cada entrada directa; sobre A1,
     * su cliente asignado, todas responden 200.
     *
     * @test
     * @dataProvider entradas_directas
     * @param string $entrada
     */
    public function test_accesos_directos_a_ajenos_dan_404($entrada)
    {
        $this->prender_opcion(true);

        // Un logo inalcanzable (puerto cerrado de la propia máquina): si el guardián faltara y el PDF de la cuenta
        // se armara, termina en un 500 y no en el `exit` del generador (que mataría a PHPUnit si el logo bajara).
        DB::table('users')->where('id', $this->dueno->id)->update(['image_url' => 'http://127.0.0.1:9/zz-sin-logo.png']);

        $this->como('v1');

        if (!in_array($entrada, self::ENTRADAS_CON_PDF_REAL, true)) {
            $this->assertSame(200, $this->pedir($entrada, $this->cliente_a1)->getStatusCode(), 'Sobre A1 (asignado) responde 200.');
        }

        foreach (['B1' => $this->cliente_b1, 'U1' => $this->cliente_u1, 'X1' => $this->cliente_x1] as $nombre => $cliente) {
            $respuesta = $this->pedir($entrada, $cliente);

            if ($entrada === 'previus_next_by_id') {
                // Abre por id con 200 y `model: null` cuando no hay nada que mostrar (también hoy, para otro comercio).
                $this->assertSame(200, $respuesta->getStatusCode());
                $this->assertNull($respuesta->json('model'), 'Sobre '.$nombre.' no devuelve el cliente.');
                continue;
            }

            $this->assertSame(404, $respuesta->getStatusCode(), 'Sobre '.$nombre.' ('.$entrada.') tiene que dar 404 y dio '.$respuesta->getStatusCode().'.');
        }
    }

    /**
     * CA9 — el PDF de clientes por ids ignora los no asignados (misma regla que para otro comercio: 422 si no queda
     * ninguno) y sirve el asignado; y las búsquedas genéricas de movimientos y cuentas no traen filas de B1, U1 ni X1.
     *
     * @test
     */
    public function test_pdf_de_clientes_y_busquedas_genericas_no_traen_ajenos()
    {
        $this->prender_opcion(true);

        $this->como('v1');

        // Sin logo remoto el PDF de clientes se arma igual (un test no sale a internet).
        DB::table('users')->where('id', $this->dueno->id)->update(['image_url' => null]);

        $this->get('client/pdf?clients_id='.$this->cliente_a1->id)->assertStatus(200);

        foreach ([$this->cliente_b1, $this->cliente_u1, $this->cliente_x1] as $ajeno) {
            $this->get('client/pdf?clients_id='.$ajeno->id)->assertStatus(422);
        }

        $ajenos = $this->ids_de_clientes([$this->cliente_b1, $this->cliente_u1, $this->cliente_x1]);

        // Movimientos (current_acounts): ninguna fila de un cliente ajeno. Las de A1 y A2 sí están. (`search/current_acount`
        // no existe como buscador: el modelo no tiene `withAll()` y responde 500 para cualquiera.)
        foreach (['api/global-search/current_acount?page=1'] as $ruta) {
            $respuesta = $this->postJson($ruta, $this->payload_global_search(['filters' => [], 'per_page' => 200]))->assertStatus(200);

            $clientes = [];

            foreach ($this->filas_de($respuesta) as $fila) {
                if (!empty($fila['client_id'])) {
                    $clientes[] = (int) $fila['client_id'];
                }
            }

            $this->assertSame([], array_values(array_intersect($clientes, $ajenos)), $ruta.' no trae movimientos de clientes ajenos.');
            $this->assertContains((int) $this->cliente_a1->id, $clientes, $ruta.' sí trae los de A1.');
        }

        // Cuentas (credit_accounts): ninguna de un cliente ajeno.
        foreach (['api/search/credit_account', 'api/global-search/credit_account?page=1'] as $ruta) {
            $respuesta = $this->postJson($ruta, $this->payload_global_search(['filters' => [], 'per_page' => 200]))->assertStatus(200);

            $clientes = [];

            foreach ($this->filas_de($respuesta) as $fila) {
                if (isset($fila['model_name']) && $fila['model_name'] === 'client') {
                    $clientes[] = (int) $fila['model_id'];
                }
            }

            $this->assertSame([], array_values(array_intersect($clientes, $ajenos)), $ruta.' no trae cuentas de clientes ajenos.');
            $this->assertContains((int) $this->cliente_a1->id, $clientes, $ruta.' sí trae las de A1.');
        }
    }

    /**
     * CA10 — V1 recibe de A1 los mismos dos movimientos con saldo final 700 que el dueño; `GET client` trae la cuenta
     * en pesos de A1 con saldo 700; y el link firmado de su cuenta (el del PDF) se entrega.
     *
     * @test
     */
    public function test_saldos_y_movimientos_del_asignado()
    {
        $cuenta = $this->cuenta_de($this->cliente_a1);

        $this->como($this->dueno);
        $del_dueno = $this->getJson('api/current-acount/'.$cuenta->id.'/50')->assertStatus(200)->json('models');

        $this->assertCount(2, $del_dueno, 'A1: saldo inicial y pago.');

        $saldos = array_map('floatval', array_column($del_dueno, 'saldo'));
        sort($saldos);

        $this->assertEqualsWithDelta(700, $saldos[0], self::DELTA, 'El pago deja el saldo en 700.');
        $this->assertEqualsWithDelta(1000, $saldos[1], self::DELTA, 'El saldo inicial dejó 1.000.');

        $this->prender_opcion(true);

        $this->como('v1');

        $de_v1 = $this->getJson('api/current-acount/'.$cuenta->id.'/50')->assertStatus(200)->json('models');

        $this->assertEquals($del_dueno, $de_v1, 'V1 ve lo mismo que el dueño: mismos movimientos y mismos saldos.');

        // Con período (`desde`) también.
        $periodo = $this->getJson('api/current-acount/'.$cuenta->id.'/50?desde=2020-01-01')->assertStatus(200);

        $this->assertCount(2, $periodo->json('models'));

        // El listado trae la cuenta en pesos con su saldo.
        $respuesta = $this->getJson('api/client?per_page=2000')->assertStatus(200);
        $fila = null;

        foreach ($this->filas_de($respuesta) as $candidata) {
            if ((int) $candidata['id'] === (int) $this->cliente_a1->id) {
                $fila = $candidata;
            }
        }

        $this->assertNotNull($fila, 'A1 está en el listado de V1.');

        $en_pesos = null;

        foreach ($fila['credit_accounts'] as $credit_account) {
            if ((int) $credit_account['moneda_id'] === 1) {
                $en_pesos = $credit_account;
            }
        }

        $this->assertNotNull($en_pesos, 'La cuenta en pesos viaja en el listado.');
        $this->assertEqualsWithDelta(700, (float) $en_pesos['saldo'], self::DELTA);

        // El PDF de la cuenta se arma con un generador que termina el proceso (`exit`): no se lo puede pedir en
        // proceso. Lo que sí se prueba es que el vendedor obtiene el link firmado de la cuenta de A1 (el que
        // después abre ese PDF) y que abre el PDF de un movimiento de A1.
        $this->getJson('api/pdf-link/credit_account/'.$cuenta->id)->assertStatus(200)->assertJsonStructure(['token']);
    }
}
