<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $kind
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 */
class Party extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $fillable = ['kind', 'name', 'email', 'phone', 'address'];
}
