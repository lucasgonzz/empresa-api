<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\ArticleOfferCashPriceHelper;
use App\Models\ArticlePdf;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * ABM de plantillas de diseño para el PDF de ofertas de artículos.
 */
class ArticlePdfController extends Controller
{
    /**
     * Reglas de validación para crear o actualizar una plantilla (flags booleanos sin `$casts` en el modelo).
     *
     * @return array<string, string|array<int, string>>
     */
    protected function rules_article_pdf()
    {
        return [
            'nombre' => 'required|string|max:120',
            'titulo' => 'nullable|string|max:200',
            'mostrar_precio_anterior' => 'boolean',
            'texto_personalizado' => 'nullable|string',
            'motrar_fecha_impresion' => 'boolean',
            'mostrar_precio_efectivo' => 'boolean',
            'texto_negro' => 'boolean',
        ];
    }

    /**
     * Valida el descuento vinculado del request y devuelve el id normalizado (null = sin vínculo).
     *
     * Razón fuerte para validar en el backend (misión de soporte t173-m52): un descuento ajeno,
     * borrado, de cliente o con porcentaje fuera de rango tiene que dar un 422 con un texto que diga
     * el problema y qué hacer, no un «Server Error» ni un cartel sin recuadro sin avisar.
     *
     * @param \Illuminate\Http\Request $request
     * @return int|null
     * @throws \Illuminate\Validation\ValidationException  Con el mensaje en `errors.discount_id`.
     */
    protected function validated_discount_id(Request $request)
    {
        $discount_id = ArticleOfferCashPriceHelper::normalize_discount_id($request->input('discount_id'));
        $problem = ArticleOfferCashPriceHelper::linked_discount_problem($discount_id, $this->userId());

        if (!is_null($problem)) {
            throw ValidationException::withMessages(['discount_id' => [$problem]]);
        }

        return $discount_id;
    }

    /**
     * Lista las plantillas del usuario autenticado (owner).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index()
    {
        $models = ArticlePdf::where('user_id', $this->userId())
            ->orderBy('nombre', 'ASC')
            ->withAll()
            ->get();

        return response()->json(['models' => $models], 200);
    }

    /**
     * Persiste una nueva plantilla.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $request->validate($this->rules_article_pdf());
        $discount_id = $this->validated_discount_id($request);

        $model = ArticlePdf::create([
            'nombre' => $request->nombre,
            'titulo' => $request->titulo,
            'mostrar_precio_anterior' => $request->boolean('mostrar_precio_anterior'),
            'texto_personalizado' => $request->texto_personalizado,
            'motrar_fecha_impresion' => $request->boolean('motrar_fecha_impresion'),
            // Formato "pagando en efectivo o transferencia": apagado si el campo no viene.
            'mostrar_precio_efectivo' => $request->boolean('mostrar_precio_efectivo'),
            // Textos del cartel en negro en vez de azul marino: apagado si el campo no viene.
            'texto_negro' => $request->boolean('texto_negro'),
            // Descuento general vinculado al recuadro de efectivo: null si el campo no viene.
            'discount_id' => $discount_id,
            'user_id' => $this->userId(),
        ]);

        return response()->json(['model' => $this->fullModel('ArticlePdf', $model->id)], 201);
    }

    /**
     * Muestra una plantilla por id.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id)
    {
        ArticlePdf::where('user_id', $this->userId())->where('id', $id)->firstOrFail();

        return response()->json(['model' => $this->fullModel('ArticlePdf', $id)], 200);
    }

    /**
     * Actualiza una plantilla existente.
     *
     * @param \Illuminate\Http\Request $request
     * @param int                      $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id)
    {
        $model = ArticlePdf::where('user_id', $this->userId())->where('id', $id)->firstOrFail();

        $request->validate($this->rules_article_pdf());
        $discount_id = $request->has('discount_id') ? $this->validated_discount_id($request) : null;

        $model->nombre = $request->nombre;
        $model->titulo = $request->titulo;
        $model->mostrar_precio_anterior = $request->boolean('mostrar_precio_anterior');
        $model->texto_personalizado = $request->texto_personalizado;
        $model->motrar_fecha_impresion = $request->boolean('motrar_fecha_impresion');
        /*
         * Sólo se toca si el campo viene en el request: un SPA viejo en caché (o un PUT parcial)
         * no manda `mostrar_precio_efectivo` y no puede apagar una opción que el cliente prendió.
         */
        if ($request->has('mostrar_precio_efectivo')) {
            $model->mostrar_precio_efectivo = $request->boolean('mostrar_precio_efectivo');
        }
        // Mismo criterio para `texto_negro`: un PUT sin el campo no apaga la opción.
        if ($request->has('texto_negro')) {
            $model->texto_negro = $request->boolean('texto_negro');
        }
        // Mismo criterio: un SPA viejo que no manda `discount_id` no puede borrar el vínculo.
        if ($request->has('discount_id')) {
            $model->discount_id = $discount_id;
        }
        $model->save();

        return response()->json(['model' => $this->fullModel('ArticlePdf', $model->id)], 200);
    }

    /**
     * Elimina una plantilla.
     *
     * @param int $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $model = ArticlePdf::where('user_id', $this->userId())->where('id', $id)->firstOrFail();
        $deleted_id = $model->id;
        $model->delete();
        $this->sendDeleteModelNotification('ArticlePdf', $deleted_id);

        return response(null, 200);
    }
}
