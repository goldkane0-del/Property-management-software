<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organisation_id
 * @property string $user_id
 * @property string $status
 * @property string|null $job_title
 * @property string|null $phone
 * @property string|null $branch_id
 * @property int|null $sessions_revoked_at
 */
class Membership extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['user_id', 'status', 'job_title', 'phone', 'branch_id', 'sessions_revoked_at'];

    protected $casts = ['sessions_revoked_at' => 'integer'];
}
