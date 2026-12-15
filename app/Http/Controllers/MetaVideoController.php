<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\MetaVideoHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * El circuito del video crudo para la SPA (misión meta-campanas-agente, 14/12/2026, etapa E4). Controlador fino: toda la lógica
 * (el relé hacia el admin, los estados y los errores) vive en `MetaVideoHelper`. Contrato con la SPA en `.mision/CONTRATO-SPA-E4.md`.
 *
 *   GET  api/meta-videos                    lista (refresca los que esperan)
 *   POST api/meta-videos                    alta (V1)
 *   POST api/meta-videos/{uuid}/partes      una parte (V2), multipart: indice, sha256, parte
 *   POST api/meta-videos/{uuid}/completar   unir las partes (V3)
 *   GET  api/meta-videos/{uuid}             estado y partes recibidas (V4)
 *   POST api/meta-videos/{uuid}/enlace      URL firmada del editado (V5)
 *
 * Sólo el dueño con Agentes de IA (`check_extencion_empresa:agentes_ia` + `solo_el_dueno_ia`, 403 si no).
 */
class MetaVideoController extends Controller
{
    /**
     * Segunda llave, igual que en la conexión de Meta: la persona de la sesión web tiene que ser el dueño o un administrador.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware(function ($request, $next) {

            $persona = Auth::guard('web')->user();

            if ($persona && !is_null($persona->owner_id) && empty($persona->admin_access)) {

                return response()->json(['message' => 'Solo el dueño del negocio puede subir videos.'], 403);
            }

            return $next($request);
        });
    }

    /**
     * Los videos del negocio.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index()
    {
        return response()->json(['videos' => MetaVideoHelper::listar($this->userId())], 200);
    }

    /**
     * Alta del video en el admin (V1).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        return $this->responder(MetaVideoHelper::alta($this->userId(), $request->all()));
    }

    /**
     * Una parte del video: se reenvía al admin en el acto (V2).
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $uuid
     * @return \Illuminate\Http\JsonResponse
     */
    public function parte(Request $request, $uuid)
    {
        $video = MetaVideoHelper::del_dueno($this->userId(), $uuid);

        if (!$video) {

            return $this->no_encontrado();
        }

        return $this->responder(MetaVideoHelper::parte($video, $request->input('indice'), $request->input('sha256'), $request->file('parte')));
    }

    /**
     * Cierra la subida (V3).
     *
     * @param  string  $uuid
     * @return \Illuminate\Http\JsonResponse
     */
    public function completar($uuid)
    {
        $video = MetaVideoHelper::del_dueno($this->userId(), $uuid);

        return $video ? $this->responder(MetaVideoHelper::completar($video)) : $this->no_encontrado();
    }

    /**
     * Estado del video y partes recibidas (V4).
     *
     * @param  string  $uuid
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($uuid)
    {
        $video = MetaVideoHelper::del_dueno($this->userId(), $uuid);

        return $video ? $this->responder(MetaVideoHelper::detalle($video)) : $this->no_encontrado();
    }

    /**
     * URL firmada del editado (V5).
     *
     * @param  string  $uuid
     * @return \Illuminate\Http\JsonResponse
     */
    public function enlace($uuid)
    {
        $video = MetaVideoHelper::del_dueno($this->userId(), $uuid);

        return $video ? $this->responder(MetaVideoHelper::enlace($video)) : $this->no_encontrado();
    }

    /**
     * Manda al navegador lo que armó el helper.
     *
     * @param  array  $resultado  `['status', 'body']`.
     * @return \Illuminate\Http\JsonResponse
     */
    protected function responder(array $resultado)
    {
        return response()->json($resultado['body'], $resultado['status']);
    }

    /**
     * 404 de un video que no existe o es de otro negocio.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function no_encontrado()
    {
        return response()->json(['error' => 'No encontré ese video.'], 404);
    }
}
