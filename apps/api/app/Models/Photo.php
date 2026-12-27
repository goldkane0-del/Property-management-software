<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $property_id
 * @property string|null $unit_id
 * @property string|null $caption
 * @property string $mime_type
 * @property string $storage_key
 */
class Photo extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['property_id', 'unit_id', 'caption', 'mime_type', 'storage_key'];
}
