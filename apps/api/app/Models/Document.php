<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organisation_id
 * @property string|null $property_id
 * @property string|null $unit_id
 * @property string $category
 * @property string $title
 * @property string|null $expires_on
 * @property string|null $archived_at
 * @property bool $shared
 */
class Document extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['owner_id', 'tenant_id', 'lease_id', 'property_id', 'unit_id', 'category', 'title', 'expires_on', 'archived_at', 'shared'];
}
