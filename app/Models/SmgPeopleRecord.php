<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $smg_uid
 * @property string $name
 * @property string $kind
 * @property string|null $source
 * @property int|null $birth_year
 * @property int|null $death_year
 * @property string|null $occupation
 * @property string|null $nationality
 * @property string|null $birth_place
 * @property string|null $description
 * @property string|null $aliases
 * @property array $record
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 */
class SmgPeopleRecord extends Model
{
    protected $fillable = [
        'smg_uid',
        'name',
        'kind',
        'source',
        'birth_year',
        'death_year',
        'occupation',
        'nationality',
        'birth_place',
        'description',
        'aliases',
        'record',
    ];

    protected $casts = [
        'birth_year' => 'integer',
        'death_year' => 'integer',
        'record' => 'array',
    ];
};
