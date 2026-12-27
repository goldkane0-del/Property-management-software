<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organisation_id
 * @property string $property_id
 * @property string $name
 */
class Building extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['property_id', 'name'];
}
