<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\ExportHistoryHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\PruebaHitosHelper;
use App\Jobs\ProcessClientExportJob;
use App\Http\Controllers\AfipConstanciaInscripcionController;
use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\CommonLaravel\SearchController;
use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\asistente_ia\ClienteDeMencionIaHelper;
use App\Http\Controllers\Helpers\client\AcopioPendienteClientesHelper;
use App\Http\Controllers\Helpers\client\AjustesDeVentaDelClienteHelper;
use App\Http\Controllers\Helpers\client\SincronizacionOfflineClientesHelper;
use App\Http\Controllers\Pdf\ClientsPdf;
use App\Imports\ClientImport;
use App\Models\Client;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class ClientController extends Controller
{

    public function index(Request $request) {
        // Techo en 2000: mismo criterio que ProviderController@index, entidad liviana por fila.
        $per_page = (int) $request->input('per_page', 25);
        if ($per_page <= 0) {
            $per_page = 25;
        }
        if ($per_page > 2000) {
            $per_page = 2000;
        }

        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo recibe los suyos (los demás, igual que hoy).
        $models = AssignedClientsScopeHelper::scope_clients(Client::where('user_id', $this->userId()))
                            ->orderBy('created_at', 'DESC')
                            ->withAll()
                            ->paginate($per_page);
        AcopioPendienteClientesHelper::agregar_a_pagina($models->getCollection());

        return response()->json(['models' => $models], 200);
    }

    /**
     * Clientes del comercio para el caché de VENDER sin conexión (misión clientes-sin-internet,
     * 26/10/2026). Mismo contrato que `ArticleController::index()` (`article/index/from-status`):
     *
     *   - `updated_after` opcional: sin él trae todos; con él, solo los modificados después.
     *   - `per_page` default 500, techo 1000; orden estable por `id` ASC.
     *   - Devuelve `{"models": <paginado>, "sincronizado_hasta": "Y-m-d H:i:s"}`: la marca la da el
     *     servidor, tomada ANTES de consultar, y la SPA la usa como `updated_after` de la próxima
     *     vuelta.
     *
     * Las reglas viven en `SincronizacionOfflineClientesHelper`.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index_offline(Request $request) {

        // 🔴 La marca primero, ANTES de consultar: ver SincronizacionOfflineClientesHelper::marca_de_sincronizacion().
        $sincronizado_hasta = SincronizacionOfflineClientesHelper::marca_de_sincronizacion();

        $models = SincronizacionOfflineClientesHelper::consulta_de_vivos($this->userId(), $request->input('updated_after'))
                            ->paginate(SincronizacionOfflineClientesHelper::per_page($request));

        // Misión soporte-t241-m78: catálogo para elegir cliente al vender. El limitado ve a todos (como hoy) pero sin
        // los saldos de los que no tiene asignados; el resto de las personas recibe la página intacta.
        AssignedClientsScopeHelper::strip_foreign_balances($models);

        return response()->json(['models' => $models, 'sincronizado_hasta' => $sincronizado_hasta], 200);
    }

    /**
     * Clientes BORRADOS del comercio, para que la SPA los saque del caché de VENDER sin conexión
     * (misión clientes-sin-internet, 26/10/2026). Mismo contrato que
     * `ArticleController::index_deleted()` (`article/index/eliminados`): `updated_after` opcional
     * (`deleted_at >= updated_after`), mismo paginado, orden por `id` ASC, solo `id` y
     * `deleted_at`. Devuelve `{"models": <paginado>}`.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index_offline_eliminados(Request $request) {

        $models = SincronizacionOfflineClientesHelper::consulta_de_eliminados($this->userId(), $request->input('updated_after'))
                            ->paginate(SincronizacionOfflineClientesHelper::per_page($request));

        return response()->json(['models' => $models], 200);
    }

    /**
     * Lista liviana para selectores y acumuladores que necesitan el catálogo entero. A propósito no usa
     * withAll() ni pagina: la versión completa (index) trae el modelo con todas sus relaciones y de a 25,
     * y el front sólo pedía la primera página, así que trabajaba sobre un catálogo parcial sin saberlo
     * (4/8/2026). Si alguien necesita más columnas acá, primero preguntarse si no debería leer la relación
     * ya cargada del modelo que tiene a mano.
     */
    public function options() {
        $models = Client::where('user_id', $this->userId())
                            ->orderBy('name', 'ASC')
                            ->select('id', 'name', 'address_id')
                            ->get();
        return response()->json(['models' => $models], 200);
    }

    public function store(Request $request) {

        $model = Client::create([
            'num'                       => $this->num('clients'),
            'name'                      => ucfirst($request->name),
            'email'                     => $request->email,
            'phone'                     => $request->phone,
            'address'                   => $request->address,
            'cuil'                      => $this->getCuit($request->cuil),
            'cuit'                      => $this->getCuit($request->cuit),
            'dni'                       => $request->dni,
            'razon_social'              => $request->razon_social,
            'iva_condition_id'          => $request->iva_condition_id,
            /*
             * 🔴 El 0 del placeholder NO es una lista (tanda 2 de la misión vender-lista-obligatoria,
             * 18/9/2026, ítem A2). El form genérico de clientes nace con `price_type_id` en 0
             * (`empresa-spa/src/models/client.js`) y hasta hoy se guardaba pelado: es LA RAÍZ del
             * 0 en `clients.price_type_id` (Trama: 9.440 de 12.194 clientes en 0; golonorte: 527
             * de 733), que después el rescate de la lista del cliente copiaba a la venta y al
             * pedido de la tienda. Se normaliza con el mismo helper que leen la venta y el
             * presupuesto: 0, '' y null son "ninguna", o sea null. La migración de datos
             * `2026_09_18_120000_normalizar_price_type_id_cero_en_clients` limpia lo ya guardado.
             */
            'price_type_id'             => PriceTypeHelper::normalizar_price_type_id($request->price_type_id),
            'location_id'               => $request->location_id,
            'provincia_id'              => $request->provincia_id,
            'description'               => $request->description,
            'saldo'                     => $request->saldo,
            'moneda_id'                 => $request->moneda_id,
            'pais_exportacion_id'       => $request->pais_exportacion_id,
            'comercio_city_user_id'     => $request->comercio_city_user_id,
            'seller_id'                 => $request->seller_id,
            'link_google_maps'          => $request->link_google_maps,
            'client_reputation_id'      => $request->client_reputation_id,
            'pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar'                 => $request->pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar,
            'address_id'                => $request->address_id,
            'user_id'                   => $this->userId(),
        ]);

        CreditAccountHelper::crear_credit_accounts('client', $model->id);

        AjustesDeVentaDelClienteHelper::sync($model, $request);

        // Hito de la prueba gratuita (C2, misión prueba-experiencia-empresa): cero costo fuera de una prueba.
        PruebaHitosHelper::emitir('prueba.cliente_creado', ['id' => (int) $model->id]);
        
        $this->sendAddModelNotification('Client', $model->id);
        return response()->json(['model' => $this->fullModel('Client', $model->id)], 201);
    }  

    public function show($id) {
        // Misión soporte-t241-m78: un cliente no asignado al empleado limitado da 404 (como un id inexistente).
        $model = AssignedClientsScopeHelper::scope_clients(Client::where('user_id', $this->userId()))->withAll()->findOrFail($id);

        return response()->json(['model' => $model], 200);
    }

    /**
     * El cliente que necesita el modal de cuenta corriente cuando se lo abre desde una mención del
     * chat del asistente (misión agente-ia-mano-derecha, §3 del contrato, 16/9/2026): su nombre,
     * cuántos movimientos tiene y sus `credit_accounts` con saldo y límite.
     *
     * Devuelve una vista reducida para el asistente. El detalle del alcance de la consulta
     * está en ClienteDeMencionIaHelper.
     *
     * Envuelto en `{ model: ... }` como el resto del API; la SPA acepta las dos formas.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse  200 {model} · 404 {message}
     */
    public function para_cuenta_corriente($id) {
        $model = ClienteDeMencionIaHelper::cliente($id, $this->userId(), UserHelper::user(true));

        if (is_null($model)) {

            return response()->json(['message' => 'Cliente no encontrado.'], 404);
        }

        return response()->json(['model' => $model], 200);
    }

    public function update(Request $request, $id) {
        // Misión soporte-t241-m78: el empleado limitado sólo consulta; no edita clientes.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $model = Client::where('user_id', $this->userId())->findOrFail($id);
        $model->name                        = $request->name;
        $model->email                       = $request->email;
        $model->phone                       = $request->phone;
        $model->address                     = $request->address;
        $model->cuil                        = $this->getCuit($request->cuil);
        $model->cuit                        = $this->getCuit($request->cuit);
        $model->dni                         = $request->dni;
        $model->razon_social                = $request->razon_social;
        $model->iva_condition_id            = $request->iva_condition_id;
        // El 0 del placeholder es "ninguna lista" y se guarda como null: ver el comentario en store().
        $model->price_type_id               = PriceTypeHelper::normalizar_price_type_id($request->price_type_id);
        $model->location_id                 = $request->location_id;
        $model->provincia_id                = $request->provincia_id;
        $model->description                 = $request->description;
        $model->saldo                       = $request->saldo;
        $model->moneda_id                   = $request->moneda_id;
        $model->pais_exportacion_id         = $request->pais_exportacion_id;
        $model->comercio_city_user_id       = $request->comercio_city_user_id;
        $model->seller_id                   = $request->seller_id;
        $model->pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar                   = $request->pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar;
        $model->address_id                  = $request->address_id;
        $model->link_google_maps            = $request->link_google_maps;
        $model->client_reputation_id        = $request->client_reputation_id;
        $model->save();
        AjustesDeVentaDelClienteHelper::sync($model, $request);
        $this->sendAddModelNotification('Client', $model->id);
        return response()->json(['model' => $this->fullModel('Client', $model->id)], 200);
    }

    /**
     * Actualiza UNICAMENTE el telefono del cliente, sin tocar el resto de sus datos.
     * A diferencia de update(), que reasigna todos los campos del cliente desde el
     * request (ver arriba), este endpoint existe para que el flujo de WhatsApp en
     * Vender pueda ofrecer "actualizar el telefono del cliente" sin riesgo de pisar
     * nombre, email, direccion, CUIT, etc. con null.
     *
     * @param Request $request Objeto de solicitud con el campo 'phone' a actualizar.
     * @param int $id ID del cliente a actualizar.
     * @return \Illuminate\Http\JsonResponse Respuesta JSON con el cliente actualizado o error.
     */
    public function update_phone(Request $request, $id) {
        // Misión soporte-t241-m78: el empleado limitado sólo consulta; no cambia teléfonos.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        // Buscar el cliente por ID.
        $model = Client::find($id);

        // Si el cliente no existe, retornar error 404.
        if (is_null($model)) {
            return response()->json(['error' => true, 'message' => 'Cliente no encontrado'], 404);
        }

        // Validar que el teléfono no esté vacío o nulo.
        if (is_null($request->phone) || trim($request->phone) == '') {
            return response()->json(['error' => true, 'message' => 'El telefono no puede estar vacio'], 422);
        }

        // Actualizar únicamente el campo 'phone'.
        $model->phone = trim($request->phone);
        $model->save();

        // Notificar a los usuarios conectados sobre la actualización.
        $this->sendAddModelNotification('Client', $model->id);

        // Retornar el cliente completo con la respuesta exitosa.
        return response()->json(['model' => $this->fullModel('Client', $model->id)], 200);
    }

    public function destroy($id) {
        // Misión soporte-t241-m78: el empleado limitado sólo consulta; no elimina clientes.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $model = Client::find($id);
        $model->delete();
        ImageController::deleteModelImages($model);
        $this->sendDeleteModelNotification('Client', $model->id);
        return response(null);
    }

    function import(Request $request) {
        // Misión soporte-t241-m78: el empleado limitado sólo consulta; no importa clientes.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $columns = GeneralHelper::getImportColumns($request);

        /*
         * Hoja elegida por el usuario en el selector del modal de importacion, 0-based.
         * Las dos claves son OPCIONALES: ausentes => hoja 0, que es la primera hoja y lo
         * que este endpoint hacia con un cliente viejo (la SPA sin desplegar).
         *
         * ⚠️ Ojo con lo que cambia de verdad: hasta esta mision, Maatwebsite recorria
         * TODAS las hojas del libro aplicandoles el mismo mapeo (ver ClientImport::sheets()).
         * Ahora se importa una sola.
         */
        // Prueba gratuita (misión prueba-experiencia-empresa, 3/11/2026): el primer import se lleva lo de ejemplo.
        PruebaHelper::borrar_semilla_antes_de_importar($this->userId(), 'excel');
        Excel::import(
            (new ClientImport(
                $columns,
                $request->create_and_edit,
                $request->start_row,
                $request->finish_row,
                $request->input('hoja', 0),
                $request->input('hoja_nombre')
            ))
                // En la prueba, el total o un título de la planilla no se carga como cliente (E8.1), como en el modal.
                ->descartando_filas_que_no_son_contactos(PruebaHelper::tiene_periodo_de_prueba($this->userId())),
            $request->file('models')
        );
        PruebaHelper::importacion_terminada($this->userId(), 'client');
    }

    /**
     * Encola la exportación de clientes a excel y responde de inmediato al frontend.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    function export() {
        // Misión soporte-t241-m78: el Excel de clientes lleva los saldos de todos; el empleado limitado no lo exporta.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $export_history = ExportHistoryHelper::create_pending(
            $this->userId(),
            $this->userId(false),
            'client'
        );

        ProcessClientExportJob::dispatch(
            $this->userId(),
            $this->userId(false),
            $export_history->id
        );

        return response()->json([
            'message' => 'La exportacion de clientes se esta procesando',
        ], 200);
    }

    function getCuit($cuit) {
        return str_replace('-', '', $cuit);
    }

    /**
     * Consulta AFIP/ARCA por CUIT (11 dígitos) o DNI (7 u 8 dígitos). El parámetro de ruta puede incluir guiones.
     * Respuesta alineada con el modal del SPA: hubo_un_error, model (cliente existente), afip_data.
     *
     * @param string $identifier CUIT o DNI (con o sin separadores en el caso del CUIT).
     * @return \Illuminate\Http\JsonResponse
     */
    function get_afip_information_by_cuit($identifier)
    {
        $digits_only = preg_replace('/\D/', '', (string) $identifier);

        $afip_controller = new AfipConstanciaInscripcionController();
        $data = $afip_controller->resolve_afip_lookup_for_client_modal($digits_only);

        if ($data['hubo_un_error']) {
            return response()->json([
                'hubo_un_error' => true,
                'error'         => $data['error'],
            ]);
        }

        $afip_data = $data['afip_data'];
        $cuit_from_afip = '';

        if (is_array($afip_data) && isset($afip_data['cuit'])) {
            $cuit_from_afip = $this->getCuit($afip_data['cuit']);
        }

        $client_model = Client::where('user_id', $this->userId())
            ->where(function ($query) use ($cuit_from_afip, $digits_only) {
                $dni_length = strlen($digits_only);

                if ($cuit_from_afip !== '') {
                    $query->where('cuit', $cuit_from_afip);
                }

                if ($dni_length >= 7 && $dni_length <= 8) {
                    if ($cuit_from_afip !== '') {
                        $query->orWhere('dni', $digits_only);
                    } else {
                        $query->where('dni', $digits_only);
                    }
                }
            })
            ->withAll()
            ->first();

        return response()->json([
            'hubo_un_error' => false,
            'model'         => $client_model,
            'client_model'  => $client_model,
            'afip_data'     => $afip_data,
        ]);
    }

    /**
     * PDF con el estado de cuenta de varios clientes (`GET client/pdf`, en routes/web.php: la SPA
     * lo abre en una pestaña nueva desde el embudo del listado). Dos caminos, los dos acotados al
     * dueño de la sesión:
     *  - `?clients_id=21-17`: los seleccionados. Un id de otro comercio se ignora igual que uno
     *    inexistente (en una base compartida los ids son correlativos entre comercios).
     *  - `?filters=[...]`: los filtros de lupa activos, con el mismo buscador del listado
     *    (SearchController::search(), que ya arranca de `user_id` = dueño).
     *
     * 🔴 Sin sesión responde 401 y NO cae en el `USER_ID` del `.env`, que es lo que hace
     * userId() cuando no hay nadie logueado: este PDF lista nombres, saldos y teléfonos. Hasta el
     * 5/10/2026 la ruta daba 500 siempre (ClientsPdf no le pasaba el dueño al encabezado), así que
     * ese hueco no se podía usar; al arreglar el 500 se habría abierto.
     *
     * @param  Request  $request
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    function pdf(Request $request) {

        // El dueño de la sesión, o nadie. UserHelper::user() no tiene el fallback al USER_ID.
        if (is_null(UserHelper::user())) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $user_id = $this->userId();

        // Los dos parámetros se leen solo como texto: `clients_id[]=1` o `filters[]=x` llegan como
        // array y no son ninguno de los dos caminos (antes, "Array to string conversion" → 500).
        $clients_id = $request->query('clients_id');
        $filters_json = $request->query('filters');

        if (is_string($clients_id) && $clients_id !== '') {

            // Solo enteros positivos: '12abc', '-3' o '1.5' no son ningún id.
            $ids = array_values(array_filter(explode('-', $clients_id), function ($id) {
                return ctype_digit($id) && (int) $id > 0;
            }));

            // Misión soporte-t241-m78: los ids que el empleado limitado no tiene asignados se ignoran como ajenos.
            $models = AssignedClientsScopeHelper::scope_clients(Client::where('user_id', $user_id))
                ->whereIn('id', $ids)
                ->with('seller')
                ->get();

            if (!count($models)) {
                return response()->json(['message' => 'Ninguno de los clientes pedidos existe.'], 422);
            }

            return $this->responder_pdf_de_clientes($models);
        }

        $filters = is_string($filters_json) ? json_decode($filters_json, true) : null;

        // Sin filtros no hay PDF: antes un pedido sin `filters` llegaba con null al buscador y
        // daba 500. La SPA ya lo frena del otro lado ("No hay filtros activos para exportar").
        if (!is_array($filters) || !count($filters)) {
            return response()->json(['message' => 'No hay filtros activos para armar el PDF.'], 422);
        }

        // 🔴 Cada `key` tiene que ser una columna real de la tabla, y eso lo valida
        // ColumnFiltersHelper::apply() para TODOS sus caminos, no este controller (misión
        // filtros-key-sin-inyeccion, 5/10/2026): un key como "1=1 OR name" con criterio sale con
        // FiltroDeColumnaInvalidoException, que contesta 422 en JSON aunque esta ruta sea de web.php.
        // Hasta esa fecha acá había un regex propio de keys: no volver a copiar la guarda en cada
        // entrada, porque la próxima entrada nueva se olvida de copiarla.
        //
        // Lo que SÍ queda acá es la forma del pedido de este PDF: cada filtro es un objeto con su
        // `key`. El helper saltea en silencio lo que no tiene esa forma, y acá eso dejaría salir el
        // PDF con TODOS los clientes del dueño por un pedido mal armado (`filters=[1]`).
        foreach ($filters as $filter) {
            if (!is_array($filter) || !isset($filter['key']) || !is_string($filter['key'])) {
                return response()->json(['message' => 'Filtro inválido.'], 422);
            }
        }
        $search_ct = new SearchController();
        $models = $search_ct->search($request, 'client', $filters);

        // El withAll() del cliente no trae el vendedor: sin esto, una consulta por fila.
        $models->loadMissing('seller');

        return $this->responder_pdf_de_clientes($models);
    }

    /**
     * Arma el PDF de clientes con el dueño de la sesión (logo, nombre del negocio, extensiones) y
     * lo responde inline, para que el navegador lo abra en la pestaña.
     *
     * @param  \Illuminate\Support\Collection  $models  Los clientes, ya acotados al dueño.
     * @return \Illuminate\Http\Response
     */
    private function responder_pdf_de_clientes($models) {
        $pdf = new ClientsPdf($models, UserHelper::getFullModel());

        return response($pdf->generar(), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="clientes.pdf"',
        ]);
    }
}
