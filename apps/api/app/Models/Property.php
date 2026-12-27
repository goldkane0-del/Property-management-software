<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organisation_id
 * @property string $legal_entity_id
 * @property string|null $branch_id
 * @property string $name
 * @property string $type
 * @property string $currency
 * @property string $address_line
 * @property string $city
 * @property string|null $region
 * @property string $country
 * @property string|null $postal_code
 * @property string|null $description
 * @property string|null $archived_at
 * @property string $status
 */
class Property extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['legal_entity_id', 'branch_id', 'name', 'type', 'currency', 'address_line', 'city', 'region', 'country', 'postal_code', 'description', 'archived_at', 'status'];
}
