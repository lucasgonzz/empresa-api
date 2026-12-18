<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Provider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PROVEEDORES BORRADOS desde el asistente: encontrarlos, decir cuándo y quién los borró y restaurarlos con una tarjeta
 * (misión asistente-diario-20261218, unidad X1).
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 198). Un dueño dijo «se borró el proveedor Ferre Total». El asistente buscó en
 * sus proveedores activos, no lo encontró y no pudo ayudar: `consultar_proveedores` no ve los borrados (soft delete) y no
 * existía ninguna herramienta que los viera. Además había otro proveedor activo con el mismo nombre, y restaurar el borrado
 * deja dos con ese nombre: la tarjeta lo avisa antes del sí.
 *
 * Tres piezas:
 *  - `consultar()` (herramienta `consultar_proveedores_borrados`): lectura. Cuándo se borró (`deleted_at`), quién (la
 *    auditoría global, si quedó registrada) y si ya hay otro activo con el mismo nombre. Nunca devuelve IP, lote ni los
 *    valores viejos de la auditoría.
 *  - `proponer()` (herramienta `proponer_restaurar_proveedor`): arma la tarjeta. 🔴 SIEMPRE espera el sí
 *    (HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES), también con el dueño en «directo».
 *  - `ejecutar()`: al confirmar, vuelve a mirar permiso y estado y restaura (lo mismo que hace la Papelera para un proveedor).
 *
 * Permiso: restaurar pide `provider.delete` (quien puede borrar puede deshacerlo; el dueño pasa siempre). La Papelera de la
 * pantalla no chequea permiso: eso no se toca acá.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class ProveedoresBorradosIaHelper
{
    /** El permiso para restaurar: el mismo que se pide para borrar un proveedor. */
    const PERMISO = 'provider.delete';

    /** Cuántos proveedores borrados devuelve la consulta como máximo. */
    const TOPE = 10;

    /** Lo que se dice de «quién» cuando la auditoría no tiene el borrado o no sabe quién fue. */
    const SIN_REGISTRO = 'no quedó registrado';

    /**
     * Herramienta consultar_proveedores_borrados: los proveedores borrados del negocio, los más recientes primero.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $busqueda  Nombre o parte del nombre; vacío trae los últimos borrados.
     * @return array  {proveedores_borrados: [{id, proveedor, borrado_el, borrado_por, activo_con_el_mismo_nombre}], hay_mas?, nota?}
     */
    public static function consultar(ContextoDeCargaIa $contexto, $busqueda)
    {
        $busqueda = trim((string) $busqueda);

        $query = Provider::onlyTrashed()->where('user_id', $contexto->owner_id);

        if ($busqueda !== '') {

            BusquedaPorPalabrasIaHelper::filtrar($query, $busqueda, ['name']);
        }

        // Uno más que el tope: si vuelve, la lista no es completa.
        $filas = $query->orderBy('deleted_at', 'desc')->orderBy('id', 'desc')->limit(self::TOPE + 1)->get(['id', 'name', 'deleted_at']);

        if (!count($filas)) {

            return [
                'proveedores_borrados' => [],
                'nota'                 => 'No hay proveedores borrados' . ($busqueda === '' ? '' : ' que se llamen «' . $busqueda . '»') . '.',
            ];
        }

        $hay_mas = count($filas) > self::TOPE;

        $lista = [];

        foreach ($filas->take(self::TOPE) as $proveedor) {

            $activo = self::activo_con_el_mismo_nombre($contexto, $proveedor);

            $lista[] = [
                'id'                         => (int) $proveedor->id,
                'proveedor'                  => (string) $proveedor->name,
                'borrado_el'                 => is_null($proveedor->deleted_at) ? self::SIN_REGISTRO : $proveedor->deleted_at->format('d/m/Y H:i'),
                'borrado_por'                => self::quien_lo_borro($proveedor),
                'activo_con_el_mismo_nombre' => is_null($activo) ? null : [
                    'id'        => (int) $activo->id,
                    'proveedor' => (string) $activo->name,
                    'creado_el' => is_null($activo->created_at) ? null : $activo->created_at->format('d/m/Y'),
                ],
            ];
        }

        $respuesta = ['proveedores_borrados' => $lista];

        if ($hay_mas) {

            $respuesta['hay_mas'] = true;
            $respuesta['nota'] = 'Hay más proveedores borrados que los ' . self::TOPE . ' más recientes: esta no es la lista completa. Si buscás uno puntual, probá con su nombre.';
        }

        return $respuesta;
    }

    /**
     * Herramienta proponer_restaurar_proveedor: arma la tarjeta para restaurar un proveedor borrado.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  proveedor_id (obligatorio), reemplaza_a (opcional).
     * @return array  Respuesta de la herramienta.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('restaurar proveedores'));
        }

        $proveedor_id = (int) EntradaDeCargaIa::valor($input, 'proveedor_id');

        if ($proveedor_id <= 0) {

            return RespuestaDeCargaIa::faltan(['qué proveedor borrado se restaura (pedí el id con consultar_proveedores_borrados)']);
        }

        $proveedor = Provider::withTrashed()->where('user_id', $contexto->owner_id)->where('id', $proveedor_id)->first();

        if (is_null($proveedor)) {

            return RespuestaDeCargaIa::error('No encontré ese proveedor entre los borrados.');
        }

        if (is_null($proveedor->deleted_at)) {

            return RespuestaDeCargaIa::error('Ese proveedor no está borrado.');
        }

        $activo = self::activo_con_el_mismo_nombre($contexto, $proveedor);
        $quien = self::quien_lo_borro($proveedor);

        $renglones = [
            ['etiqueta' => 'Proveedor', 'valor' => (string) $proveedor->name],
            ['etiqueta' => 'Borrado el', 'valor' => $proveedor->deleted_at->format('d/m/Y H:i')],
            ['etiqueta' => 'Borrado por', 'valor' => $quien],
        ];

        $presentacion = [
            'titulo'    => 'Restaurar el proveedor ' . $proveedor->name,
            'renglones' => $renglones,
        ];

        if (!is_null($activo)) {

            $presentacion['aviso'] = 'Ya tenés otro proveedor activo llamado «' . $activo->name . '» (N° ' . (int) $activo->id . ', creado el '
                . (is_null($activo->created_at) ? 'sin fecha' : $activo->created_at->format('d/m/Y')) . '). Si lo restaurás vas a tener dos con el mismo nombre.';
        }

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_RESTAURAR_PROVEEDOR,
            'restaurar_proveedor:' . (int) $proveedor->id,
            ['proveedor_id' => (int) $proveedor->id, 'proveedor' => (string) $proveedor->name],
            $presentacion,
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        return AccionesIaHelper::respuesta_de_propuesta($creada, 'Restaurar ' . $proveedor->name, ['ya_hay_otro_activo' => !is_null($activo)]);
    }

    /**
     * Restaura el proveedor de la tarjeta. Corre adentro de la transacción de EjecutorAccionesIaHelper.
     *
     * 🔴 Se vuelve a mirar el permiso y que el proveedor siga borrado: si alguien lo restauró entre la propuesta y el sí
     * (por ejemplo desde la Papelera) no se hace nada.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion
     * @return array  {texto, proveedor_id}
     *
     * @throws AccionIaException  422 si ya no se puede hacer.
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            throw new AccionIaException(422, PermisosIaHelper::mensaje_sin_permiso('restaurar proveedores'));
        }

        $datos = is_array($accion->datos) ? $accion->datos : [];
        $proveedor_id = isset($datos['proveedor_id']) ? (int) $datos['proveedor_id'] : 0;

        if ($proveedor_id <= 0) {

            throw new AccionIaException(422, 'La tarjeta no tiene un proveedor. Pedímela de nuevo.');
        }

        // Se lee con la fila bloqueada, dentro del dueño: nunca se restaura un proveedor ajeno.
        $proveedor = Provider::withTrashed()->where('user_id', $contexto->owner_id)->where('id', $proveedor_id)->lockForUpdate()->first();

        if (is_null($proveedor)) {

            throw new AccionIaException(422, 'Ese proveedor ya no existe: no hice nada.');
        }

        if (is_null($proveedor->deleted_at)) {

            throw new AccionIaException(422, 'Ese proveedor ya no está borrado: no hice nada.');
        }

        // Lo mismo que hace la Papelera para un proveedor.
        $proveedor->restore();

        return [
            'texto'        => 'Restauré el proveedor «' . $proveedor->name . '». Vuelve a aparecer en Proveedores con su cuenta corriente.',
            'proveedor_id' => (int) $proveedor->id,
        ];
    }

    // ------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Quién borró al proveedor según la auditoría global (última fila `deleted` de ese proveedor). Si no hay fila, no tiene
     * actor o la tabla no existe todavía, «no quedó registrado». Sólo se lee el nombre del actor.
     *
     * @param  \App\Models\Provider  $proveedor
     * @return string
     */
    protected static function quien_lo_borro(Provider $proveedor)
    {
        if (!Schema::hasTable('audit_logs')) {

            return self::SIN_REGISTRO;
        }

        $fila = DB::table('audit_logs')
            ->where('auditable_type', Provider::class)
            ->where('auditable_id', (int) $proveedor->id)
            ->where('event', 'deleted')
            ->orderBy('id', 'desc')
            ->first(['actor_name']);

        return (is_null($fila) || empty($fila->actor_name)) ? self::SIN_REGISTRO : (string) $fila->actor_name;
    }

    /**
     * El proveedor NO borrado del mismo dueño cuyo nombre es igual (sin mayúsculas ni espacios de los bordes), o null.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\Provider  $proveedor  El borrado.
     * @return \App\Models\Provider|null
     */
    protected static function activo_con_el_mismo_nombre(ContextoDeCargaIa $contexto, Provider $proveedor)
    {
        $nombre = mb_strtolower(trim((string) $proveedor->name));

        if ($nombre === '') {

            return null;
        }

        return Provider::where('user_id', $contexto->owner_id)
            ->where('id', '!=', (int) $proveedor->id)
            ->whereRaw('LOWER(TRIM(name)) = ?', [$nombre])
            ->orderBy('id', 'desc')
            ->first(['id', 'name', 'created_at']);
    }
}
