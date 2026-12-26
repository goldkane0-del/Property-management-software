<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $property_id
 * @property string $valued_on
 * @property int $amount
 * @property string $currency
 * @property string|null $note
 */
class Valuation extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['property_id', 'valued_on', 'amount', 'currency', 'note'];
}
