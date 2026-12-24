<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organisation_id
 * @property string $name
 * @property string $country
 * @property string $base_currency
 */
class LegalEntity extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['name', 'country', 'base_currency'];
}
