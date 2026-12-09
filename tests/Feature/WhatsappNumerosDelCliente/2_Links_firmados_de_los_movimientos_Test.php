<?php

namespace Tests\Feature\WhatsappNumerosDelCliente;

use App\Http\Controllers\Helpers\PdfLinkHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\PdfDeVentaPublico\DescargaTestCase;

/**
 * GUARDIA (verde desde el inicio) de la misión whatsapp-numeros-del-cliente: la cuenta corriente va a
 * mandar por WhatsApp cada comprobante con el link `current-acount/pdf/...?t=<token>`. Estos tests fijan el
 * comportamiento YA existente del que depende esa funcionalidad (no hay código nuevo en la API para esto):
 *
 *  - pago y nota de crédito se abren con `current-acount/pdf/{id}?t=`;
 *  - la nota de débito manual y los demás movimientos se abren con `current-acount/pdf/{id}/0?t=`
 *    (`CurrentAcountController@pdf` no dibuja la nota de débito);
 *  - sin token, 404; y el token de un movimiento ajeno no se emite.
 *
 * Extiende DescargaTestCase: las rutas reales, con su middleware real, y los controladores de PDF fingidos
 * (el PDF real termina en `exit`).
 */
class Links_firmados_de_los_movimientos_Test extends DescargaTestCase
{
    /**
     * Un movimiento de la cuenta corriente de un cliente del comercio indicado.
     *
     * @param  int          $user_id  Dueño del comercio.
     * @param  string       $status   `pago_from_client`, `nota_credito`, `sin_pagar`, etc.
     * @param  string|null  $detalle  Texto de la columna Detalle.
     * @return array{credit_account_id: int, current_acount_id: int, client_id: int}
     */
    protected function movimiento_de($user_id, $status, $detalle = null)
    {
        $cc = $this->cuenta_corriente_de($user_id);

        DB::table('current_acounts')->where('id', $cc['current_acount_id'])->update([
            'status'     => $status,
            'detalle'    => $detalle,
            'updated_at' => Carbon::now(),
        ]);

        return $cc;
    }

    /**
     * El token de cada tipo de movimiento abre su ruta: pago y nota de crédito en `pdf/{id}`, nota de
     * débito en `pdf/{id}/0`. Sin token, 404.
     *
     * @test
     */
    public function el_token_de_cada_tipo_de_movimiento_abre_su_ruta()
    {
        $pago = $this->movimiento_de($this->dueno->id, 'pago_from_client', 'Pago de cliente');
        $nota_credito = $this->movimiento_de($this->dueno->id, 'nota_credito', 'Nota de credito');
        $nota_debito = $this->movimiento_de($this->dueno->id, 'sin_pagar', 'Nota de debito');

        // Con sesión el dueño pide el token por el endpoint que usa la SPA (lo mismo que hará el botón).
        $tokens = [];
        foreach (['pago' => $pago, 'nota_credito' => $nota_credito, 'nota_debito' => $nota_debito] as $tipo => $cc) {
            $respuesta = $this->getJson('api/pdf-link/current_acount/' . $cc['current_acount_id']);
            $respuesta->assertStatus(200);
            $tokens[$tipo] = $respuesta->json('token');
            $this->assertTrue(PdfLinkHelper::token_valido('current_acount', $cc['current_acount_id'], $tokens[$tipo]));
        }

        $this->sin_sesion();

        // Pago y nota de crédito: `current-acount/pdf/{id}?t=`.
        foreach (['pago' => $pago, 'nota_credito' => $nota_credito] as $tipo => $cc) {
            $base = 'current-acount/pdf/' . $cc['current_acount_id'];

            $this->get($base)->assertStatus(404);
            $this->get($base . '?t=' . $tokens[$tipo])->assertStatus(200)->assertSee(self::SERVIDA);
        }

        // Nota de débito: `current-acount/pdf/{id}/0?t=`, la misma ruta que usa el PDF de un solo movimiento.
        $base_nd = 'current-acount/pdf/' . $nota_debito['current_acount_id'] . '/0';

        $this->get($base_nd)->assertStatus(404);
        $this->get($base_nd . '?t=' . $tokens['nota_debito'])->assertStatus(200)->assertSee(self::SERVIDA);

        // El token de un movimiento no abre el de otro (aunque sea del mismo comercio).
        $this->get('current-acount/pdf/' . $pago['current_acount_id'] . '/0?t=' . $tokens['nota_debito'])->assertStatus(404);
    }

    /**
     * La nota de débito de otro comercio no da token (404 igual que un movimiento inexistente) y no
     * deja ninguna fila en `pdf_links`; la propia sí lo da.
     *
     * @test
     */
    public function la_nota_de_debito_de_otro_comercio_no_da_token()
    {
        $propia = $this->movimiento_de($this->dueno->id, 'sin_pagar', 'Nota de debito');
        $ajena = $this->movimiento_de($this->crear_otro_comercio()->id, 'sin_pagar', 'Nota de debito');

        $this->getJson('api/pdf-link/current_acount/' . $propia['current_acount_id'])->assertStatus(200);

        $antes = DB::table('pdf_links')->count();

        $ajeno = $this->getJson('api/pdf-link/current_acount/' . $ajena['current_acount_id']);
        $inexistente = $this->getJson('api/pdf-link/current_acount/999999999');

        $ajeno->assertStatus(404);
        $inexistente->assertStatus(404);
        $this->assertSame($ajeno->getContent(), $inexistente->getContent());

        $this->assertSame($antes, DB::table('pdf_links')->count(), 'Un 404 no puede emitir ningún token.');
    }
}
