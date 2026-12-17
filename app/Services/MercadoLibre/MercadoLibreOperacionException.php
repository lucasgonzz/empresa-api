<?php

namespace App\Services\MercadoLibre;

/**
 * Falla con una indicación para el comercio y, cuando existe, un diagnóstico interno aparte.
 */
class MercadoLibreOperacionException extends \RuntimeException
{
    /** @var string Indicación elaborada por ComercioCity. */
    protected $mensaje_visible;

    /** @var bool Un punto anterior ya avisó al comercio. */
    protected $notificada;

    /**
     * @param string $mensaje_visible Texto que puede llegar al comercio.
     * @param string|null $diagnostico Detalle para los logs y los reintentos internos.
     * @param bool $notificada Si el origen ya envió la notificación.
     */
    public function __construct(string $mensaje_visible, ?string $diagnostico = null, bool $notificada = false)
    {
        parent::__construct($diagnostico ?? $mensaje_visible);
        $this->mensaje_visible = $mensaje_visible;
        $this->notificada = $notificada;
    }

    /** Devuelve exclusivamente el texto preparado para el comercio. */
    public function mensaje_visible(): string
    {
        return $this->mensaje_visible;
    }

    /** Indica si el error ya produjo un aviso. */
    public function notificada(): bool
    {
        return $this->notificada;
    }
}
