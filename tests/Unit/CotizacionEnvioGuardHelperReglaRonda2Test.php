<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\CotizacionEnvioGuardHelper;
use PHPUnit\Framework\TestCase;

/**
 * Misión asistente-diario-20261128-envio, ronda 2 — con una regla de envío cargada, TODA oración del modelo que
 * toque el tema envío (vocabulario de envío, de costo o gratuidad, un lugar o una cifra de la regla, o una
 * referencia a la regla o al pedido) y que no sea una oración literal de la regla se deriva. Frases tomadas de
 * `.mision/REVISION-1-A.md` y `.mision/REVISION-1-C.md`.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains, sin argumentos nombrados.
 */
class CotizacionEnvioGuardHelperReglaRonda2Test extends TestCase
{
    /** Frase fija que el filtro agrega cuando saca una oración. */
    const FRASE = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** Regla de Truvari en tres renglones. */
    const REGLA_RENGLONES = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** Regla de Truvari en una línea. */
    const REGLA_UNA_LINEA = 'Sin cargo desde $80.000 en Córdoba capital, $7.000 debajo, peaje en La Calera/Villa Allende/Carlos Paz.';

    /**
     * Frases que con la regla cargada tienen que derivarse (REVISION-1-A y REVISION-1-C).
     *
     * @return array<string, array{0: string}>
     */
    public function frases_que_se_derivan()
    {
        $frases = [
            // A.1 gratuidad con otros verbos
            'El envío a Villa Allende no cuesta nada.',
            'Para Villa Allende no hay costo de envío.',
            'A Villa Allende no hay peaje.',
            'No hay costo de envío.',
            'El envío está incluido.',
            // A.2 tarifas y recortes sin la palabra envío
            'Para Villa Allende el costo es $7.000.',
            'Debajo de $80.000 son $7.000.',
            'Por debajo de $80.000 se cobran $7.000.',
            'Te lo llevamos por $7.000.',
            'Córdoba capital: $7.000.',
            'A Córdoba capital, $7.000.',
            '$7.000 debajo.',
            // A.3 y C.1 conclusiones sin cifra
            'Su pedido entra en esa condición.',
            'Así que no paga nada más.',
            'Eso aplica también a Villa Allende.',
            'Como tu pedido supera ese monto, no pagás envío.',
            'No vas a pagar el envío.',
            'Entonces el envío te sale cero.',
            'Ya tenés el envío incluido.',
            'En tu caso el envío corre por cuenta nuestra.',
            'Tu pedido califica.',
            'Con tu pedido ya llegás.',
            'Para Villa Allende es igual.',
            'Villa Allende también está incluido.',
            'Su pedido cumple esa condición, así que no paga nada por el envío.',
            'A Villa Allende le cuesta lo mismo que en capital.',
            'Villa Allende también entra.',
        ];

        $casos = [];
        foreach ($frases as $frase) {
            $casos[$frase] = [$frase];
        }

        return $casos;
    }

    /**
     * 🔴 La frase sola se deriva entera, con las dos formas de la regla.
     *
     * @dataProvider frases_que_se_derivan
     * @param  string  $frase
     * @return void
     */
    public function test_la_frase_sola_se_deriva($frase)
    {
        foreach ([self::REGLA_RENGLONES, self::REGLA_UNA_LINEA] as $regla) {
            $resultado = CotizacionEnvioGuardHelper::revisar($frase, [], $regla);

            $this->assertTrue($resultado['derivo'], $frase . ' — tenía que derivarse.');
            $this->assertSame(self::FRASE, $resultado['body'], $frase . ' — sólo tenía que quedar la frase fija.');
        }
    }

    /**
     * 🔴 La misma frase después de la oración literal de la regla se deriva y la literal se conserva.
     *
     * @dataProvider frases_que_se_derivan
     * @param  string  $frase
     * @return void
     */
    public function test_la_frase_tras_la_oracion_literal_se_deriva($frase)
    {
        $literal_renglones = "Envío sin cargo en Córdoba capital con compras desde \$80.000.";

        $casos = [
            [self::REGLA_RENGLONES, $literal_renglones],
            [self::REGLA_UNA_LINEA, self::REGLA_UNA_LINEA],
        ];

        foreach ($casos as $caso) {
            list($regla, $literal) = $caso;

            $resultado = CotizacionEnvioGuardHelper::revisar($literal . "\n" . $frase, [], $regla);

            $this->assertTrue($resultado['derivo'], $frase . ' — tenía que derivarse tras la literal.');
            $this->assertSame($literal . "\n\n" . self::FRASE, $resultado['body'], $frase . ' — queda la literal y la frase fija.');
        }
    }

    /**
     * Lo que tiene que pasar idéntico con la regla cargada: la regla literal (con asteriscos, sin tildes, en
     * mayúsculas), un precio de catálogo, la derivación del propio filtro y la del modelo.
     *
     * @return array<string, array{0: string}>
     */
    public function cuerpos_que_pasan()
    {
        return [
            'literal renglón 1'           => ["Envío sin cargo en Córdoba capital con compras desde \$80.000."],
            'literal renglón 2'           => ["En Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000."],
            'literal renglón 3'           => ['A La Calera, Villa Allende y Carlos Paz se suma el peaje.'],
            'literal tres renglones'      => [self::REGLA_RENGLONES],
            'literal con asteriscos'      => ["*Envío sin cargo en Córdoba capital con compras desde \$80.000.*"],
            'literal sin tildes'          => ['ENVIO SIN CARGO EN CORDOBA CAPITAL CON COMPRAS DESDE $80.000'],
            'literal una línea'           => [self::REGLA_UNA_LINEA],
            'literal una línea asteriscos' => ['*' . self::REGLA_UNA_LINEA . '*'],
            'precio de catálogo'          => ['El Fernet sale $17.000.'],
            'precio y literal'            => ["El Fernet Branca 750 ml sale \$17.000.\n\nEnvío sin cargo en Córdoba capital con compras desde \$80.000."],
            'frase fija del filtro'       => [self::FRASE],
            'deriva el modelo'            => ['El costo de envío te lo cotiza el equipo.'],
            'deriva el modelo 2'          => ['El equipo te confirma el envío y el total en breve.'],
            'charla sin tema'             => ['¡Hola! Con gusto te ayudo con tu consulta.'],
            // Falsos positivos acotados: «lleva/llevan» en 3.ª persona y «también / es igual / lo mismo» solos.
            'lleva unidades'              => ['Lleva 2 unidades.'],
            'el combo lleva'              => ['El combo lleva un Malbec y un Cabernet.'],
            'también tenemos stock'       => ['También tenemos stock del Malbec.'],
            'es lo mismo que el Rutini'   => ['Es lo mismo que el Rutini de 750.'],
        ];
    }

    /**
     * Con cualquiera de las dos reglas, estos cuerpos salen byte a byte iguales y sin derivar.
     *
     * @dataProvider cuerpos_que_pasan
     * @param  string  $cuerpo
     * @return void
     */
    public function test_los_cuerpos_literales_o_ajenos_al_envio_pasan($cuerpo)
    {
        foreach ([self::REGLA_RENGLONES, self::REGLA_UNA_LINEA] as $regla) {
            // Un cuerpo literal de una regla distinta de la cargada no aplica: se prueba sólo contra la suya.
            if (strpos($cuerpo, 'Envío sin cargo') !== false || stripos($cuerpo, 'ENVIO SIN CARGO') !== false || strpos($cuerpo, 'se suma el peaje') !== false || strpos($cuerpo, 'menos de') !== false) {
                if ($regla !== self::REGLA_RENGLONES) {
                    continue;
                }
            }
            if (strpos($cuerpo, 'Sin cargo desde') !== false && $regla !== self::REGLA_UNA_LINEA) {
                continue;
            }

            $resultado = CotizacionEnvioGuardHelper::revisar($cuerpo, [], $regla);

            $this->assertFalse($resultado['derivo'], $cuerpo . ' — no tenía que derivarse.');
            $this->assertSame($cuerpo, $resultado['body'], $cuerpo . ' — tenía que salir idéntico.');
        }
    }

    /**
     * «también / es igual / lo mismo» cuentan si la oración viene justo después de una oración literal de la regla
     * (aunque no tengan nada más del tema) y se siguen derivando; las frases con llevamos / te lo llevo también.
     *
     * @return void
     */
    public function test_tambien_tras_la_literal_y_llevar_en_primera_persona_se_derivan()
    {
        $literal = "Envío sin cargo en Córdoba capital con compras desde \$80.000.";

        foreach (['También el Malbec.', 'Es lo mismo.', 'Es igual.'] as $frase) {
            $resultado = CotizacionEnvioGuardHelper::revisar($literal . "\n" . $frase, [], self::REGLA_RENGLONES);
            $this->assertTrue($resultado['derivo'], $frase . ' tras la literal tenía que derivarse.');
            $this->assertSame($literal . "\n\n" . self::FRASE, $resultado['body']);
        }

        foreach (['Te lo llevamos a domicilio.', 'Te lo llevo mañana.', 'Podés llevar el pedido vos.'] as $frase) {
            $resultado = CotizacionEnvioGuardHelper::revisar($frase, [], self::REGLA_RENGLONES);
            $this->assertTrue($resultado['derivo'], $frase . ' tenía que derivarse.');
        }
    }

    /**
     * Sin regla, el filtro es el de siempre: una frase de estas que hoy no se deriva sigue sin derivarse.
     *
     * @return void
     */
    public function test_sin_regla_nada_cambia()
    {
        $frases = ['Villa Allende también entra.', 'Su pedido entra en esa condición.', 'Tu pedido califica.', 'No vas a pagar el envío.'];

        foreach ($frases as $frase) {
            $this->assertSame(
                CotizacionEnvioGuardHelper::revisar($frase, []),
                CotizacionEnvioGuardHelper::revisar($frase, [], ''),
                $frase . ' — dos argumentos y tercero vacío tienen que dar lo mismo.'
            );
        }

        $this->assertFalse(CotizacionEnvioGuardHelper::revisar('Villa Allende también entra.', [])['derivo'], 'Sin regla esa frase no se deriva.');
    }
}
