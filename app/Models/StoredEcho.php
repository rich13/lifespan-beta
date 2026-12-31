<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stored identity of one echo, so it can have a stable URL.
 *
 * @property string $id
 * @property string $short_id
 * @property string $identity_key
 * @property string $now_span_id
 * @property string $then_span_id
 * @property string|null $event_span_id
 * @property string|null $via_span_id
 * @property string|null $connection_id
 * @property string $relation
 * @property string $edge
 * @property-read Span $nowSpan
 * @property-read Span $thenSpan
 * @property-read Span|null $eventSpan
 * @property-read Span|null $viaSpan
 */
class StoredEcho extends Model
{
    use HasUuids;

    protected $table = 'echoes';

    private const SHORT_ID_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const SHORT_ID_LENGTH = 8;

    protected $fillable = [
        'short_id',
        'identity_key',
        'now_span_id',
        'then_span_id',
        'event_span_id',
        'via_span_id',
        'connection_id',
        'relation',
        'edge',
    ];

    public function getRouteKeyName(): string
    {
        return 'short_id';
    }

    public function nowSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'now_span_id');
    }

    public function thenSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'then_span_id');
    }

    public function eventSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'event_span_id');
    }

    public function viaSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'via_span_id');
    }

    public static function generateUniqueShortId(): string
    {
        $maxAttempts = 100;
        $alphabet = self::SHORT_ID_ALPHABET;
        $len = strlen($alphabet);

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $id = '';
            for ($i = 0; $i < self::SHORT_ID_LENGTH; $i++) {
                $id .= $alphabet[random_int(0, $len - 1)];
            }
            if (! static::where('short_id', $id)->exists()) {
                return $id;
            }
        }

        throw new \RuntimeException('Could not generate unique stored echo short_id after '.$maxAttempts.' attempts');
    }
}
