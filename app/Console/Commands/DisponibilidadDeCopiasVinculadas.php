<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\InventoryLinkageAvailabilityHelper;
use App\Models\Article;
use App\Models\InventoryLinkage;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Detecta y repara las copias vinculadas cuya disponibilidad no refleja la de su origen (ticket #222).
 *
 * Una copia (Article.provider_article_id = id del origen) sin inventario propio tiene que estar "disponible
 * sin cantidad" (stock NULL) si el origen tiene stock, o "agotada" (stock 0) si no lo tiene. Nunca se
 * copian cantidades del proveedor. Las copias con stock propio, movimientos, depósitos con cantidad,
 * variantes, duplicadas u origen sin control de stock se excluyen y se informan.
 *
 * - Sin `--aplicar` simula: no escribe en la base ni crea archivos.
 * - `--vinculacion=ID` limita a una vinculación; `--articulo=ID` limita a un artículo ORIGEN del proveedor.
 * - `--aplicar` deja antes un respaldo (respaldo.json en `--salida` o en
 *   storage/app/respaldos/disponibilidad-copias/<fecha>/) y escribe con UPDATE condicionales atómicos.
 * - `--revertir=RESPALDO` deshace una reparación (simula salvo con `--aplicar`); no revierte las copias
 *   que cambiaron después (por ejemplo, si recibieron un movimiento propio).
 *
 * Códigos de salida: 0 éxito, 1 entrada inválida o error (con un mensaje que dice qué hacer).
 */
class DisponibilidadDeCopiasVinculadas extends Command
{
    /**
     * Nombre y argumentos del comando.
     *
     * @var string
     */
    protected $signature = 'vinculacion:disponibilidad-de-copias
        {--aplicar : Escribe los cambios (sin esta opción sólo simula)}
        {--vinculacion= : Id de una vinculación para limitar el alcance}
        {--articulo= : Id del artículo ORIGEN del proveedor para limitar el alcance}
        {--revertir= : Ruta del respaldo.json (o de su carpeta) de una reparación a deshacer}
        {--salida= : Carpeta donde guardar el respaldo (por defecto storage/app/respaldos/disponibilidad-copias/<fecha>)}';

    /**
     * Descripción del comando.
     *
     * @var string
     */
    protected $description = 'Detecta y repara las copias vinculadas que no reflejan la disponibilidad de su origen (simulación por defecto)';

    /**
     * Orden en que se informan los motivos de exclusión.
     *
     * @var array
     */
    protected $motivos = [
        InventoryLinkageAvailabilityHelper::MOTIVO_MOVIMIENTOS,
        InventoryLinkageAvailabilityHelper::MOTIVO_DEPOSITOS,
        InventoryLinkageAvailabilityHelper::MOTIVO_VARIANTES,
        InventoryLinkageAvailabilityHelper::MOTIVO_STOCK_PROPIO,
        InventoryLinkageAvailabilityHelper::MOTIVO_DUPLICADA,
        InventoryLinkageAvailabilityHelper::MOTIVO_ORIGEN_SIN_CONTROL,
    ];

    /**
     * Punto de entrada: nunca deja salir una excepción cruda.
     *
     * @return int
     */
    public function handle()
    {
        try {
            if ((string) $this->option('revertir') !== '') {
                return $this->revertir();
            }

            return $this->reparar();
        } catch (\Throwable $e) {
            Log::warning('vinculacion:disponibilidad-de-copias falló: ' . $e->getMessage());
            $this->error('El comando se interrumpió: ' . $e->getMessage() . '. Revisá la conexión con la base y repetí el comando; es seguro repetirlo (no deja cambios a medias que no estén informados).');

            return 1;
        }
    }

    /**
     * Detecta (y con --aplicar repara) las copias del alcance pedido.
     *
     * @return int
     */
    protected function reparar()
    {
        $aplicar = (bool) $this->option('aplicar');

        // Validación de las opciones de alcance, con mensajes que dicen qué hacer.
        $vinculacion_opcion = $this->option('vinculacion');
        $articulo_opcion = $this->option('articulo');
        $vinculacion_id = null;
        $articulo_id = null;

        if ((string) $vinculacion_opcion !== '') {
            if (!ctype_digit((string) $vinculacion_opcion)) {
                $this->error('--vinculacion tiene que ser un número (recibí «' . $vinculacion_opcion . '»).');
                return 1;
            }
            $vinculacion_id = (int) $vinculacion_opcion;
        }

        if ((string) $articulo_opcion !== '') {
            if (!ctype_digit((string) $articulo_opcion)) {
                $this->error('--articulo tiene que ser un número (recibí «' . $articulo_opcion . '»).');
                return 1;
            }
            $articulo_id = (int) $articulo_opcion;
        }

        // Vinculación pedida (si hay).
        $vinculacion_pedida = null;
        if (!is_null($vinculacion_id)) {
            $vinculacion_pedida = InventoryLinkage::find($vinculacion_id);
            if (is_null($vinculacion_pedida)) {
                $this->error('No existe la vinculación ' . $vinculacion_id . '.');
                return 1;
            }
        }

        // Artículo origen pedido (si hay): tiene que existir, ser un origen y pertenecer al proveedor.
        $dueno_del_articulo = null;
        if (!is_null($articulo_id)) {
            $articulo = Article::find($articulo_id);
            if (is_null($articulo)) {
                $this->error('No existe el artículo ' . $articulo_id . ' (o está en la papelera).');
                return 1;
            }
            if (!is_null($articulo->provider_article_id)) {
                $this->error('El artículo ' . $articulo_id . ' es una copia vinculada (su origen es ' . $articulo->provider_article_id . '): pasá el id del artículo del proveedor.');
                return 1;
            }
            if (!is_null($vinculacion_pedida) && (int) $vinculacion_pedida->user_id !== (int) $articulo->user_id) {
                $this->error('El artículo ' . $articulo_id . ' no pertenece al proveedor de la vinculación ' . $vinculacion_id . '.');
                return 1;
            }
            $dueno_del_articulo = (int) $articulo->user_id;
        }

        $helper = app(InventoryLinkageAvailabilityHelper::class);
        $origin_ids = is_null($articulo_id) ? null : [$articulo_id];

        // Vinculaciones del alcance: sólo las de dueños (owner_id NULL), por tandas.
        $resultados = [];
        $this->each_linkage($vinculacion_pedida, $dueno_del_articulo, function ($linkage) use ($helper, $origin_ids, &$resultados) {
            $resultados[] = ['linkage' => $linkage, 'diag' => $helper->reconcile_linkage($linkage, $origin_ids, false)];
        });

        // Un artículo sin ninguna copia en el alcance no se puede reparar: se dice cuál es el problema.
        if (!is_null($articulo_id) && !$this->tiene_copias($articulo_id, $resultados)) {
            $this->error('El artículo ' . $articulo_id . ' no tiene copias vinculadas.');
            return 1;
        }

        if (!$aplicar) {
            $this->warn('SIMULACIÓN: no se escribe nada. Para reparar, repetí con --aplicar.');
        }

        $this->informar($resultados);

        if (!$aplicar) {
            return 0;
        }

        return $this->escribir($resultados, $helper);
    }

    /**
     * Recorre las vinculaciones del alcance (una puntual, las de un proveedor o todas las de dueños) y
     * saltea las de clientes en la papelera o sin cuenta.
     *
     * @param  \App\Models\InventoryLinkage|null $vinculacion_pedida Vinculación puntual o null.
     * @param  int|null                          $dueno_del_articulo Proveedor dueño del artículo pedido o null.
     * @param  callable                          $callback           Recibe cada vinculación.
     * @return void
     */
    protected function each_linkage($vinculacion_pedida, $dueno_del_articulo, callable $callback)
    {
        if (!is_null($vinculacion_pedida)) {
            $vinculacion_pedida->load('client');
            $callback($vinculacion_pedida);
            return;
        }

        // Sólo vinculaciones cuyo proveedor es un dueño (owner_id NULL), nunca un empleado.
        $consulta = InventoryLinkage::with('client')
            ->whereIn('user_id', User::query()->whereNull('owner_id')->select('id'));

        if (!is_null($dueno_del_articulo)) {
            $consulta->where('user_id', $dueno_del_articulo);
        }

        $consulta->chunkById(200, function ($vinculaciones) use ($callback) {
            foreach ($vinculaciones as $vinculacion) {
                $callback($vinculacion);
            }
        });
    }

    /**
     * Indica si el artículo origen tiene al menos una copia viva en los clientes del alcance.
     *
     * @param  int   $articulo_id Origen.
     * @param  array $resultados  Resultados por vinculación (para saber los clientes del alcance).
     * @return bool
     */
    protected function tiene_copias($articulo_id, array $resultados)
    {
        $clientes = [];
        foreach ($resultados as $resultado) {
            $client = $resultado['linkage']->client;
            if (!is_null($client) && !is_null($client->comercio_city_user_id)) {
                $clientes[] = (int) $client->comercio_city_user_id;
            }
        }

        if (empty($clientes)) {
            return false;
        }

        return Article::whereIn('user_id', $clientes)->where('provider_article_id', $articulo_id)->exists();
    }

    /**
     * Imprime el resumen por vinculación y las exclusiones por motivo.
     *
     * @param  array $resultados Resultados por vinculación.
     * @return void
     */
    protected function informar(array $resultados)
    {
        $nombres_de_usuario = [];

        foreach ($resultados as $resultado) {
            $linkage = $resultado['linkage'];
            $diag = $resultado['diag'];

            // Cliente en la papelera o sin cuenta: no hay nada que informar.
            if (is_null($linkage->client) || is_null($linkage->client->comercio_city_user_id)) {
                continue;
            }

            if (!isset($nombres_de_usuario[$linkage->user_id])) {
                $proveedor = User::find($linkage->user_id);
                $nombres_de_usuario[$linkage->user_id] = is_null($proveedor) ? ('usuario ' . $linkage->user_id) : $proveedor->name;
            }

            $excluidas = 0;
            foreach ($diag['excluded'] as $ids) {
                $excluidas += count($ids);
            }

            $this->line('Vinculación ' . $linkage->id . ' (' . $nombres_de_usuario[$linkage->user_id] . ' → ' . $linkage->client->name . '): '
                . $diag['disponible'] . ' copias pasan a disponible, ' . $diag['agotado'] . ' pasan a agotado, ' . $excluidas . ' excluidas.');

            foreach ($this->motivos as $motivo) {
                if (!empty($diag['excluded'][$motivo])) {
                    $ids = $diag['excluded'][$motivo];
                    $this->line('  Excluidas por ' . $motivo . ': ' . count($ids) . ' (ej.: ' . implode(', ', array_slice($ids, 0, 10)) . ')');
                }
            }
        }
    }

    /**
     * Escribe el respaldo (antes que nada) y después aplica los cambios.
     *
     * @param  array                                                      $resultados Resultados por vinculación.
     * @param  \App\Http\Controllers\Helpers\InventoryLinkageAvailabilityHelper $helper
     * @return int
     */
    protected function escribir(array $resultados, InventoryLinkageAvailabilityHelper $helper)
    {
        // Filas del respaldo, sin repetir una copia aunque dos vinculaciones compartan cliente.
        $filas = [];
        $vistas = [];

        foreach ($resultados as $indice => $resultado) {
            foreach ($resultado['diag']['candidates'] as $candidata) {
                if (isset($vistas[$candidata['copy_id']])) {
                    continue;
                }
                $vistas[$candidata['copy_id']] = true;
                $filas[] = [
                    'copia_id'       => $candidata['copy_id'],
                    'origen_id'      => $candidata['origin_id'],
                    'vinculacion_id' => $resultado['linkage']->id,
                    'cliente_user_id' => $candidata['client_user_id'],
                    'stock_antes'    => $candidata['stock_before'],
                    'stock_despues'  => $candidata['stock_after'],
                ];
                $resultados[$indice]['para_escribir'][] = $candidata;
            }
        }

        $ruta = null;

        if (!empty($filas)) {
            // Respaldo write-ahead: si no se puede escribir, no se toca nada.
            $ruta = $this->escribir_respaldo($filas);
            if (is_null($ruta)) {
                return 1;
            }
        }

        $reparadas = 0;
        $en_el_medio = 0;

        foreach ($resultados as $resultado) {
            if (empty($resultado['para_escribir'])) {
                continue;
            }
            $escritura = $helper->apply($resultado['para_escribir']);
            $reparadas += $escritura['disponible'] + $escritura['agotado'];
            $en_el_medio += $escritura['en_el_medio'];
        }

        $mensaje = 'Reparadas ' . $reparadas . ' copias (' . $en_el_medio . ' cambiaron en el medio y no se tocaron).';

        if (!is_null($ruta)) {
            $mensaje .= ' Respaldo: ' . $ruta . '. Para deshacer: php artisan vinculacion:disponibilidad-de-copias --revertir=' . $ruta . ' --aplicar';
        }

        $this->info($mensaje);
        Log::info('vinculacion:disponibilidad-de-copias: ' . $mensaje);

        return 0;
    }

    /**
     * Escribe el respaldo.json en la carpeta pedida (o la de por defecto).
     *
     * @param  array $filas Filas del respaldo.
     * @return string|null Ruta del archivo escrito o null si no se pudo (ya informado).
     */
    protected function escribir_respaldo(array $filas)
    {
        $carpeta = (string) $this->option('salida');
        if ($carpeta === '') {
            $carpeta = storage_path('app/respaldos/disponibilidad-copias/' . date('Y-m-d_His'));
        }

        $ruta = rtrim($carpeta, '/') . '/respaldo.json';

        if (file_exists($ruta)) {
            $this->error('Ya hay un respaldo en ' . $ruta . ': elegí otra carpeta con --salida para no pisarlo. No se modificó nada.');
            return null;
        }

        if (!is_dir($carpeta) && !@mkdir($carpeta, 0775, true) && !is_dir($carpeta)) {
            $this->error('No se pudo escribir el respaldo en ' . $ruta . ': no se modificó nada.');
            return null;
        }

        $contenido = json_encode([
            'version' => 1,
            'creado'  => date('c'),
            'filas'   => $filas,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        if ($contenido === false || @file_put_contents($ruta, $contenido) === false) {
            $this->error('No se pudo escribir el respaldo en ' . $ruta . ': no se modificó nada.');
            return null;
        }

        return $ruta;
    }

    /**
     * Deshace una reparación a partir de su respaldo. Sin --aplicar sólo informa qué se revertiría.
     *
     * @return int
     */
    protected function revertir()
    {
        $aplicar = (bool) $this->option('aplicar');
        $ruta = (string) $this->option('revertir');

        if (is_dir($ruta)) {
            $ruta = rtrim($ruta, '/') . '/respaldo.json';
        }

        if (!is_file($ruta)) {
            $this->error('No encuentro el respaldo ' . $ruta . '. Los respaldos están en storage/app/respaldos/disponibilidad-copias/.');
            return 1;
        }

        $respaldo = json_decode((string) @file_get_contents($ruta), true);
        $detalle = $this->detalle_de_formato($respaldo);

        if (!is_null($detalle)) {
            $this->error('El respaldo ' . $ruta . ' no tiene el formato esperado: ' . $detalle . '.');
            return 1;
        }

        if (!$aplicar) {
            $this->warn('SIMULACIÓN: no se escribe nada. Para reparar, repetí con --aplicar.');
        }

        $revertidas = 0;
        $sin_cambios = 0;

        foreach ($respaldo['filas'] as $fila) {
            $estado = $this->revertir_fila($fila, $aplicar);
            if ($estado === 'revertida') {
                $revertidas++;
            } else {
                $sin_cambios++;
            }
        }

        $this->info(($aplicar ? 'Revertidas ' : 'Se revertirían ') . $revertidas . ' copias (' . $sin_cambios . ' no se tocaron).');

        return 0;
    }

    /**
     * Valida el formato del respaldo ya decodificado.
     *
     * @param  mixed $respaldo Resultado de json_decode.
     * @return string|null Descripción del problema o null si está bien.
     */
    protected function detalle_de_formato($respaldo)
    {
        if (!is_array($respaldo)) {
            return 'no es un JSON válido';
        }

        if (!isset($respaldo['version']) || (int) $respaldo['version'] !== 1) {
            return 'falta la versión 1';
        }

        if (!isset($respaldo['filas']) || !is_array($respaldo['filas'])) {
            return 'falta la lista de filas';
        }

        foreach ($respaldo['filas'] as $fila) {
            if (!is_array($fila) || !array_key_exists('copia_id', $fila) || !array_key_exists('stock_antes', $fila) || !array_key_exists('stock_despues', $fila)) {
                return 'una fila no tiene copia_id, stock_antes y stock_despues';
            }
        }

        return null;
    }

    /**
     * Revierte (o simula revertir) una fila del respaldo con un UPDATE condicional: sólo si la copia sigue
     * como la dejó la reparación y no tiene movimientos propios.
     *
     * @param  array $fila    Fila del respaldo.
     * @param  bool  $aplicar true = escribe.
     * @return string 'revertida' o 'sin_cambios'.
     */
    protected function revertir_fila(array $fila, $aplicar)
    {
        $copia_id = (int) $fila['copia_id'];
        $antes = is_null($fila['stock_antes']) ? null : (float) $fila['stock_antes'];
        $despues = is_null($fila['stock_despues']) ? null : (float) $fila['stock_despues'];

        $actual = DB::table('articles')->where('id', $copia_id)->first();

        if (is_null($actual)) {
            $this->line('Copia ' . $copia_id . ': ya no existe; no se revierte.');
            return 'sin_cambios';
        }

        $stock_actual = is_null($actual->stock) ? null : (float) $actual->stock;

        // Ya está como antes de la reparación: no hay nada que deshacer.
        if ($stock_actual === $antes) {
            return 'sin_cambios';
        }

        $tiene_movimientos = DB::table('stock_movements')->where('article_id', $copia_id)->exists();

        if ($stock_actual !== $despues || $tiene_movimientos) {
            $this->line('Copia ' . $copia_id . ': cambió después de la reparación (stock actual ' . (is_null($stock_actual) ? 'sin cantidad' : $stock_actual) . '); no se revierte.');
            return 'sin_cambios';
        }

        if (!$aplicar) {
            return 'revertida';
        }

        $afectadas = DB::update(
            'UPDATE articles SET stock = ? WHERE id = ? AND stock <=> ? AND NOT EXISTS (SELECT 1 FROM stock_movements sm WHERE sm.article_id = articles.id)',
            [$antes, $copia_id, $despues]
        );

        if ($afectadas === 0) {
            $this->line('Copia ' . $copia_id . ': cambió después de la reparación (stock actual distinto); no se revierte.');
            return 'sin_cambios';
        }

        return 'revertida';
    }
}
