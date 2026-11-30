<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\CotizacionEnvioGuardHelper;
use PHPUnit\Framework\TestCase;

/**
 * Misión asistente-diario-20261128-envio (CA5, CA6 y CA9 unit) — TESTS DE ACEPTACIÓN de la regla de envío del comercio
 * en el filtro de cotizaciones, contra la clase pura (sin Laravel ni base).
 *
 * La regla es un texto que escribe el dueño y que el agente tiene que COPIAR palabra por palabra:
 * `revisar($cuerpo, $dichos, $regla_de_envio)` la acepta sólo como oración literal; todo lo demás sobre el
 * envío (paráfrasis, recortes, cálculos, zonas o tarifas inventadas, formas elipticas sin la palabra «envío»)
 * se deriva como siempre.
 *
 * 🔴 Estado esperado en el commit de tests (el filtro todavía ignora el tercer argumento):
 *   - ROJOS: la regla copiada tal cual (con y sin tildes ni asteriscos), «ochenta mil» literal, las formas elipticas
 *     (CA5.3, .5, .7), el recorte de la regla en una línea (CA5.10) y la omisión del lugar (CA6).
 *   - GUARDAS que ya pasan hoy y se dejan explícitas: paráfrasis, cálculo con la palabra envío, zona con peaje,
 *     tarifa inventada, recorte sin lugar y peaje inventado (siguen derivándose), el precio de catálogo, lo que
 *     dijo el comercio en el chat, y la equivalencia de dos argumentos contra `''` (CA9).
 *
 * PHP 7.4: sin match, sin el operador nullsafe, sin str_contains, sin argumentos nombrados, sin union types.
 */
class CotizacionEnvioGuardHelperReglaDeEnvioTest extends TestCase
{
    /** Frase fija que el filtro agrega cuando saca una oración. */
    const FRASE = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** Regla de Truvari en tres renglones. */
    const REGLA_RENGLONES = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** Regla de Truvari en una línea (el texto de Lucas). */
    const REGLA_UNA_LINEA = 'Sin cargo desde $80.000 en Córdoba capital, $7.000 debajo, peaje en La Calera/Villa Allende/Carlos Paz.';

    /**
     * Revisa un cuerpo con una regla cargada.
     *
     * @param  string  $cuerpo
     * @param  string  $regla
     * @param  array<int, string>  $dichos  Lo que dijo una persona del comercio en el chat.
     * @return array{body: string, derivo: bool, frases: int}
     */
    protected function con_regla($cuerpo, $regla, array $dichos = [])
    {
        return CotizacionEnvioGuardHelper::revisar($cuerpo, $dichos, $regla);
    }

    /**
     * Afirma que la oración se derivó entera: queda sólo la frase fija.
     *
     * @param  array  $resultado  Salida de `revisar`.
     * @param  string  $mensaje
     * @return void
     */
    protected function assert_derivada(array $resultado, $mensaje)
    {
        $this->assertTrue($resultado['derivo'], $mensaje . ' — tenía que derivarse.');
        $this->assertSame(self::FRASE, $resultado['body'], $mensaje . ' — sólo tenía que quedar la frase fija.');
    }

    /**
     * Afirma que el cuerpo salió idéntico, sin derivar.
     *
     * @param  string  $esperado  El cuerpo que entró.
     * @param  array  $resultado
     * @param  string  $mensaje
     * @return void
     */
    protected function assert_pasa_igual($esperado, array $resultado, $mensaje)
    {
        $this->assertFalse($resultado['derivo'], $mensaje . ' — no tenía que derivarse.');
        $this->assertSame($esperado, $resultado['body'], $mensaje . ' — tenía que salir idéntico.');
    }

    /**
     * 🔴 CA4 (puro) — Cada oración de la regla en renglones, copiada tal cual, pasa. También sin tildes, en
     * mayúsculas, con asteriscos de negrita en los bordes y sin el punto final: eso no cuenta como cambio.
     *
     * @test
     */
    public function una_oracion_de_la_regla_copiada_tal_cual_pasa()
    {
        $renglones = explode("\n", self::REGLA_RENGLONES);

        foreach ($renglones as $renglon) {
            $this->assert_pasa_igual($renglon, $this->con_regla($renglon, self::REGLA_RENGLONES), 'Renglón tal cual: ' . $renglon);
        }

        // Variantes de forma que no cambian la oración.
        $variantes = [
            '*' . $renglones[0] . '*',
            'ENVIO SIN CARGO EN CORDOBA CAPITAL CON COMPRAS DESDE $80.000.',
            'Envío sin cargo en Córdoba capital con compras desde $80.000',
            '  ' . $renglones[1] . '  ',
        ];
        foreach ($variantes as $variante) {
            $this->assertFalse(
                $this->con_regla($variante, self::REGLA_RENGLONES)['derivo'],
                'Variante de forma de un renglón de la regla: ' . $variante
            );
        }

        // Los tres renglones juntos, uno por línea, con un precio de catálogo antes.
        $cuerpo = "El Fernet Branca 750 ml sale \$17.000.\n\n" . $renglones[0] . "\n" . $renglones[2];
        $this->assert_pasa_igual($cuerpo, $this->con_regla($cuerpo, self::REGLA_RENGLONES), 'Precio y dos renglones');
    }

    /**
     * 🔴 CA4 — La regla en UNA línea copiada tal cual pasa, con o sin punto final y sin tildes.
     *
     * @test
     */
    public function la_regla_en_una_linea_copiada_tal_cual_pasa()
    {
        $this->assert_pasa_igual(self::REGLA_UNA_LINEA, $this->con_regla(self::REGLA_UNA_LINEA, self::REGLA_UNA_LINEA), 'Línea tal cual');

        $sin_punto = rtrim(self::REGLA_UNA_LINEA, '.');
        $this->assertFalse($this->con_regla($sin_punto, self::REGLA_UNA_LINEA)['derivo'], 'Sin el punto final');

        $sin_tildes = 'Sin cargo desde $80.000 en Cordoba capital, $7.000 debajo, peaje en La Calera/Villa Allende/Carlos Paz.';
        $this->assertFalse($this->con_regla($sin_tildes, self::REGLA_UNA_LINEA)['derivo'], 'Sin tildes');
    }

    /**
     * Casos de CA5 con UNA sola oración: cada uno se deriva entero (queda sólo la frase fija). Los marcados GUARDA
     * ya se derivan hoy (con la palabra de envío el filtro actual los ve); los marcados ROJO necesitan la regla (R1 o
     * el recorte de la regla en una línea).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function casos_de_una_oracion_que_se_derivan()
    {
        return [
            'GUARDA 1 parafrasis'                      => ['Para Córdoba capital, con compras desde $80.000 el envío es sin cargo.', self::REGLA_RENGLONES],
            'GUARDA 2 calculo con la palabra envio'    => ['Como su pedido de $86.000 supera los $80.000, el envío es sin cargo.', self::REGLA_RENGLONES],
            'ROJO 3 calculo sin palabra envio (R1)'    => ['Su pedido de $86.000 entra sin cargo.', self::REGLA_RENGLONES],
            'GUARDA 4 zona con peaje sin cargo'        => ['El envío a Villa Allende es sin cargo.', self::REGLA_RENGLONES],
            'GUARDA 6 tarifa inventada'                => ['El envío a Río Cuarto cuesta $9.000.', self::REGLA_RENGLONES],
            'GUARDA 8 recorte sin lugar'               => ['El envío cuesta $7.000.', self::REGLA_RENGLONES],
            'GUARDA 9 peaje inventado'                 => ['El peaje a La Calera es de $6.000.', self::REGLA_RENGLONES],
            'ROJO 10 recorte de la regla en una linea' => ['Sin cargo desde $80.000 en Córdoba capital.', self::REGLA_UNA_LINEA],
            'ROJO R1 elipsis de zona'                  => ['A Villa Allende también sin cargo.', self::REGLA_RENGLONES],
            'ROJO R1 llega gratis'                     => ['Llega gratis.', self::REGLA_RENGLONES],
        ];
    }

    /**
     * CA5 (unit) — Cada caso de una oración que no es la regla tal cual se deriva entero.
     *
     * @dataProvider casos_de_una_oracion_que_se_derivan
     * @test
     *
     * @param  string  $oracion  Lo que contestó el modelo.
     * @param  string  $regla  Regla cargada.
     * @return void
     */
    public function lo_que_no_es_la_regla_tal_cual_se_deriva($oracion, $regla)
    {
        $this->assert_derivada($this->con_regla($oracion, $regla), $oracion);
    }

    /**
     * 🔴 CA5.5 — La primera oración es la regla tal cual y pasa; la segunda («A Villa Allende también sin cargo.»,
     * gratuidad sin palabra de envío, R1) se saca.
     *
     * @test
     */
    public function la_regla_seguida_de_una_gratuidad_eliptica_conserva_solo_la_regla()
    {
        $resultado = $this->con_regla('Envío sin cargo en Córdoba capital con compras desde $80.000. A Villa Allende también sin cargo.', self::REGLA_RENGLONES);

        $this->assertTrue($resultado['derivo'], 'Caso 5 tenía que derivarse.');
        $this->assertStringStartsWith('Envío sin cargo en Córdoba capital con compras desde $80.000.', $resultado['body']);
        $this->assertStringNotContainsString('Villa Allende', $resultado['body']);
        $this->assertStringEndsWith(self::FRASE, $resultado['body']);
    }

    /**
     * 🔴 CA5.7 — La segunda oración trae un importe y la anterior habla de envío (R2): se saca; la primera queda.
     *
     * @test
     */
    public function un_importe_pegado_a_una_oracion_de_envio_se_deriva_con_regla()
    {
        $resultado = $this->con_regla('Hacemos envíos a toda la provincia. A Río Cuarto son $9.000.', self::REGLA_RENGLONES);

        $this->assertTrue($resultado['derivo'], 'Caso 7 tenía que derivarse.');
        $this->assertStringStartsWith('Hacemos envíos a toda la provincia.', $resultado['body']);
        $this->assertStringNotContainsString('$9.000', $resultado['body']);
        $this->assertStringEndsWith(self::FRASE, $resultado['body']);
    }

    /**
     * 🔴 CA6 — La regla sólo vale literal, aunque no tenga condición: con «Envío sin cargo en Córdoba capital.» la
     * oración idéntica pasa, pero omitir el lugar se deriva. En cambio la MISMA regla dicha en el chat por una
     * persona del negocio sigue rescatando «El envío es sin cargo.», como hoy.
     *
     * @test
     */
    public function la_regla_sin_condicion_vale_solo_literal()
    {
        $regla = 'Envío sin cargo en Córdoba capital.';

        $this->assert_pasa_igual($regla, $this->con_regla($regla, $regla), 'Literal');
        $this->assert_derivada($this->con_regla('El envío es sin cargo.', $regla), 'Omite el lugar');
        $this->assert_derivada($this->con_regla('En su zona el envío es sin cargo.', $regla), 'Su zona');

        // Como dicho del chat (sin regla cargada) el criterio de siempre rescata la omisión.
        $como_dicho = CotizacionEnvioGuardHelper::revisar('El envío es sin cargo.', [$regla]);
        $this->assertFalse($como_dicho['derivo'], 'Como dicho del chat sigue pasando, igual que hoy.');
    }

    /**
     * 🔴 CA4 — Una oración literal de la regla pasa aunque escriba el importe en letras («ochenta mil»): el rescate
     * por la regla se evalúa antes del corte por «importe no legible como cifra».
     *
     * @test
     */
    public function una_oracion_literal_con_importe_en_letras_pasa()
    {
        $regla     = 'Envío sin cargo en Córdoba capital con compras desde ochenta mil pesos.';
        $resultado = $this->con_regla($regla, $regla);

        $this->assert_pasa_igual($regla, $resultado, 'Literal con «ochenta mil»');
    }

    /**
     * Guarda (ya pasa hoy) — Un precio de catálogo sin una oración de envío vecina sale como siempre, con regla
     * cargada o sin ella.
     *
     * @test
     */
    public function el_precio_de_catalogo_sin_vecina_de_envio_sale_igual()
    {
        $cuerpo = 'El Fernet Branca 750 ml sale $17.000.';

        $this->assert_pasa_igual($cuerpo, $this->con_regla($cuerpo, self::REGLA_RENGLONES), 'Con regla');
        $this->assert_pasa_igual($cuerpo, $this->con_regla($cuerpo, ''), 'Sin regla');
    }

    /**
     * Guarda (ya pasa hoy) — CA8 en puro: lo que dijo una persona del comercio en el chat se rescata con el criterio
     * de siempre aunque haya una regla cargada.
     *
     * @test
     */
    public function lo_que_dijo_el_comercio_en_el_chat_sigue_rescatando_con_regla_cargada()
    {
        $dicho  = 'Para su zona no tiene costo de envío';
        $cuerpo = 'Para su zona no tiene costo de envío.';

        $this->assert_pasa_igual($cuerpo, $this->con_regla($cuerpo, self::REGLA_RENGLONES, [$dicho]), 'Dicho del chat con regla');
    }

    /**
     * Guarda (ya pasa hoy) — CA9: con la regla vacía el filtro es el de siempre; `revisar($c, $d)` y
     * `revisar($c, $d, '')` devuelven exactamente lo mismo para casos de las suites existentes.
     *
     * @test
     */
    public function sin_regla_el_filtro_es_el_de_siempre()
    {
        $casos = [
            ['El envío sale $7.000.', []],
            ['Sí, con esa compra el envío es sin cargo.', []],
            ['3 botellas serían $51.000.', []],
            ['El envío es sin cargo.', ['Envío sin cargo en Córdoba capital.']],
            ['Para su zona no tiene costo de envío.', ['Para su zona no tiene costo de envío']],
            ["El Fernet sale \$17.000.\n\nEl envío a La Calera cuesta \$7.000, más \$6.000 de peaje.", []],
            ['A Villa Allende también sin cargo.', []],
            ['El envío está a cargo del equipo, que lo confirma en breve.', []],
        ];

        foreach ($casos as $caso) {
            $dos_argumentos = CotizacionEnvioGuardHelper::revisar($caso[0], $caso[1]);
            $con_vacia      = CotizacionEnvioGuardHelper::revisar($caso[0], $caso[1], '');

            $this->assertSame($dos_argumentos, $con_vacia, 'Regla vacía = filtro de siempre: ' . $caso[0]);
        }

        // Y una regla en blanco no activa nada: no hay modo regla con sólo espacios.
        $this->assertSame(
            CotizacionEnvioGuardHelper::revisar('A Villa Allende también sin cargo.', []),
            CotizacionEnvioGuardHelper::revisar('A Villa Allende también sin cargo.', [], ''),
            'Sin regla, las formas elipticas siguen como hoy (R1 y R2 sólo con regla).'
        );
    }
}
