<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Client;
use App\Models\Provider;

/**
 * EL CLIENTE (O PROVEEDOR) QUE YA EXISTÍA Y EL ASISTENTE DIO POR INEXISTENTE (misión asistente-diario-20261220, Y1).
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 210, mensajes 1255–1270). El dueño pidió «$500.000 a cuenta corriente de
 * TRASCARTON». El cliente existía («TRASCARTON DIEGO WALTER GOLDBERG», CUIT 20235859131, Monotributista), pero el
 * asistente dijo «no tengo ningún proveedor/cliente con ese nombre», le pidió el CUIT y la condición de IVA cuatro
 * veces y cerró con «El cliente ya quedó creado, con CUIT 20235859131 y condición Monotributista»: no se creó ningún
 * cliente, el pago cayó en el que ya estaba.
 *
 * Este helper junta lo que hace falta para que no vuelva a pasar:
 *  - las COINCIDENCIAS PARCIALES (alguna palabra distintiva del pedido dentro del nombre) y la OTRA ENTIDAD
 *    (un proveedor vacío nombra al cliente que coincide, y al revés), que viajan en las consultas vacías;
 *  - la guarda `existencia_negada`: «no tengo ningún cliente con ese nombre» sin haber llamado a la consulta en el turno;
 *  - la guarda `alta_inexistente`: «el cliente ya quedó creado» sin ninguna acción de alta en el turno. 🔴 Corre aunque
 *    haya otra acción confirmada (clase §6112 de APRENDER_NO_PARCHEAR: la guarda de «cualquier carga» tenía de puerta
 *    justo eso, y el pago confirmado la dejaba pasar).
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class ContraparteIaHelper
{
    /** Identificadores de las guardas en AsistenteIaService::GUARDAS_DE_VERACIDAD. */
    const GUARDA_EXISTENCIA = 'existencia_negada';
    const GUARDA_ALTA       = 'alta_inexistente';

    /** Cuántas coincidencias parciales viajan como máximo. */
    const TOPE_PARCIALES = 5;

    /** Largo mínimo de una palabra para contar como «distintiva» en las coincidencias parciales. */
    const LARGO_MINIMO_DE_PALABRA = 4;

    /** Las palabras de relleno de un pedido sobre una cuenta: no identifican a nadie (normalizadas, sin tildes). */
    const PALABRAS_DE_RELLENO = ['cuenta', 'corriente', 'cliente', 'clientes', 'proveedor', 'proveedores', 'pago', 'pagos', 'cobro', 'cobros', 'del', 'para', 'sobre', 'saldo'];

    /** Lo que se le agrega a la nota cuando no hay ningún cliente ni proveedor que se parezca. */
    const NOTA_SIN_NOMBRES = 'Antes de decir que no existe mirá coincidencias_parciales y %s: si hay alguno, preguntá si es ése, nombrándolo como está cargado; nunca propongas un alta sin preguntarlo.';

    /** El aviso que reemplaza las oraciones que niegan la existencia sin haber buscado. */
    const AVISO_EXISTENCIA = 'No pude confirmar si ese %s está cargado: decime el nombre como lo tenés y lo busco.';

    /** El aviso que reemplaza el alta inventada cuando el pago cayó en un cliente que ya estaba. */
    const AVISO_YA_ESTABA = 'Ese cliente ya estaba cargado en el sistema: no di de alta ninguno.';

    /** El aviso que reemplaza el alta inventada cuando no hay ningún pago en el turno. */
    const AVISO_SIN_ALTA = 'No di de alta ningún cliente ni proveedor.';

    /**
     * «No tengo ningún cliente», «no encontré ese proveedor», «no aparece ningún cliente», sobre el texto normalizado
     * (minúsculas, sin tildes ni signos). Entre el verbo y la entidad sólo van determinantes y «cargado»: «no tengo el CUIT del cliente»
     * no es una negación de existencia, ni «no tengo ningún cliente con deuda» (eso es una lista vacía, no un nombre que no existe).
     */
    const NIEGA_QUE_EXISTA = '/\bno (?:tengo|tenes|encontre|encuentro|aparece|aparecen|figura|figuran|existe|existen)\b (?:(?:cargad[oa]s?|registrad[oa]s?|ningun|ninguna|ese|esa|este|esta|un|una|el|la|al|a|dado de alta)\s)*(cliente|proveedor)\b(?! (?:que (?!se llame)|nuevos?\b|nuevas?\b|sin\b|con (?!ese |esa |el nombre|la razon)|en (?!el sistema|la base)|por\b|para\b|de (?:hoy|ayer|este|esta|la semana|el mes)\b|hoy\b|este\b|esta\b))|\b(cliente|proveedor) (?:ya )?no (?:existe|esta cargad[oa]|aparece|figura)\b/';

    /** Una venta, compra, pedido o comprobante concreto del que se dice que le falta el cliente: no es negar que el cliente exista. */
    const FALTA_EN_UN_COMPROBANTE = '/\ben (?:esa|esta|la|el|ese|este|dicha|dicho|aquella|aquel) (?:venta|compra|pedido|presupuesto|factura|comprobante|ticket|cuenta|pago|remito|nota|orden)\b/';

    /** Las herramientas de lectura que, si el turno las usó, ya miraron clientes, proveedores, cuentas, compras o ventas. */
    const HERRAMIENTAS_DE_LECTURA_DE_CONTRAPARTES = '/^(?:consultar|buscar|exportar|contar|resumir)_.*(?:cliente|proveedor|cuenta|compra|venta|deuda|saldo|quien_compro|presupuesto|pedido)/';

    /** «El cliente ya quedó creado», «quedó dado de alta el proveedor», sobre el texto normalizado. */
    const AFIRMA_ALTA_POR_ESTADO = '/^(?:(?:listo|perfecto|genial|dale|ok|bueno|y|ya|entonces|asi)\s)*(?:(?:el|ese|este|un|nuevo|tu|su)\s)*(?:cliente|proveedor)(?: ya)?(?: (?!no\b)[a-z0-9]+){0,4}? (?:ya )?(?:quedo|queda|fue) (?:ya )?(?:creado|creada|dado de alta|dada de alta|agregado|agregada)\b/';

    /** Lo que, después de «queda creado», lo vuelve una oferta y no una afirmación («cuando confirmes»). */
    const OFERTA_POSTERIOR = '/\s(?:cuando|apenas|si|una vez que|despues de)\s/';

    /** «Di de alta al cliente», «creé el cliente», «agregué un proveedor» (sólo con un determinante en el medio), sobre el texto normalizado. */
    const AFIRMA_ALTA_POR_ACCION = '/\b(?:di de alta|dimos de alta|cree|creamos)\b (?:(?:a|al|el|un|una|este|ese|nuevo)\s)*(?:cliente|proveedor)\b|\b(?:lo|la) (?:cree|di de alta|dimos de alta) como (?:nuevo )?(?:cliente|proveedor)\b/';

    /** Lo que, antes en la oración, desarma la afirmación: una negación, un condicional, una oferta. */
    const DESARMA = '/(?:^|\s)(?:no|nunca|ni|si|cuando|queres que|quieres que|puedo|podria|antes de|para que)\s/';

    // ------------------------------------------------------------------------------------------
    // Las consultas vacías: coincidencias parciales y la otra entidad
    // ------------------------------------------------------------------------------------------

    /**
     * Las palabras distintivas de un pedido: normalizadas, de al menos LARGO_MINIMO_DE_PALABRA letras y sin las de relleno
     * («cuenta corriente de TRASCARTON» → [trascarton]).
     *
     * @param  string  $texto
     * @return array<int, string>
     */
    public static function palabras_distintivas($texto)
    {
        $palabras = [];

        foreach (explode(' ', VeracidadDelTurnoIaHelper::normalizar($texto)) as $palabra) {

            $palabra = trim($palabra, '$');

            if (strlen($palabra) >= self::LARGO_MINIMO_DE_PALABRA && ! in_array($palabra, self::PALABRAS_DE_RELLENO, true)) {
                $palabras[] = $palabra;
            }
        }

        return array_values(array_unique($palabras));
    }

    /**
     * Hasta TOPE_PARCIALES filas donde ALGUNA palabra distintiva del pedido aparece en alguna de las columnas (el nombre, la
     * razón social). Sirve cuando la frase entera no encaja en ningún nombre porque trae relleno («cuenta corriente de X»).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query  Ya acotada al dueño (y con los `with` que el llamador necesite).
     * @param  string  $texto  Lo que dijo la persona.
     * @param  array<int, string>  $columnas  Las columnas donde buscar; las pone el código, nunca la persona.
     * @return \Illuminate\Support\Collection  Modelos; vacía si ninguna palabra alcanza.
     */
    public static function coincidencias_parciales($query, $texto, array $columnas)
    {
        $palabras = self::palabras_distintivas($texto);

        if (! count($palabras) || ! count($columnas)) {
            return collect();
        }

        $query->where(function ($sub) use ($palabras, $columnas) {

            foreach ($palabras as $palabra) {

                foreach ($columnas as $columna) {
                    $sub->orWhere($columna, 'LIKE', '%' . addcslashes($palabra, '%_\\') . '%');
                }
            }
        });

        return $query->orderBy($columnas[0])->limit(self::TOPE_PARCIALES)->get();
    }

    /**
     * Los clientes del dueño que coinciden en parte con el pedido, con lo que el modelo necesita para preguntar «¿es ése?».
     *
     * @param  int  $owner_id
     * @param  string  $texto
     * @return array<int, array{id: int, nombre: string, cuit: string, condicion_iva: string, saldo: float}>
     */
    public static function clientes_que_coinciden($owner_id, $texto)
    {
        $clientes = self::coincidencias_parciales(
            Client::query()->where('user_id', (int) $owner_id)->with('iva_condition'),
            $texto,
            ['name', 'razon_social']
        );

        $saldos = ConsultasSistemaIaHelper::saldos_en_pesos_de_clientes((int) $owner_id, $clientes->pluck('id')->all());

        $filas = [];

        foreach ($clientes as $cliente) {

            $filas[] = [
                'id'            => (int) $cliente->id,
                'nombre'        => (string) $cliente->name,
                'cuit'          => (string) ($cliente->cuit ?? ''),
                'condicion_iva' => $cliente->iva_condition ? (string) $cliente->iva_condition->name : '',
                'saldo'         => isset($saldos[(int) $cliente->id]) ? $saldos[(int) $cliente->id] : 0,
            ];
        }

        return $filas;
    }

    /**
     * Los clientes que coinciden en parte, para quien buscó un PROVEEDOR: sólo id, nombre y saldo (sin CUIT ni condición de IVA,
     * que son datos de la ficha del cliente y requieren leer clientes).
     *
     * @param  int  $owner_id
     * @param  string  $texto
     * @return array<int, array{id: int, nombre: string, saldo: float}>
     */
    public static function clientes_de_la_otra_entidad($owner_id, $texto)
    {
        $filas = [];

        foreach (self::clientes_que_coinciden($owner_id, $texto) as $fila) {
            $filas[] = ['id' => $fila['id'], 'nombre' => $fila['nombre'], 'saldo' => $fila['saldo']];
        }

        return $filas;
    }

    /**
     * Los proveedores del dueño que coinciden en parte con el pedido.
     *
     * @param  int  $owner_id
     * @param  string  $texto
     * @return array<int, array{id: int, nombre: string}>
     */
    public static function proveedores_que_coinciden($owner_id, $texto)
    {
        $filas = [];

        foreach (self::coincidencias_parciales(Provider::query()->where('user_id', (int) $owner_id), $texto, ['name']) as $proveedor) {
            $filas[] = ['id' => (int) $proveedor->id, 'nombre' => (string) $proveedor->name];
        }

        return $filas;
    }

    /**
     * El envoltorio de `consultar_clientes` cuando no encontró nada: la lista vacía, las coincidencias parciales, los parecidos
     * (errores de tipeo), los proveedores que coinciden y la nota que le prohíbe decir «no existe» sin mirarlos.
     * Conserva `encontrados` y `parecidos` de siempre (T133).
     *
     * @param  int  $owner_id
     * @param  string  $busqueda
     * @param  array  $parecidos  Lo que devolvió BusquedaPorPalabrasIaHelper::parecidos().
     * @return array<string, mixed>
     */
    public static function clientes_sin_resultados($owner_id, $busqueda, array $parecidos)
    {
        $nota = 'Ningún cliente se llama «' . $busqueda . '». ' . sprintf(self::NOTA_SIN_NOMBRES, 'proveedores_que_coinciden');

        if (count($parecidos)) {
            $nota .= ' También hay parecidos (puede estar mal escrito o dictado): nombralos como están cargados y nunca elijas uno sin que te lo confirmen.';
        }

        return [
            'encontrados'                => 0,
            'clientes'                   => [],
            'coincidencias_parciales'    => self::clientes_que_coinciden($owner_id, $busqueda),
            'parecidos'                  => $parecidos,
            'proveedores_que_coinciden'  => self::proveedores_que_coinciden($owner_id, $busqueda),
            'nota'                       => $nota,
        ];
    }

    /**
     * Lo que `consultar_proveedores` suma a su envoltorio vacío: las coincidencias parciales y los clientes que coinciden.
     *
     * @param  int  $owner_id
     * @param  string  $busqueda
     * @return array<string, mixed>  `coincidencias_parciales`, `clientes_que_coinciden` y la nota extendida (`nota_de_la_otra_entidad`).
     */
    public static function proveedores_sin_resultados($owner_id, $busqueda)
    {
        return [
            'coincidencias_parciales' => self::proveedores_que_coinciden($owner_id, $busqueda),
            'clientes_que_coinciden'  => self::clientes_de_la_otra_entidad($owner_id, $busqueda),
            'nota_de_la_otra_entidad' => sprintf(self::NOTA_SIN_NOMBRES, 'clientes_que_coinciden'),
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Guarda `existencia_negada`: «no existe» sin haber buscado
    // ------------------------------------------------------------------------------------------

    /**
     * Las entidades (cliente / proveedor) cuya existencia niega alguna oración del texto, en el orden en que aparecen.
     *
     * @param  string  $saneado
     * @return array<int, string>
     */
    public static function entidades_negadas($saneado)
    {
        $entidades = [];

        VeracidadDelTurnoIaHelper::alguna_oracion($saneado, function ($oracion) use (&$entidades) {

            $entidad = self::entidad_que_niega_la_oracion($oracion);

            if ($entidad !== '' && ! in_array($entidad, $entidades, true)) {
                $entidades[] = $entidad;
            }

            return false;
        });

        return $entidades;
    }

    /**
     * true si el texto niega que exista un cliente (o proveedor) y el turno no llamó a la consulta de esa entidad.
     *
     * @param  string  $saneado
     * @param  array<int, string>  $herramientas_pedidas  Las herramientas que el modelo pidió en el turno.
     * @return bool
     */
    public static function niega_sin_haber_buscado($saneado, array $herramientas_pedidas)
    {
        return count(self::entidades_sin_buscar($saneado, $herramientas_pedidas)) > 0;
    }

    /**
     * La nota del reintento de la guarda `existencia_negada`.
     *
     * @param  string  $saneado  El texto que el modelo escribió (para saber si hablaba de un cliente o de un proveedor).
     * @param  array<int, string>  $herramientas_pedidas
     * @return string
     */
    public static function nota_para_reintentar($saneado, array $herramientas_pedidas = [])
    {
        $entidades = self::entidades_sin_buscar($saneado, $herramientas_pedidas);
        $entidad   = count($entidades) ? $entidades[0] : 'cliente';

        return '[El sistema revisó tu respuesta: Dijiste que no existe un ' . $entidad . ' sin buscarlo en este turno. '
            . 'Llamá a consultar_' . ($entidad === 'cliente' ? 'clientes' : 'proveedores') . ' con la palabra más distintiva del nombre '
            . '(por ejemplo «TRASCARTON», sin «cuenta corriente») antes de contestar. '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * El texto sin las oraciones que niegan la existencia sin haberla buscado, con el aviso verdadero.
     *
     * @param  string  $texto
     * @param  array<int, string>  $herramientas_pedidas
     * @return string
     */
    public static function sin_la_existencia_negada($texto, array $herramientas_pedidas = [])
    {
        $entidades = self::entidades_sin_buscar($texto, $herramientas_pedidas);

        $aviso = sprintf(self::AVISO_EXISTENCIA, count($entidades) ? $entidades[0] : 'cliente');

        return VeracidadDelTurnoIaHelper::sin_las_oraciones($texto, function ($oracion) use ($entidades) {
            return in_array(self::entidad_que_niega_la_oracion($oracion), $entidades, true);
        }, $aviso);
    }

    // ------------------------------------------------------------------------------------------
    // Guarda `alta_inexistente`: «el cliente quedó creado» sin ningún alta en el turno
    // ------------------------------------------------------------------------------------------

    /**
     * true si el texto afirma un alta de cliente o proveedor y el mensaje no tiene ninguna acción de alta de esas entidades (en ningún estado).
     *
     * 🔴 NO MIRA SI HAY «ALGUNA» ACCIÓN CONFIRMADA: el pago que cayó en el cliente existente estaba confirmado y por eso la
     * guarda de carga dejaba pasar «el cliente quedó creado» (clase §6112, el escape de la guarda era la puerta).
     *
     * @param  string  $saneado
     * @param  AiMessage  $assistant_message
     * @return bool
     */
    public static function afirma_un_alta_que_no_se_hizo($saneado, AiMessage $assistant_message)
    {
        return self::afirma_un_alta($saneado) && ! self::hubo_un_alta($assistant_message);
    }

    /**
     * true si alguna oración del texto afirma haber dado de alta un cliente o un proveedor.
     *
     * @param  string  $saneado
     * @return bool
     */
    public static function afirma_un_alta($saneado)
    {
        return VeracidadDelTurnoIaHelper::alguna_oracion($saneado, function ($oracion) {
            return self::oracion_afirma_un_alta($oracion);
        });
    }

    /**
     * La nota del reintento de la guarda `alta_inexistente`.
     *
     * @return string
     */
    public static function nota_para_reintentar_el_alta()
    {
        return '[El sistema revisó tu respuesta: No diste de alta ningún cliente ni proveedor en este turno. '
            . 'Si el pago cayó en uno que ya estaba cargado, decí eso. '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * El texto sin las oraciones que afirman un alta que no existe. Con un pago en el turno, el cliente era uno que ya estaba cargado.
     *
     * @param  string  $texto
     * @param  AiMessage|null  $assistant_message
     * @return string
     */
    public static function sin_el_alta_inventada($texto, $assistant_message)
    {
        $hay_pago = $assistant_message instanceof AiMessage
            && AiMessageAction::where('ai_message_id', $assistant_message->id)->where('tipo', AiMessageAction::TIPO_PAGO)->exists();

        return VeracidadDelTurnoIaHelper::sin_las_oraciones($texto, function ($oracion) {
            return self::oracion_afirma_un_alta($oracion);
        }, $hay_pago ? self::AVISO_YA_ESTABA : self::AVISO_SIN_ALTA);
    }

    // ------------------------------------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------------------------------------

    /**
     * Las entidades negadas en el texto cuya herramienta de consulta no se llamó en el turno.
     *
     * @param  string  $texto
     * @param  array<int, string>  $herramientas_pedidas
     * @return array<int, string>
     */
    protected static function entidades_sin_buscar($texto, array $herramientas_pedidas)
    {
        $sin_buscar = [];

        $entidades = self::entidades_negadas($texto);

        // Otra consulta de lectura del turno (cuentas, ventas, compras, quién compró…) ya miró clientes o proveedores.
        foreach ($herramientas_pedidas as $herramienta) {

            if (preg_match(self::HERRAMIENTAS_DE_LECTURA_DE_CONTRAPARTES, (string) $herramienta)) {

                return [];
            }
        }

        foreach ($entidades as $entidad) {

            $herramienta = $entidad === 'cliente' ? 'consultar_clientes' : 'consultar_proveedores';

            if (! in_array($herramienta, $herramientas_pedidas, true)) {
                $sin_buscar[] = $entidad;
            }
        }

        return $sin_buscar;
    }

    /**
     * 'cliente' | 'proveedor' si la oración niega que exista; '' si no (una pregunta tampoco).
     *
     * @param  string  $oracion
     * @return string
     */
    protected static function entidad_que_niega_la_oracion($oracion)
    {
        if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {
            return '';
        }

        $normalizada = VeracidadDelTurnoIaHelper::normalizar($oracion);

        if (preg_match(self::FALTA_EN_UN_COMPROBANTE, $normalizada) || ! preg_match(self::NIEGA_QUE_EXISTA, $normalizada, $m)) {
            return '';
        }

        // El grupo 1 es la entidad de «no tengo ningún cliente»; el 2, la de «el cliente no existe».
        return isset($m[2]) && $m[2] !== '' ? $m[2] : $m[1];
    }

    /**
     * true si la oración afirma un alta de cliente o proveedor (y no la niega, la ofrece ni la pregunta).
     *
     * @param  string  $oracion
     * @return bool
     */
    protected static function oracion_afirma_un_alta($oracion)
    {
        if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {
            return false;
        }

        $n = VeracidadDelTurnoIaHelper::normalizar($oracion);

        foreach ([self::AFIRMA_ALTA_POR_ESTADO, self::AFIRMA_ALTA_POR_ACCION] as $patron) {

            if (preg_match($patron, $n, $coincidencia, PREG_OFFSET_CAPTURE)
                && ! preg_match(self::DESARMA, ' ' . substr($n, 0, $coincidencia[0][1]))
                && ! preg_match(self::OFERTA_POSTERIOR, ' ' . substr($n, $coincidencia[0][1] + strlen($coincidencia[0][0])))) {
                return true;
            }
        }

        return false;
    }

    /**
     * true si el mensaje tiene una acción de alta de un cliente o un proveedor, en cualquier estado.
     *
     * @param  AiMessage  $assistant_message
     * @return bool
     */
    protected static function hubo_un_alta(AiMessage $assistant_message)
    {
        foreach (AiMessageAction::where('ai_message_id', $assistant_message->id)->where('tipo', AiMessageAction::TIPO_ALTA)->get() as $accion) {

            $datos = is_array($accion->datos) ? $accion->datos : [];

            if (isset($datos['entidad']) && in_array($datos['entidad'], ['client', 'provider'], true)) {
                return true;
            }
        }

        return false;
    }
}
