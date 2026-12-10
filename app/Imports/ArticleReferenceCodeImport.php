<?php

namespace App\Imports;

/**
 * Lee la primera hoja del Excel de equivalencias: un artículo (código interno y/o de proveedor) y sus
 * referencias separadas por coma o punto y coma. Reutiliza todo el lector del Excel de compatibilidades.
 */
class ArticleReferenceCodeImport extends VehicleCompatibilityImport
{
    /** Encabezados aceptados, con independencia de caso, espacios o tildes. */
    const HEADINGS = [
        'codigo_interno' => 'internal_code',
        'codigo_proveedor' => 'provider_code',
        'referencias' => 'references',
        'referencia' => 'references',
    ];

    /**
     * Sólo las referencias son obligatorias (más un encabezado de código).
     *
     * @return array
     */
    protected function required_columns(): array
    {
        return ['references'];
    }

    /**
     * Mensaje cuando faltan encabezados obligatorios.
     *
     * @return string
     */
    protected function missing_columns_message(): string
    {
        return 'La primera fila debe incluir referencias y al menos un encabezado de código.';
    }
}
