<?php

namespace App\Services\Meta;

use RuntimeException;

/**
 * Error al hablar con Graph (la API de Meta), ya traducido: código HTTP, código y subcódigo de Meta.
 *
 * El mensaje NUNCA lleva el token ni la URL con credenciales: es lo que se loguea y lo que el agente puede
 * llegar a repetirle al dueño. El `code` de la excepción es el estado HTTP (0 si ni siquiera hubo respuesta:
 * Meta no contestó, o se cortó la conexión).
 */
class MetaGraphException extends RuntimeException
{
    /** Códigos de Meta que significan "el token ya no sirve" (190 = inválido o vencido, 102 = sesión caída). */
    const CODIGOS_DE_TOKEN_INVALIDO = [190, 102];

    /** Código de error de Meta (`error.code`), o null si la respuesta no lo traía. */
    protected $meta_code;

    /** Subcódigo de error de Meta (`error.error_subcode`), o null. */
    protected $meta_subcode;

    /**
     * @param  string  $mensaje  Lo que dijo Meta (sin secretos).
     * @param  int  $status  Estado HTTP de la respuesta (0 si no hubo).
     * @param  int|null  $meta_code  `error.code` de Meta.
     * @param  int|null  $meta_subcode  `error.error_subcode` de Meta.
     */
    public function __construct($mensaje, $status = 0, $meta_code = null, $meta_subcode = null)
    {
        parent::__construct((string) $mensaje, (int) $status);

        $this->meta_code = is_null($meta_code) ? null : (int) $meta_code;
        $this->meta_subcode = is_null($meta_subcode) ? null : (int) $meta_subcode;
    }

    /**
     * Estado HTTP de la respuesta de Graph (0 si no hubo respuesta).
     *
     * @return int
     */
    public function status()
    {
        return (int) $this->getCode();
    }

    /**
     * Código de error de Meta (`error.code`), o null.
     *
     * @return int|null
     */
    public function meta_code()
    {
        return $this->meta_code;
    }

    /**
     * Subcódigo de error de Meta (`error.error_subcode`), o null.
     *
     * @return int|null
     */
    public function meta_subcode()
    {
        return $this->meta_subcode;
    }

    /**
     * true si el error dice que el token ya no sirve (vencido, revocado o la sesión se cayó): no se reintenta,
     * el comercio tiene que volver a conectar.
     *
     * @return bool
     */
    public function es_token_invalido()
    {
        return in_array($this->meta_code, self::CODIGOS_DE_TOKEN_INVALIDO, true);
    }
}
