<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Records that a person's moments have been rebuilt, including people with no events.
 *
 * @property string $subject_id
 * @property \Illuminate\Support\Carbon $rebuilt_at
 */
class MomentRebuild extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'subject_id';

    protected $keyType = 'string';

    protected $fillable = [
        'subject_id',
        'rebuilt_at',
    ];

    protected $casts = [
        'rebuilt_at' => 'datetime',
    ];

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'subject_id');
    }
}
