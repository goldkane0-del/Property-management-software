<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $legal_entity_id
 * @property string $base_currency
 * @property int $fiscal_year_start_month
 * @property string $rounding
 * @property string $journal_prefix
 * @property bool $two_person_distributions
 * @property bool $allow_negative_owner_funds
 */
class Books extends Model
{
    use BelongsToOrganisation;
    use HasUuids;

    protected $table = 'books';

    protected $fillable = ['legal_entity_id', 'base_currency', 'fiscal_year_start_month', 'rounding', 'journal_prefix',
        'two_person_distributions', 'allow_negative_owner_funds'];

    protected $casts = ['fiscal_year_start_month' => 'integer', 'two_person_distributions' => 'boolean',
        'allow_negative_owner_funds' => 'boolean'];
}
