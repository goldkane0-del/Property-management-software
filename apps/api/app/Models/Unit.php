<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organisation_id
 * @property string $property_id
 * @property string|null $building_id
 * @property string $number
 * @property string $type
 * @property string|null $size
 * @property string|null $size_unit
 * @property int|null $bedrooms
 * @property string $status
 * @property string|null $archived_at
 */
class Unit extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['property_id', 'building_id', 'number', 'type', 'size', 'size_unit', 'bedrooms', 'status', 'archived_at'];

    protected $casts = ['bedrooms' => 'integer'];
}
