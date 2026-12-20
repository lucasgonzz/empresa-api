<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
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
 *
 * Las guardas de veracidad de «no existe» y de «quedó creado» que había acá se retiraron (dos revisiones las
 * rechazaron por cambiar respuestas verdaderas); queda la información que viaja en las consultas.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class ContraparteIaHelper
{
    /** Cuántas coincidencias parciales viajan como máximo. */
    const TOPE_PARCIALES = 5;

    /** Largo mínimo de una palabra para contar como «distintiva» en las coincidencias parciales. */
    const LARGO_MINIMO_DE_PALABRA = 4;

    /** Las palabras de relleno de un pedido sobre una cuenta: no identifican a nadie (normalizadas, sin tildes). */
    const PALABRAS_DE_RELLENO = ['cuenta', 'corriente', 'cliente', 'clientes', 'proveedor', 'proveedores', 'pago', 'pagos', 'cobro', 'cobros', 'del', 'para', 'sobre', 'saldo'];

    /** Lo que se le agrega a la nota cuando no hay ningún cliente ni proveedor que se parezca. */
    const NOTA_SIN_NOMBRES = 'Antes de decir que no existe mirá coincidencias_parciales y %s: si hay alguno, preguntá si es ése, nombrándolo como está cargado; nunca propongas un alta sin preguntarlo.';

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
}
