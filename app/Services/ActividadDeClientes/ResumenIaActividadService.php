<?php

namespace App\Services\ActividadDeClientes;

use App\Http\Controllers\Helpers\AiTokenUsageHelper;
use App\Http\Controllers\Helpers\asistente_ia\ModelosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ProveedorIaHelper;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * La lectura en criollo de lo que un cliente hizo en la tienda online: el párrafo que va ARRIBA de
 * todo en el modal de actividad. Molde exacto de ResumenIaOfertasService.
 *
 * -------------------------------------------------------------------------------------------
 * 🔴 LA IA NO RECALCULA NADA: LEE LO QUE YA SE CALCULÓ
 * -------------------------------------------------------------------------------------------
 *
 * Todo lo que viaja en el prompt sale de ActividadDeClientesService, que ya leyó la tabla que
 * corresponde según la antigüedad pedida y ya resolvió los totales. Acá la IA no tiene ninguna
 * fórmula con qué inventar un número: recibe los contadores hechos y lo único que hace es contarlos
 * en dos o tres oraciones y decir de qué le conviene hablarle al cliente. Y el prompt se lo dice
 * textual ("no inventes ni recalcules ningún número"), porque un número inventado en esta pantalla
 * no se ve raro: se ve plausible, y el comerciante sale a llamar al cliente con él.
 *
 * -------------------------------------------------------------------------------------------
 * 🔴 ES SINCRÓNICA A PROPÓSITO, Y NO UN JOB
 * -------------------------------------------------------------------------------------------
 *
 * Molde: WhatsappChatController::summary() — un endpoint que llama a la IA desde el request y
 * devuelve el texto sin persistir nada. El modal no puede quedar esperando a un worker: se abre, se
 * lee y se cierra. Lo único que queda escrito de esta llamada es la fila de `ai_token_usages`.
 *
 * -------------------------------------------------------------------------------------------
 * 🔴 armar_datos() Y armar_prompt() VAN SEPARADOS
 * -------------------------------------------------------------------------------------------
 *
 * Igual que en ofertas (ResumenIaOfertasService:20-23). Acá el bloque de datos no se guarda en
 * `ai_conversations.contexto`, pero la separación se mantiene por el mismo motivo de fondo: los
 * DATOS tienen que poder viajar SIN la instrucción de redacción pegada, para que el día que alguien
 * quiera charlar sobre ellos no herede además la orden de escribir un párrafo de cinco oraciones.
 * Hay un test que lo blinda: armar_datos() no puede contener ninguna de las palabras con las que se
 * redacta.
 *
 * -------------------------------------------------------------------------------------------
 * QUIÉN PAGA Y QUIÉN APRETÓ EL BOTÓN
 * -------------------------------------------------------------------------------------------
 *
 * El consumo se registra SIEMPRE, con un `proceso` propio ('actividad_cliente') distinto de los que
 * ya existen: el gasto tiene otro dueño y hay que poder distinguirlo al mirar los números. `user_id`
 * es el comercio y `auth_user_id` es el empleado que apretó el botón (mismo criterio y mismo motivo
 * que WhatsappChatController::suggest():620-625). AiTokenUsageHelper::registrar() nunca lanza, así
 * que no hace falta envolverla: una falla de contabilidad no puede voltear un resumen que el
 * operador ya está esperando en pantalla.
 *
 * PHP 7.4: sin match, ?->, str_contains ni #[...].
 */
class ResumenIaActividadService
{
    /**
     * Techo de tokens de la respuesta. Más bajo que el de ofertas (2500) porque acá la IA devuelve
     * UN PÁRRAFO, no una decisión por línea.
     */
    const MAX_TOKENS = 700;

    /** Timeout de la llamada HTTP a DeepSeek, en segundos. */
    const TIMEOUT_SEGUNDOS = 60;

    /** Proceso con el que se imputa el gasto en `ai_token_usages`. */
    const PROCESO = 'actividad_cliente';

    /**
     * El mensaje de los errores TRANSITORIOS de la API (overloaded_error, api_error, HTTP 529).
     *
     * Es una constante y no un string suelto porque el controller lo compara para decidir si el
     * 422 lleva este texto o uno genérico: un error de red no es lo mismo que un error de código, y
     * al comerciante hay que decirle "volvé a intentar" en vez de mostrarle el cuerpo crudo de una
     * respuesta HTTP. Mismo texto y mismo criterio que ResumenIaOfertasService:191-195 y
     * AsistenteIaService:142-146.
     */
    const MENSAJE_IA_NO_DISPONIBLE = 'El servicio de IA no está disponible en este momento. Esperá unos segundos y volvé a intentarlo.';

    /**
     * true si hay clave de DeepSeek configurada. No tenerla no es un error del sistema: es una
     * cuenta sin la IA contratada, y el endpoint contesta un 422 amigable SIN salir a la red.
     *
     * @return bool
     */
    public function hay_credenciales(): bool
    {
        return ProveedorIaHelper::hay_credenciales(ProveedorIaHelper::DEEPSEEK);
    }

    /**
     * El bloque de DATOS ya calculados, sin una sola instrucción de redacción adentro.
     *
     * 🔴 Acá no va ni una regla de estilo, ni un "escribí", ni un "máximo N oraciones". Todo eso
     * vive en armar_prompt(), que envuelve a éste. Hay un test que recorre este texto buscando las
     * palabras de la redacción justamente para que la separación no se pierda con el tiempo.
     *
     * @param  array $actividad El bloque `actividad` que devuelve ActividadDeClientesService
     * @param  mixed $nombre    Nombre del cliente o del comprador, para que la IA lo pueda nombrar
     * @return string
     */
    public function armar_datos(array $actividad, $nombre): string
    {
        $totales = (isset($actividad['totales']) && is_array($actividad['totales'])) ? $actividad['totales'] : [];

        $filas = [];

        $filas[] = 'Cliente: ' . $this->nombre_informado($nombre);
        $filas[] = 'Ventana: ' . $this->describir_ventana($actividad);
        $filas[] = 'De donde salen los numeros: ' . $this->describir_fuente($actividad);
        $filas[] = 'Compradores de la tienda que se estan sumando: ' . $this->describir_compradores($actividad);
        $filas[] = 'Numeros ya calculados:';
        $filas[] = '- Vistas de articulos: ' . $this->entero($totales, 'vistas');
        $filas[] = '- Articulos distintos que miro: ' . $this->entero($totales, 'articulos_distintos');
        /*
         * 🔴 Los minutos van CALCULADOS, y con el mismo redondeo que la pantalla. Antes acá viajaban
         * los segundos crudos y la IA hacía la división sola —tres renglones después de que el
         * prompt le dijera "no recalcules ningún número"—, así que el chat contestaba 4 minutos
         * sobre los mismos 220 segundos que el modal mostraba como 3. Los segundos se siguen
         * mandando al lado: son el número exacto, y de ahí sale el minuto.
         */
        $filas[] = '- Tiempo total mirando articulos: ' . $this->entero($totales, 'tiempo_total_segundos') . ' segundos'
            . ' (' . ActividadDeClientesService::a_minutos($this->entero($totales, 'tiempo_total_segundos')) . ' minutos)';
        $filas[] = '- Busquedas: ' . $this->entero($totales, 'busquedas')
            . ' (de esas, ' . $this->entero($totales, 'busquedas_sin_resultado') . ' no devolvieron ni un solo articulo)';
        $filas[] = '- Agrego al carrito: ' . $this->entero($totales, 'agregados_al_carrito') . ' veces';
        $filas[] = '- Saco del carrito: ' . $this->entero($totales, 'quitados_del_carrito') . ' veces';
        $filas[] = '- Empezo a comprar sin cerrar: ' . $this->entero($totales, 'checkouts_empezados') . ' veces';
        $filas[] = '- Compras cerradas: ' . $this->entero($totales, 'compras')
            . ' por un total de ' . $this->formatear_cantidad(isset($totales['monto_comprado']) ? $totales['monto_comprado'] : 0);
        /*
         * 🔴 CUÁNTO NO SE SABE, DICHO EN CRIOLLO. Sin esta línea, un `comprados: 0` en la lista de
         * abajo se lee como "no lo compró", y con ese dato la IA sale a decirle al comerciante que
         * le ofrezca algo que el cliente ya tiene. El evento de checkout de la tienda no siempre
         * trae el artículo, así que "no figura" y "no pasó" no son lo mismo y hay que poder
         * distinguirlos.
         */
        $filas[] = '- Compras que la tienda NO informo de que articulo eran: ' . $this->entero($totales, 'compras_sin_articulo');
        $filas[] = '- Ultima señal de actividad: ' . $this->texto_o_guion(isset($totales['ultima_actividad']) ? $totales['ultima_actividad'] : null);

        $filas[] = 'Articulos que miro (y si el tracking le vio una compra de cada uno):';
        $filas   = array_merge($filas, $this->filas_de_articulos($actividad));

        $filas[] = 'Lo que busco en la tienda:';
        $filas   = array_merge($filas, $this->filas_de_busquedas($actividad));

        return implode("\n", $filas);
    }

    /**
     * Rol + los datos ya calculados + las reglas de redacción. Los datos vienen de armar_datos();
     * acá solo se les pone las instrucciones alrededor, nunca al revés.
     *
     * @param  array $actividad El bloque `actividad` que devuelve ActividadDeClientesService
     * @param  mixed $nombre    Nombre del cliente o del comprador
     * @return string
     */
    public function armar_prompt(array $actividad, $nombre): string
    {
        $reglas = [
            '- Escribi en espanol rioplatense, tuteando, con tono cercano y directo.',
            '- Maximo 5 oraciones, texto corrido, sin markdown, sin listas, sin guiones de lista, sin saludar ni presentarte.',
            '- No inventes ni recalcules ningun numero: usa los que estan en los datos y nada mas.',
            '- Si busco algo y no encontro nada, decilo: es lo mas accionable que hay, porque significa que hay demanda y no hay oferta.',
            /*
             * 🔴 ESTA REGLA DECIA "Si miro mucho un articulo y no lo compro, decilo" CUANDO LOS
             * DATOS NO TRAIAN UNA SOLA COMPRA POR ARTICULO: le pedía a la IA afirmar "no lo compró"
             * sobre algo de lo que no sabía nada, tres renglones abajo de "no inventes ni recalcules
             * ningun numero". Ahora el dato existe (cada artículo dice si el tracking le vio una
             * compra), pero sigue sin ser una certeza —el checkout no siempre informa el artículo—,
             * así que la regla pide decirlo COMO LO QUE ES: algo que no figura.
             */
            '- Si miro mucho un articulo y el tracking no le vio ninguna compra de ese articulo, decilo, pero decilo como "no figura que lo haya comprado" y nunca como un hecho: mira el numero de compras que la tienda no informo de que articulo eran, y si es mayor a cero aclaralo.',
            '- Cerra diciendo de que le conviene hablarle o que le conviene ofrecerle.',
        ];

        /*
         * La aclaración del histórico va SOLO cuando los datos son del agregado: pedirle que aclare
         * "esto llega hasta ayer y no tiene detalle por hora" cuando está leyendo los eventos crudos
         * sería hacerle escribir una salvedad falsa.
         */
        if ($this->es_agregado($actividad)) {
            $reglas[] = '- Estos datos son del historial completo, donde solo esta el resumen por dia hasta ayer y no hay detalle por hora: aclaraselo al comerciante.';
        }

        return "Sos el que le explica al comerciante que estuvo haciendo este cliente en su tienda online.\n\n"
            . $this->armar_datos($actividad, $nombre) . "\n\n"
            . "Reglas:\n"
            . implode("\n", $reglas) . "\n\n"
            . 'Responde SOLO con el texto del parrafo, sin ningun titulo ni texto alrededor.';
    }

    /**
     * Le pide el párrafo a DeepSeek (Flash, razonamiento apagado) y devuelve el texto pelado. Modelo desde
     * config (`services.deepseek.model_resumenes`), nunca hardcodeado.
     *
     * 🔴 El registro del consumo va en CADA llamada exitosa, con `proceso` propio y proveedor 'deepseek'.
     * registrar() nunca lanza (lo garantiza su docblock), así que no hace falta envolverla en un try.
     *
     * @param  string   $prompt
     * @param  int|null $user_id      Dueño del comercio: el que paga
     * @param  int|null $auth_user_id Empleado que apretó el botón; null si no hay persona
     * @return string
     * @throws \RuntimeException Si no hay clave, si la llamada falla o si vuelve sin texto
     */
    public function pedir_resumen(string $prompt, $user_id = null, $auth_user_id = null): string
    {
        $proveedor = ProveedorIaHelper::DEEPSEEK;

        // Sin clave de DeepSeek no hay otro proveedor al que caer: el flujo usa su camino «sin configurar».
        if (!ProveedorIaHelper::hay_credenciales($proveedor)) {
            throw new \RuntimeException('La clave DEEPSEEK_API_KEY no está configurada en el entorno.');
        }

        // Modelo de los resúmenes (config `services.deepseek.model_resumenes`, Flash por defecto) y razonamiento
        // apagado: es redacción corta sobre datos ya calculados, no análisis.
        $modelo = (string) config('services.deepseek.model_resumenes');

        if ($modelo === '') {
            $modelo = (string) config('services.deepseek.model');
        }

        $payload = ProveedorIaHelper::agregar_thinking([
            'model'      => $modelo,
            'max_tokens' => self::MAX_TOKENS,
            'messages'   => [['role' => 'user', 'content' => $prompt]],
        ], ProveedorIaHelper::thinking_de_deepseek(false));

        try {
            // pedir_mensaje() reintenta UNA vez con la otra variante de DeepSeek (Flash <-> Pro) si la primera
            // cae por saturación o timeout; nunca con otro proveedor.
            [$response, $modelo_enviado] = ProveedorIaHelper::pedir_mensaje($proveedor, self::TIMEOUT_SEGUNDOS, $payload);
        } catch (ConnectionException $e) {
            // Un timeout o un corte de red es «probá en unos segundos», igual que un proveedor saturado.
            Log::warning('[ResumenIa] Sin conexión con DeepSeek.', ['error' => $e->getMessage()]);

            throw new \RuntimeException(self::MENSAJE_IA_NO_DISPONIBLE);
        }

        if (!$response->successful()) {
            // Saturación (429, 5xx, 529, overloaded_error / api_error): mensaje amigable. Lo demás, el HTTP.
            if (ProveedorIaHelper::es_error_transitorio($response)) {
                throw new \RuntimeException(self::MENSAJE_IA_NO_DISPONIBLE);
            }

            throw new \RuntimeException(
                'Error al comunicarse con ' . ProveedorIaHelper::nombre_de($proveedor) . ' (HTTP ' . $response->status() . '): ' . $response->body()
            );
        }

        $response_data = $response->json();

        // El registro nunca lanza: una falla de metering no voltea el resumen.
        if (!is_null($user_id)) {
            AiTokenUsageHelper::registrar([
                'user_id'      => $user_id,
                'auth_user_id' => $auth_user_id,
                'proceso'      => self::PROCESO,
                'proveedor'    => ProveedorIaHelper::DEEPSEEK,
                'modelo'       => $modelo_enviado,
                'body'         => is_array($response_data) ? $response_data : [],
            ]);
        }

        $text = ModelosIaHelper::texto_de_respuesta($response_data);

        if (is_null($text) || trim($text) === '') {
            throw new \RuntimeException('DeepSeek devolvió una respuesta sin contenido de texto.');
        }

        return trim($text);
    }

    /**
     * @param  array $actividad
     * @return bool true si el bloque vino del agregado diario
     */
    protected function es_agregado(array $actividad)
    {
        $fuente = isset($actividad['fuente']) ? (string) $actividad['fuente'] : '';

        return $fuente === ActividadDeClientesService::FUENTE_AGREGADO;
    }

    /**
     * La ventana en criollo. Con el histórico se dice hasta cuándo llega DE VERDAD (ayer), que es
     * justo lo que el agregado puede contestar.
     *
     * @param  array $actividad
     * @return string
     */
    protected function describir_ventana(array $actividad)
    {
        $desde = $this->texto_o_guion(isset($actividad['desde']) ? $actividad['desde'] : null);
        $hasta = $this->texto_o_guion(isset($actividad['hasta']) ? $actividad['hasta'] : null);

        if ($this->es_agregado($actividad)) {
            return 'todo el historial, del ' . $desde . ' al ' . $hasta;
        }

        $periodo = isset($actividad['periodo']) ? (int) $actividad['periodo'] : 0;

        return 'ultimos ' . $periodo . ' dias, del ' . $desde . ' al ' . $hasta;
    }

    /**
     * @param  array $actividad
     * @return string
     */
    protected function describir_fuente(array $actividad)
    {
        if ($this->es_agregado($actividad)) {
            return 'el resumen por dia, que llega hasta ayer y no guarda la hora de cada movimiento';
        }

        return 'los movimientos con fecha y hora, tal como los mando la tienda';
    }

    /**
     * @param  array $actividad
     * @return string
     */
    protected function describir_compradores(array $actividad)
    {
        $compradores = (isset($actividad['compradores']) && is_array($actividad['compradores']))
            ? $actividad['compradores']
            : [];

        $nombres = [];

        foreach ($compradores as $comprador) {
            $nombre = isset($comprador['nombre']) ? trim((string) $comprador['nombre']) : '';

            if ($nombre !== '') {
                $nombres[] = $nombre;
            }
        }

        if (empty($nombres)) {
            return 'ninguno';
        }

        return implode(', ', $nombres);
    }

    /**
     * @param  array $actividad
     * @return array<int, string>
     */
    protected function filas_de_articulos(array $actividad)
    {
        $articulos = (isset($actividad['articulos']) && is_array($actividad['articulos']))
            ? $actividad['articulos']
            : [];

        if (empty($articulos)) {
            return ['- (no miro ningun articulo en esta ventana)'];
        }

        $filas = [];

        foreach ($articulos as $articulo) {
            $segundos  = isset($articulo['tiempo_segundos']) ? (int) $articulo['tiempo_segundos'] : 0;
            $comprados = isset($articulo['comprados']) ? (int) $articulo['comprados'] : 0;

            // "El tracking no le vio una compra" y "no lo compró" no son lo mismo, y la diferencia
            // se dice acá y no se deja deducir de un cero.
            $compra = ($comprados > 0)
                ? 'lo compro ' . $comprados . ' veces en la tienda'
                : 'el tracking no le vio ninguna compra de este articulo';

            $filas[] = '- ' . $this->texto_o_guion(isset($articulo['nombre']) ? $articulo['nombre'] : null)
                . ': ' . (isset($articulo['vistas']) ? (int) $articulo['vistas'] : 0) . ' vistas'
                . ', ' . $segundos . ' segundos mirandolo (' . ActividadDeClientesService::a_minutos($segundos) . ' minutos)'
                . ', ' . (isset($articulo['agregados_al_carrito']) ? (int) $articulo['agregados_al_carrito'] : 0) . ' veces al carrito'
                . ', ' . $compra
                . ', ultima vez ' . $this->texto_o_guion(isset($articulo['ultima_vez']) ? $articulo['ultima_vez'] : null);
        }

        return $filas;
    }

    /**
     * 🔴 "Buscó y no encontró nada" se dice con todas las letras y no como un `0` suelto: es el dato
     * más accionable de toda la pantalla y un número pelado en el prompt no lo deja ver. Un
     * `resultados` en null es "la tienda no lo informó" y NO es lo mismo que cero.
     *
     * @param  array $actividad
     * @return array<int, string>
     */
    protected function filas_de_busquedas(array $actividad)
    {
        $busquedas = (isset($actividad['busquedas']) && is_array($actividad['busquedas']))
            ? $actividad['busquedas']
            : [];

        if (empty($busquedas)) {
            return ['- (no busco nada en esta ventana)'];
        }

        $filas = [];

        foreach ($busquedas as $busqueda) {
            $resultados = isset($busqueda['resultados']) ? $busqueda['resultados'] : null;

            if (isset($busqueda['sin_resultado']) && $busqueda['sin_resultado']) {
                $detalle = 'NO ENCONTRO NINGUN ARTICULO';
            } elseif (is_null($resultados)) {
                $detalle = 'la tienda no informo cuantos articulos le aparecieron';
            } else {
                $detalle = 'le aparecieron ' . (int) $resultados . ' articulos';
            }

            $filas[] = '- "' . $this->texto_o_guion(isset($busqueda['termino']) ? $busqueda['termino'] : null) . '"'
                . ': lo busco ' . (isset($busqueda['veces']) ? (int) $busqueda['veces'] : 0) . ' veces'
                . ', ' . $detalle
                . ', ultima vez ' . $this->texto_o_guion(isset($busqueda['ultima_vez']) ? $busqueda['ultima_vez'] : null);
        }

        return $filas;
    }

    /**
     * @param  mixed $nombre
     * @return string
     */
    protected function nombre_informado($nombre)
    {
        $limpio = trim((string) $nombre);

        return $limpio === '' ? 'sin nombre cargado' : $limpio;
    }

    /**
     * @param  array  $totales
     * @param  string $clave
     * @return int
     */
    protected function entero(array $totales, $clave)
    {
        return isset($totales[$clave]) ? (int) $totales[$clave] : 0;
    }

    /**
     * @param  mixed $valor
     * @return string
     */
    protected function texto_o_guion($valor)
    {
        if (is_null($valor)) {
            return '-';
        }

        $texto = trim((string) $valor);

        return $texto === '' ? '-' : $texto;
    }

    /**
     * Números sin decimales de relleno (16 y no 16.00). Copia del de ofertas.
     *
     * @param  mixed $valor
     * @return string
     */
    protected function formatear_cantidad($valor)
    {
        $float = (float) $valor;

        if ($float == (int) $float) {
            return (string) (int) $float;
        }

        return rtrim(rtrim(number_format($float, 2, '.', ''), '0'), '.');
    }
}
