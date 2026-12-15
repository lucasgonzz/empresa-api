<?php

namespace Tests\Feature\VistaFiscalFacturaA;

/**
 * CA14 de la misión soporte-t205-m75: una cuenta no puede consultar ni deducir datos de otra.
 *
 * Reglas del contrato (PLAN §2.2 y §2.4):
 *  - Un artículo, servicio o combo de otra cuenta responde 422 `item_no_encontrado`, el MISMO cuerpo que un
 *    ítem que no existe, sin el nombre ni el precio del ítem ajeno.
 *  - Un punto de venta de otra cuenta responde 422 `punto_de_venta_no_encontrado`, igual que uno inexistente.
 *  - Sin sesión: 401.
 *  - Un empleado de la cuenta obtiene lo mismo que el dueño (los datos y la opción son los del dueño).
 *  - La opción es de cada cuenta: la de A prendida no prende la de B.
 */
class Aislamiento_entre_cuentas_Test extends VistaFiscalFacturaATestCase
{
    /** Id que no existe en ninguna cuenta. */
    const ID_INEXISTENTE = 99999999;

    /**
     * Un renglón de otro tipo (servicio o combo) con un nombre y un precio inocuos, para que lo que aparezca
     * en la respuesta no pueda venir del propio request.
     *
     * @param  string  $tipo  'is_article' | 'is_service' | 'is_combo'
     * @param  int     $id
     * @return array
     */
    protected function renglon_ajeno($tipo, $id)
    {
        return [
            $tipo          => true,
            'id'           => $id,
            'name'         => 'Renglon',
            'amount'       => 1,
            'price_vender' => 123,
            'iva'          => ['percentage' => '21'],
            'iva_id'       => $this->iva_id('21'),
        ];
    }

    /**
     * Decodifica el cuerpo de una respuesta sin el eco de la secuencia (para comparar dos respuestas).
     *
     * @param  \Illuminate\Testing\TestResponse  $response
     * @return array
     */
    protected function cuerpo_sin_secuencia($response)
    {
        $cuerpo = json_decode($response->getContent(), true);

        unset($cuerpo['secuencia']);

        return $cuerpo;
    }

    /**
     * Artículos, servicios y combos de la cuenta B: 422 `item_no_encontrado`, idéntico a un ítem inexistente
     * y sin filtrar el nombre ni el precio del ítem ajeno.
     *
     * @return void
     */
    public function test_item_de_otra_cuenta()
    {
        $b = $this->crear_cuenta_b();

        $casos = [
            'articulo' => $this->renglon_ajeno('is_article', $b['articulo']->id),
            'servicio' => $this->renglon_ajeno('is_service', $b['servicio']->id),
            'combo'    => $this->renglon_ajeno('is_combo', $b['combo']->id),
        ];

        $inexistentes = [
            'articulo' => $this->renglon_ajeno('is_article', self::ID_INEXISTENTE),
            'servicio' => $this->renglon_ajeno('is_service', self::ID_INEXISTENTE),
            'combo'    => $this->renglon_ajeno('is_combo', self::ID_INEXISTENTE),
        ];

        foreach ($casos as $nombre => $renglon_ajeno) {

            $items = [$this->renglon($this->martillo(), 1210, 1), $renglon_ajeno];

            $response = $this->previsualizar($this->payload($items));

            $response->assertStatus(422);
            $response->assertJson(['estado' => 'datos_invalidos']);

            $cuerpo = json_decode($response->getContent(), true);

            $this->assertSame('item_no_encontrado', $cuerpo['motivos'][0]['codigo'], 'Ítem de otra cuenta: '.$nombre);
            $this->assertNull($cuerpo['importes'] ?? null, 'Sin importes.');

            $texto = $response->getContent();

            foreach (['secreto', '7777', '8888', '9999'] as $filtrado) {
                $this->assertFalse(strpos($texto, $filtrado) !== false, 'La respuesta no puede nombrar ni dar el precio del ítem ajeno ("'.$filtrado.'", '.$nombre.').');
            }

            // Idéntico al de un ítem que no existe: no se puede deducir que el id existe en otra cuenta.
            $inexistente = $this->previsualizar($this->payload([
                $this->renglon($this->martillo(), 1210, 1),
                $inexistentes[$nombre],
            ]));

            $inexistente->assertStatus(422);
            $this->assertSame(
                $this->cuerpo_sin_secuencia($inexistente),
                $this->cuerpo_sin_secuencia($response),
                'Un ítem de otra cuenta tiene que responder igual que uno inexistente ('.$nombre.').'
            );
        }
    }

    /**
     * El punto de venta de la cuenta B: 422 `punto_de_venta_no_encontrado`, igual que un id inexistente.
     *
     * @return void
     */
    public function test_punto_de_venta_de_otra_cuenta()
    {
        $b = $this->crear_cuenta_b();

        $ajeno = $this->previsualizar($this->payload($this->items_e1(), ['afip_information_id' => $b['punto_de_venta']->id]));
        $inexistente = $this->previsualizar($this->payload($this->items_e1(), ['afip_information_id' => self::ID_INEXISTENTE]));

        $ajeno->assertStatus(422);
        $inexistente->assertStatus(422);

        $this->assertSame('punto_de_venta_no_encontrado', json_decode($ajeno->getContent(), true)['motivos'][0]['codigo']);
        $this->assertSame($this->cuerpo_sin_secuencia($inexistente), $this->cuerpo_sin_secuencia($ajeno));

        foreach (['Cuenta B SA', '20222222223'] as $dato_de_b) {
            $this->assertFalse(strpos($ajeno->getContent(), $dato_de_b) !== false, 'No se filtran datos fiscales de la otra cuenta.');
        }
    }

    /**
     * Sin sesión el endpoint responde 401.
     *
     * @return void
     */
    public function test_sin_sesion()
    {
        $this->sin_sesion();

        $this->postJson(self::RUTA, array_merge($this->payload($this->items_e1()), ['secuencia' => 1]))->assertStatus(401);
    }

    /**
     * Un empleado del dueño obtiene exactamente el mismo resultado que el dueño para E1 (la opción y los datos
     * son los del dueño, no los de la fila del empleado, que la tiene apagada).
     *
     * @return void
     */
    public function test_empleado_ve_lo_mismo_que_el_dueno()
    {
        $payload = $this->payload($this->items_e1());

        $del_dueno = $this->previsualizar($payload);

        $del_dueno->assertStatus(200);

        $empleado = $this->crear_empleado();

        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado tiene la opción apagada.');

        $this->actingAs($empleado, 'web');

        $del_empleado = $this->previsualizar($payload);

        $del_empleado->assertStatus(200);

        $this->assertSame('ok', json_decode($del_empleado->getContent(), true)['estado']);
        $this->assertSame($this->cuerpo_sin_secuencia($del_dueno), $this->cuerpo_sin_secuencia($del_empleado));
    }

    /**
     * La opción es de cada cuenta: con la de A prendida, la cuenta B (apagada) recibe 403 y A sigue andando.
     *
     * @return void
     */
    public function test_la_opcion_es_de_cada_cuenta()
    {
        $b = $this->crear_cuenta_b();

        $this->assertSame(0, $this->valor_de_la_opcion($b['dueno']->id), 'La cuenta B nace apagada.');

        $this->actingAs($b['dueno'], 'web');

        $this->previsualizar($this->payload([$this->renglon($b['articulo'], 100, 1)], [
            'afip_information_id' => $b['punto_de_venta']->id,
            'client_id'           => null,
        ]))->assertStatus(403);

        $this->actingAs($this->dueno, 'web');

        $this->previsualizar($this->payload($this->items_e1()))->assertStatus(200);
    }
}
