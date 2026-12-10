<?php

namespace App\Services\AsistenteIa\Mcp;

use App\Services\BusquedaPorCodigoDeBarrasService;

/**
 * Baja un Excel (.xlsx) de una URL https pública para `importar_articulos_excel` (misión mcp-listas-excel, 10/12/2026).
 *
 * 🔴 SSRF. La URL la manda un cliente MCP: si pudiera apuntar a la red interna del servidor (127.0.0.1, 10.x, la metadata de
 * la nube 169.254.169.254), el sistema serviría de ventana hacia adentro. Por eso NO se escribe una descarga nueva: se hereda la
 * de BusquedaPorCodigoDeBarrasService::descargar() —DNS público, IP fijada con CURLOPT_RESOLVE contra el rebinding, redirecciones
 * seguidas a mano y validadas salto por salto, cuerpo leído en streaming hasta un tope— y acá sólo se ENDURECE la regla de qué URL
 * se acepta (url_permitida) y se cambia qué se acepta como respuesta (es_del_tipo, tope_de_bytes). Mismo molde que
 * DimensionPageReader (que baja páginas web con la misma guarda).
 *
 * Las reglas de este descargador: sólo https, puerto vacío o 443, sin `usuario:clave@`, host que no sea localhost ni `*.localhost`,
 * `*.local` ni `*.internal`, y TODAS las IPs a las que resuelve el host públicas (la guarda heredada). Content-Type aceptados: lo que
 * manda un bucket o Google Drive para un .xlsx. La verificación real del archivo (la firma `PK\x03\x04`) la hace quien lo usa.
 *
 * Se resuelve por el contenedor (`app()->makeWith(DescargadorDeExcelMcp::class, ['owner' => $dueno])`) para que los tests lo
 * reemplacen por uno con DNS de prueba: nada sale a internet.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class DescargadorDeExcelMcp extends BusquedaPorCodigoDeBarrasService
{
    /** Los Content-Type con los que se sirve un .xlsx (o un binario genérico, que es lo que mandan algunos buckets). */
    const TIPOS_ACEPTADOS = [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/octet-stream',
        'binary/octet-stream',
        'application/zip',
        'application/x-zip-compressed',
    ];

    /** Sufijos de host que son de red interna aunque el nombre "parezca" público. */
    const SUFIJOS_INTERNOS = ['.local', '.internal'];

    /**
     * @param  \App\Models\User|null  $owner
     */
    public function __construct($owner)
    {
        parent::__construct($owner);

        // El reloj de esta descarga es el de la config (segundos_descarga), no el presupuesto de 60 s de la búsqueda de fotos.
        $this->vence_en = microtime(true) + (int) config('proteccion_asistente.mcp_excel.segundos_descarga', 60);
    }

    /**
     * Baja el Excel de la URL.
     *
     * @param  string  $url
     * @return array  {bytes: string} si se bajó, o {error: string} con el motivo en castellano.
     */
    public function bajar($url)
    {
        $url = trim((string) $url);

        // Se valida ANTES de pedir nada: una URL prohibida no genera ningún pedido saliente.
        if (is_null($this->url_permitida($url))) {

            return ['error' => 'No puedo bajar el Excel de esa URL: tiene que ser https a un sitio público (sin usuario, sin puerto raro y no una dirección interna).'];
        }

        $this->descartes = [];

        $bytes = $this->descargar($url, 'excel', (int) config('proteccion_asistente.mcp_excel.segundos_descarga', 60));

        if (is_null($bytes)) {

            return ['error' => $this->motivo_del_fallo()];
        }

        return ['bytes' => $bytes];
    }

    /**
     * La descarga con el handler de CURL (nunca el de streams de PHP) y con tope TOTAL de tiempo y de bytes.
     *
     * Reemplaza a BusquedaPorCodigoDeBarrasService::descargar() sólo para este descargador (el padre queda como estaba), por dos
     * defectos que la revisión 1 midió:
     *  - Con `stream => true` y allow_url_fopen=1, Guzzle usa su StreamHandler, que IGNORA CURLOPT_RESOLVE: la conexión real
     *    volvía a resolver el DNS y un host que rota de IP (DNS rebinding) llegaba a una IP interna aunque la validada fuera pública.
     *    Acá no se pide stream: Guzzle elige CURL y la IP validada se fija en CADA salto con CURLOPT_RESOLVE.
     *  - El timeout de streams es por lectura, no total: un servidor que manda un byte cada tanto retenía el proceso sin límite.
     *    Acá cada salto lleva un CURLOPT_TIMEOUT total (conexión + cuerpo) recortado a lo que queda del reloj de la descarga
     *    (segundos_descarga, vence_en), y un callback de progreso corta apenas se pasa del tope de bytes o del reloj.
     *
     * @param  string  $url
     * @param  string  $tipo  'excel'.
     * @param  int  $timeout_maximo  Segundos máximos por salto, antes de recortarlo a lo que queda del reloj.
     * @return string|null  El cuerpo, o null (el motivo queda en $this->descartes).
     */
    protected function descargar($url, $tipo, $timeout_maximo)
    {
        $actual = (string) $url;

        for ($salto = 0; $salto <= self::MAX_REDIRECCIONES; $salto++) {

            // La URL que se pide lleva el MISMO host que se valida y se fija (sin punto final).
            $actual = $this->sin_punto_final_en_el_host($actual);

            $ip = $this->url_permitida($actual);

            if (is_null($ip)) {
                $this->descartes[] = $actual . ': destino no permitido';

                return null;
            }

            $timeout = $this->timeout_para($timeout_maximo);

            if (is_null($timeout)) {
                $this->descartes[] = $actual . ': sin presupuesto de tiempo';

                return null;
            }

            try {
                $respuesta = $this->google_http()
                    ->withOptions($this->opciones_del_pedido($actual, $ip, $timeout, $this->tope_de_bytes($tipo)))
                    ->withHeaders([
                        'User-Agent'      => self::USER_AGENT_NAVEGADOR,
                        'Accept-Language' => 'es-AR,es;q=0.9,en;q=0.5',
                    ])
                    ->get($actual);
            } catch (\Throwable $e) {
                // Un corte por tiempo o por tamaño deja su motivo; cualquier otra falla de red queda como "no respondió".
                // Guzzle envuelve la excepción de on_headers en una RequestException: el motivo propio está en getPrevious().
                $mensaje = $e->getMessage();

                for ($previa = $e->getPrevious(); !is_null($previa); $previa = $previa->getPrevious()) {

                    $mensaje .= ' | ' . $previa->getMessage();
                }

                if (strpos($mensaje, 'Content-Encoding comprimido') !== false) {

                    $this->descartes[] = $actual . ': Content-Encoding comprimido';

                } elseif (strpos($mensaje, 'pesa más') !== false) {

                    $this->descartes[] = $actual . ': pesa más del tope';

                } elseif (stripos($mensaje, 'timed out') !== false || strpos($mensaje, 'cURL error 28') !== false || strpos($mensaje, 'se acabó el tiempo') !== false) {

                    // Sólo una demora real se dice como demora.
                    $this->descartes[] = $actual . ': sin presupuesto de tiempo';

                } else {

                    $this->descartes[] = $actual . ': no respondió (conexión rechazada o cortada)';
                }

                return null;
            }

            $estado = (int) $respuesta->status();

            if (in_array($estado, [301, 302, 303, 307, 308], true)) {
                $destino = trim((string) $respuesta->header('Location'));

                $actual = $destino === '' ? null : $this->url_absoluta($destino, $actual);

                if (is_null($actual)) {
                    return null;
                }

                continue;
            }

            if (! $respuesta->successful()) {
                return null;
            }

            $codificacion = strtolower(trim((string) $respuesta->header('Content-Encoding')));

            if ($codificacion !== '' && $codificacion !== 'identity') {

                $this->descartes[] = $actual . ': Content-Encoding comprimido';

                return null;
            }

            $tipo_de_contenido = strtolower((string) $respuesta->header('Content-Type'));

            if (! $this->es_del_tipo($tipo_de_contenido, $tipo)) {
                $this->descartes[] = $actual . ': Content-Type "' . $tipo_de_contenido . '" no es ' . $tipo;

                return null;
            }

            $cuerpo = (string) $respuesta->body();

            if (strlen($cuerpo) > $this->tope_de_bytes($tipo)) {
                $this->descartes[] = $actual . ': pesa más de ' . $this->tope_de_bytes($tipo) . ' bytes';

                return null;
            }

            return $cuerpo === '' ? null : $cuerpo;
        }

        $this->descartes[] = (string) $url . ': demasiadas redirecciones';

        return null;
    }

    /**
     * Las opciones de Guzzle de UN salto de la descarga (público para que los tests midan las opciones que llegan a CURL).
     *
     * @param  string  $url  La URL de este salto (con el host sin punto final).
     * @param  string  $ip  La IP pública validada para ese host.
     * @param  int  $timeout  Segundos TOTALES de este salto (conexión + cuerpo).
     * @param  int  $max_bytes  Tope del cuerpo.
     * @return array
     */
    public function opciones_del_pedido($url, $ip, $timeout, $max_bytes)
    {
        $vence_en = $this->vence_en;

        return [
            'allow_redirects' => false,
            // Sin compresión: el tope de bytes cuenta lo que se infla. Se pide identity y Guzzle no descomprime por su cuenta; si el
            // servidor manda Content-Encoding igual, se corta apenas llegan los encabezados (on_headers) y nunca se infla nada.
            'decode_content'  => false,
            'headers'         => ['Accept-Encoding' => 'identity'],
            'on_headers'      => function ($respuesta) {

                $codificacion = strtolower(trim((string) $respuesta->getHeaderLine('Content-Encoding')));

                if ($codificacion !== '' && $codificacion !== 'identity') {

                    throw new \RuntimeException('Content-Encoding comprimido: ' . $codificacion);
                }
            },
            // Sin 'stream': con stream Guzzle usaría el handler de streams, que ignora CURLOPT_RESOLVE.
            'timeout'         => $timeout,
            'connect_timeout' => min(10, $timeout),
            'curl'            => [CURLOPT_RESOLVE => [$this->regla_de_resolucion($url, $ip)]],
            // Corta durante la lectura: por tamaño (aunque no venga Content-Length) y por el reloj total de la descarga.
            'progress'        => function ($descarga_total, $descargado) use ($max_bytes, $vence_en) {

                if ((int) $descargado > $max_bytes) {
                    throw new \RuntimeException('pesa más de ' . $max_bytes . ' bytes');
                }

                if (microtime(true) > $vence_en) {
                    throw new \RuntimeException('se acabó el tiempo de la descarga');
                }
            },
        ];
    }

    /**
     * Sólo https a un host público (ver la clase). Sobreescribe la regla heredada, que también deja pasar http y el puerto 80.
     * Se aplica en el primer pedido y en cada redirección.
     *
     * @param  string  $url
     * @return string|null  La IP validada a la que conectarse, o null si no se puede salir a esa URL.
     */
    public function url_permitida($url)
    {
        $partes = @parse_url((string) $url);

        if (!is_array($partes) || !isset($partes['scheme'], $partes['host'])) {

            return null;
        }

        if (strtolower($partes['scheme']) !== 'https') {

            return null;
        }

        if (isset($partes['port']) && (int) $partes['port'] !== 443) {

            return null;
        }

        $host = $this->host_normalizado((string) $partes['host']);

        foreach (self::SUFIJOS_INTERNOS as $sufijo) {

            if (substr($host, -strlen($sufijo)) === $sufijo) {

                return null;
            }
        }

        return parent::url_permitida($url);
    }

    /**
     * Acepta como respuesta un .xlsx o un binario genérico (ver TIPOS_ACEPTADOS); para lo demás, la regla heredada.
     *
     * @param  string  $tipo_de_contenido  En minúsculas.
     * @param  string  $tipo
     * @return bool
     */
    protected function es_del_tipo($tipo_de_contenido, $tipo)
    {
        if ($tipo !== 'excel') {

            return parent::es_del_tipo($tipo_de_contenido, $tipo);
        }

        // Sin parámetros: "application/zip; charset=binary" es application/zip.
        $solo_el_tipo = trim(explode(';', (string) $tipo_de_contenido)[0]);

        return in_array($solo_el_tipo, self::TIPOS_ACEPTADOS, true);
    }

    /**
     * El tope de bytes del Excel (mcp_excel.max_bytes_archivo); para lo demás, el heredado.
     *
     * @param  string  $tipo
     * @return int
     */
    protected function tope_de_bytes($tipo)
    {
        if ($tipo !== 'excel') {

            return parent::tope_de_bytes($tipo);
        }

        return (int) config('proteccion_asistente.mcp_excel.max_bytes_archivo', 20971520);
    }

    /**
     * Traduce el último descarte de la descarga a un motivo para quien llamó a la tool.
     *
     * @return string
     */
    protected function motivo_del_fallo()
    {
        $ultimo = count($this->descartes) ? (string) end($this->descartes) : '';

        if (strpos($ultimo, 'pesa más') !== false) {

            $megas = round($this->tope_de_bytes('excel') / 1048576, 1);

            return 'El archivo pesa más del tope de ' . $megas . ' MB. Achicalo (por ejemplo, sólo las filas que cambiaron) y volvé a pedirlo.';
        }

        if (strpos($ultimo, 'destino no permitido') !== false) {

            return 'No puedo bajar el Excel: la dirección (o una redirección) no es un sitio https público.';
        }

        if (strpos($ultimo, 'Content-Type') !== false) {

            return 'La URL no devuelve un Excel (.xlsx). Si es un link de Google Drive, usá el de descarga directa; si no, mandá el archivo en archivo_base64.';
        }

        if (strpos($ultimo, 'Content-Encoding') !== false) {

            return 'El servidor mandó el archivo comprimido (Content-Encoding) y no se acepta: servilo sin compresión, o mandá el archivo en archivo_base64.';
        }

        if (strpos($ultimo, 'sin presupuesto') !== false) {

            return 'La descarga tardó demasiado y se cortó. Probá de nuevo o mandá el archivo en archivo_base64.';
        }

        return 'No pude bajar el Excel de esa URL (no respondió o respondió con un error).';
    }
}
