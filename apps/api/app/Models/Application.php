<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $property_id
 * @property string $unit_id
 * @property string $tenant_id
 * @property string $status
 * @property string|null $desired_start
 * @property int|null $monthly_income
 * @property string $currency
 * @property string|null $employer
 * @property string|null $message
 * @property string|null $decision_note
 */
class Application extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['property_id', 'unit_id', 'tenant_id', 'status', 'desired_start', 'monthly_income', 'currency', 'employer', 'message', 'decision_note', 'decided_by', 'decided_at'];
}
