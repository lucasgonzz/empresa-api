<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Recap anual de un dueño: link y estado de «visto» que empuja el admin por `admin-sync/recap-anual`.
 * Una fila por dueño y año (índice único `ar_owner_year_uq`).
 */
class AnnualRecap extends Model
{
    /** @var array<int, string> Campos asignables en masa. */
    protected $fillable = ['owner_id', 'year', 'url', 'viewed_at', 'state_version'];

    /** @var array<string, string> Conversiones de tipo. */
    protected $casts = [
        'owner_id'      => 'integer',
        'year'          => 'integer',
        'viewed_at'     => 'datetime',
        'state_version' => 'integer',
    ];

    /**
     * Sin relaciones para precargar; existe porque todo modelo nuevo lo declara.
     *
     * @param  \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithAll($query)
    {
        return $query;
    }
}
