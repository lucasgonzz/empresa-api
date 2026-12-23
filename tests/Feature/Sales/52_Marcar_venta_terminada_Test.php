<?php

namespace Tests\Feature\Sales;

use App\Models\Sale;
use App\Models\SellerCommission;
use App\Models\User;
use App\Models\VentaTerminadaCommission;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t216-m86 (ticket #216): PUT api/sale-set-terminada/{id} (botón "Terminada" de
 * Por entregar, Depósito y hojas de ruta).
 *
 * Contrato (PLAN §2.2.3 y §6 CA4):
 *  - Venta de otro comercio o inexistente: 404 {message: "La venta no existe o ya fue eliminada."}
 *    y la venta ajena no se toca (antes: 201, y la terminaba; inexistente: 201 con sale null).
 *  - Venta ya terminada: 200 {sale, ya_estaba_terminada: true, message: "La venta N° <num> ya estaba
 *    marcada como terminada."}, sin tocar terminada_at ni duplicar la comisión Truvari.
 *  - Venta pendiente: 201 {sale} como siempre.
 *
 * Estado esperado HOY: (a) y (b) fallan (201 en vez de 404), (c) falla (2 comisiones y 201 en la
 * segunda llamada); (d) camino normal pasa (no-regresión).
 *
 * DatabaseTransactions (vía EmpresaTestCase). PHP 7.4.
 */
class Marcar_venta_terminada_Test extends EmpresaTestCase
{
    /** @var string Texto exacto del 404 (PLAN §2.2.3, ya usado en SaleController). */
    const TEXTO_NO_EXISTE = 'La venta no existe o ya fue eliminada.';

    /**
     * Comercio del fixture (y usuario autenticado).
     *
     * @return \App\Models\User
     */
    protected function dueno()
    {
        return User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
    }

    /**
     * Venta pendiente de entrega, guardada directo en la base.
     *
     * @param  array  $overrides
     * @return \App\Models\Sale
     */
    protected function venta_pendiente($overrides = [])
    {
        return Sale::create(array_merge([
            'user_id'                    => $this->dueno()->id,
            'client_id'                  => null,
            'omitir_en_cuenta_corriente' => 0,
            'save_current_acount'        => 0,
            'terminada'                  => 0,
            'fecha_entrega'              => Carbon::today()->addDay(),
            'is_cerrada'                 => 0,
            'discount_stock'             => 0,
            'iva_aplicado'               => 0,
            'moneda_id'                  => 1,
            'sub_total'                  => 100,
            'total'                      => 100,
        ], $overrides));
    }

    /**
     * Configura la comisión Truvari por venta terminada: función en el dueño, seller_id en el
     * usuario autenticado y una VentaTerminadaCommission de monto fijo 100 para ese vendedor.
     *
     * @return int  seller_id usado
     */
    protected function configurar_comision_truvari()
    {
        $seller_id = 987654;

        $dueno = $this->dueno();
        $dueno->venta_terminada_comision_funcion = 'truvari';
        $dueno->seller_id = $seller_id;
        $dueno->save();

        VentaTerminadaCommission::create([
            'user_id'    => $dueno->id,
            'seller_id'  => $seller_id,
            'monto_fijo' => 100,
        ]);

        return $seller_id;
    }

    /**
     * CA4(a). Venta de OTRO comercio: 404 con el texto exacto y la venta sigue sin terminar.
     * Hoy: 201 y la termina.
     *
     * @group sales
     * @test
     */
    public function test_venta_de_otro_comercio_da_404()
    {
        $otro = User::create([
            'name'     => 'Otro comercio terminar venta',
            'email'    => 'otro-terminar-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $ajena = $this->venta_pendiente(['user_id' => $otro->id]);

        $this->putJson('api/sale-set-terminada/' . $ajena->id)
             ->assertStatus(404)
             ->assertJson(['message' => self::TEXTO_NO_EXISTE]);

        $this->assertSame(0, (int) Sale::find($ajena->id)->terminada, 'La venta de otro comercio no puede terminarse.');
        $this->assertNull(Sale::find($ajena->id)->terminada_at);
    }

    /**
     * CA4(b). Id inexistente: 404 con el texto exacto (hoy 201 con `sale: null`).
     *
     * @group sales
     * @test
     */
    public function test_venta_inexistente_da_404()
    {
        $id_inexistente = (int) Sale::withTrashed()->max('id') + 100000;

        $this->putJson('api/sale-set-terminada/' . $id_inexistente)
             ->assertStatus(404)
             ->assertJson(['message' => self::TEXTO_NO_EXISTE]);
    }

    /**
     * CA4(c). Terminar dos veces: 1.ª llamada 201 con 1 SellerCommission; 2.ª llamada 200,
     * ya_estaba_terminada, message exacto, terminada_at intacto y sigue 1 sola comisión (hoy 2).
     *
     * @group sales
     * @test
     */
    public function test_terminar_dos_veces_no_duplica_comision()
    {
        $this->configurar_comision_truvari();

        $venta = $this->venta_pendiente();

        $this->putJson('api/sale-set-terminada/' . $venta->id)->assertStatus(201);

        $primera = Sale::find($venta->id);

        $this->assertSame(1, (int) $primera->terminada);
        $this->assertNotNull($primera->terminada_at);
        $this->assertSame(
            1,
            SellerCommission::where('sale_id', $venta->id)->count(),
            'Precondición: la primera llamada tiene que crear exactamente 1 comisión (si falla, la fixture Truvari no arma la comisión).'
        );

        $terminada_at = Carbon::parse($primera->terminada_at)->format('Y-m-d H:i:s');

        $this->travel_segundos(2);

        $this->putJson('api/sale-set-terminada/' . $venta->id)
             ->assertStatus(200)
             ->assertJson([
                 'ya_estaba_terminada' => true,
                 'message'             => 'La venta N° ' . $venta->num . ' ya estaba marcada como terminada.',
             ]);

        $this->assertSame(
            $terminada_at,
            Carbon::parse(Sale::find($venta->id)->terminada_at)->format('Y-m-d H:i:s'),
            'La segunda llamada no puede pisar terminada_at.'
        );

        $this->assertSame(
            1,
            SellerCommission::where('sale_id', $venta->id)->count(),
            'Terminar dos veces duplicó la comisión.'
        );
    }

    /**
     * CA4(d). Camino normal sin comisión: 201 y sale.terminada = 1 (no-regresión, pasa hoy).
     *
     * @group sales
     * @test
     */
    public function test_terminar_pendiente_como_siempre()
    {
        $venta = $this->venta_pendiente();

        $this->putJson('api/sale-set-terminada/' . $venta->id)
             ->assertStatus(201)
             ->assertJsonPath('sale.id', $venta->id)
             ->assertJsonPath('sale.terminada', 1);

        $this->assertSame(1, (int) Sale::find($venta->id)->terminada);
        $this->assertSame(0, SellerCommission::where('sale_id', $venta->id)->count());
    }

    /**
     * Avanza el reloj unos segundos (para distinguir un terminada_at pisado del original).
     *
     * @param  int  $segundos
     * @return void
     */
    protected function travel_segundos($segundos)
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($segundos));
    }

    /**
     * Restaura el reloj real al terminar cada test.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }
}
