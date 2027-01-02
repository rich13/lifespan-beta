<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dated sound from one life, stored so Echoes can listen without rebuilding events.
 *
 * @property string $id
 * @property string $fingerprint
 * @property string $subject_id
 * @property string $relation
 * @property string $edge
 * @property string|null $event_span_id
 * @property string|null $other_span_id
 * @property string|null $phrase_span_id
 * @property string|null $via_span_id
 * @property string|null $connection_id
 * @property string|null $connection_span_id
 * @property string $d_min
 * @property string $d_max
 * @property int|null $age_days
 * @property int|null $age_margin
 * @property bool $is_public
 * @property bool $is_first
 */
class Moment extends Model
{
    use HasUuids;

    protected $fillable = [
        'fingerprint',
        'subject_id',
        'relation',
        'edge',
        'event_span_id',
        'other_span_id',
        'phrase_span_id',
        'via_span_id',
        'connection_id',
        'connection_span_id',
        'd_min',
        'd_max',
        'age_days',
        'age_margin',
        'is_public',
        'is_first',
    ];

    protected $casts = [
        'd_min' => 'date',
        'd_max' => 'date',
        'age_days' => 'integer',
        'age_margin' => 'integer',
        'is_public' => 'boolean',
        'is_first' => 'boolean',
    ];

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'subject_id');
    }

    public function eventSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'event_span_id');
    }

    public function otherSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'other_span_id');
    }

    public function phraseSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'phrase_span_id');
    }

    public function viaSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'via_span_id');
    }

    public function connectionSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'connection_span_id');
    }
}
