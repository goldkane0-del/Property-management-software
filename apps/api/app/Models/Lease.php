<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $property_id
 * @property string $unit_id
 * @property string|null $application_id
 * @property string|null $previous_lease_id
 * @property string $type
 * @property string $status
 * @property string $starts_on
 * @property string|null $ends_on
 * @property int $rent_amount
 * @property string $currency
 * @property string $frequency
 * @property int $deposit_amount
 * @property string $deposit_holder
 * @property string $late_fee_type
 * @property int|null $late_fee_amount
 * @property int|null $late_fee_bps
 * @property int $grace_days
 * @property string|null $terminated_on
 * @property string|null $termination_reason
 */
class Lease extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['property_id', 'unit_id', 'application_id', 'previous_lease_id', 'type', 'status', 'starts_on',
        'ends_on', 'rent_amount', 'currency', 'frequency', 'deposit_amount', 'deposit_holder', 'late_fee_type',
        'late_fee_amount', 'late_fee_bps', 'grace_days', 'terminated_on', 'termination_reason'];

    protected $casts = ['rent_amount' => 'integer', 'deposit_amount' => 'integer', 'late_fee_amount' => 'integer',
        'late_fee_bps' => 'integer', 'grace_days' => 'integer'];

    /** The last day the lease runs, or null while it has no end. */
    public function lastDay(): ?string
    {
        return $this->terminated_on ?? $this->ends_on;
    }
}
