<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organisation_id
 * @property string $name
 * @property string|null $archived_at
 */
class Branch extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['name', 'archived_at'];
}
