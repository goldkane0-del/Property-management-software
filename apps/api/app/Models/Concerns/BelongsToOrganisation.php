<?php

namespace App\Models\Concerns;

use App\Support\Database\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** The application's own isolation layer, on top of row level security. It fails closed. */
trait BelongsToOrganisation
{
    public static function bootBelongsToOrganisation(): void
    {
        static::addGlobalScope('organisation', function (Builder $query) {
            $organisation = app(TenantContext::class)->organisationId();

            if ($organisation === null) {
                $query->whereRaw('false');

                return;
            }

            $query->where($query->getModel()->qualifyColumn('organisation_id'), $organisation);
        });

        static::creating(function (Model $model) {
            $organisation = app(TenantContext::class)->organisationId()
                ?? throw new LogicException('No organisation context.');

            $model->setAttribute('organisation_id', $organisation);
        });
    }
}
