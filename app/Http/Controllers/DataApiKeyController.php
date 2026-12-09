<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\DataApiKeyHelper;
use App\Http\Controllers\Helpers\UserHelper;
use Illuminate\Http\Request;

/**
 * Administracion de las claves de acceso a datos (mision api-datos-tableros, f2), desde la pantalla "Tableros
 * externos". Va dentro de `auth:sanctum` (cookie del sistema: ninguna clave MCP ni de datos puede administrar
 * claves), con la extension `api_datos` y solo el dueño o un administrador.
 *
 *   GET    api/data-api-keys           → las claves del comercio, con su uso de los ultimos 30 dias
 *   GET    api/data-api-keys/datasets  → el catalogo de datasets y la URL base
 *   POST   api/data-api-keys           → crea una clave y la devuelve UNA sola vez
 *   DELETE api/data-api-keys/{id}      → la revoca (corta al instante)
 *
 * Valida en el backend (razon fuerte: es una frontera de seguridad).
 */
class DataApiKeyController extends Controller
{
    /**
     * @return \Illuminate\Http\JsonResponse
     */
    public function index()
    {
        return response()->json(['models' => DataApiKeyHelper::listado(UserHelper::userId())]);
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     */
    public function datasets()
    {
        return response()->json([
            'base_url' => url('api/datos/v1'),
            'models'   => DataApiKeyHelper::catalogo(UserHelper::userId()),
        ]);
    }

    /**
     * @param \Illuminate\Http\Request $request  nombre, alcances[].
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $dueno_id = UserHelper::userId();
        $persona = UserHelper::user(false);

        $error = DataApiKeyHelper::validar($dueno_id, $request->input('nombre'), $request->input('alcances'));

        if (!is_null($error)) {
            return response()->json(['message' => $error], 422);
        }

        $resultado = DataApiKeyHelper::crear($dueno_id, is_null($persona) ? null : $persona->id, $request->input('nombre'), $request->input('alcances'));

        if (isset($resultado['error'])) {
            return response()->json(['message' => $resultado['error']], 422);
        }

        return response()->json([
            'model' => $this->fullModel('DataApiKey', $resultado['model']->id),
            'clave' => $resultado['clave'],
        ], 201);
    }

    /**
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        $modelo = DataApiKeyHelper::revocar(UserHelper::userId(), $id);

        if (is_null($modelo)) {
            return response()->json(['message' => 'No encontramos esa clave.'], 404);
        }

        return response()->json(['model' => $this->fullModel('DataApiKey', $modelo->id)]);
    }
}
