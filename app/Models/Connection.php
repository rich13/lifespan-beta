<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use App\Support\ViewerCache;
use App\Traits\HasRelationshipAccess;
use App\Traits\Versionable;

/**
 * Represents a connection between two spans
 * 
 * @property string $id UUID of the connection
 * @property string $parent_id UUID of the parent span
 * @property string $child_id UUID of the child span
 * @property string $type The connection type (e.g. 'family', 'membership', etc.)
 * @property string $connection_span_id UUID of the span representing this connection
 * @property \Carbon\Carbon $created_at When the connection was created
 * @property \Carbon\Carbon $updated_at When the connection was last updated
 * @property-read Span $parent The parent span in the connection
 * @property-read Span $child The child span in the connection
 * @property-read ConnectionType $type The type of connection
 * @property-read Span $connectionSpan The span representing this connection
 */
class Connection extends Model
{
    use HasFactory, HasUuids, HasRelationshipAccess, Versionable;

    /**
     * When true, skip cache clearing on save/delete (used during bulk import to avoid thousands of cache operations per connection).
     */
    public static bool $skipCacheClearingDuringImport = false;

    /**
     * Eager-load connectionSpan by default so getEffectiveSortDate() and other callers don't trigger N+1.
     */
    protected $with = ['connectionSpan'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'type_id',
        'parent_id', // @deprecated Use subject_id instead
        'child_id',  // @deprecated Use object_id instead
        'connection_span_id'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'metadata' => 'array'
    ];

    /**
     * Get the subject of the connection.
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'parent_id');
    }

    /**
     * Get the object of the connection.
     */
    public function object(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'child_id');
    }

    /**
     * Get the subject ID of the connection.
     */
    public function getSubjectIdAttribute(): string
    {
        return $this->parent_id;
    }

    /**
     * Set the subject ID of the connection.
     */
    public function setSubjectIdAttribute(string $value): void
    {
        $this->parent_id = $value;
    }

    /**
     * Get the object ID of the connection.
     */
    public function getObjectIdAttribute(): string
    {
        return $this->child_id;
    }

    /**
     * Set the object ID of the connection.
     */
    public function setObjectIdAttribute(string $value): void
    {
        $this->child_id = $value;
    }

    /**
     * @deprecated Use subject() instead
     */
    public function parent(): BelongsTo
    {
        return $this->subject();
    }

    /**
     * @deprecated Use object() instead
     */
    public function child(): BelongsTo
    {
        return $this->object();
    }

    /**
     * Get the type of connection
     *
     * @return BelongsTo<ConnectionType>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(ConnectionType::class, 'type_id', 'type');
    }

    /**
     * Get the span representing this connection
     *
     * @return BelongsTo<Span>
     */
    public function connectionSpan(): BelongsTo
    {
        return $this->belongsTo(Span::class, 'connection_span_id');
    }

    /**
     * Get the formatted start date from the connection span
     */
    public function getFormattedStartDateAttribute(): ?string
    {
        return $this->connectionSpan?->formatted_start_date;
    }

    /**
     * Get the formatted end date from the connection span
     */
    public function getFormattedEndDateAttribute(): ?string
    {
        return $this->connectionSpan?->formatted_end_date;
    }

    /**
     * Scope a query to only include connections where both spans are accessible to the user.
     * This is the main way to filter connections - if you can see both spans, you can see their connection.
     */
    public function scopeAccessibleSpans(Builder $query): Builder
    {
        return $query->whereHas('parent', function ($q) {
            $q->accessibleBy();
        })->whereHas('child', function ($q) {
            $q->accessibleBy();
        });
    }

    /**
     * People are members of bands. Refuse a new employment connection to a band.
     * An existing mistaken pair can stay as it is.
     */
    public function assertAllowedSpanPair(): void
    {
        if ($this->type_id !== 'employment' || !$this->parent_id || !$this->child_id) {
            return;
        }

        if ($this->exists && !$this->isDirty(['parent_id', 'child_id', 'type_id'])) {
            return;
        }

        $parent = Span::find($this->parent_id);
        $child = Span::find($this->child_id);
        if (!$parent || !$child) {
            return;
        }

        if ($child->type_id === 'band') {
            throw new \InvalidArgumentException($parent->name . ' cannot be employed by ' . $child->name . ': people are members of bands.');
        }
    }

    /**
     * Validate that the connection_span_id references a span of type 'connection'
     */
    protected static function boot()
    {
        parent::boot();

        static::saving(function ($connection) {
            // Validate connection span type
            if ($connection->connection_span_id) {
                $span = Span::find($connection->connection_span_id);
                if (!$span || $span->type_id !== 'connection') {
                    throw new \InvalidArgumentException('connection_span_id must reference a span with type=connection');
                }
            }

            $connection->assertAllowedSpanPair();
        });

        // Clear timeline caches when connections are created, updated, or deleted
        static::saved(function ($connection) {
            if (static::$skipCacheClearingDuringImport) {
                return;
            }
            $connection->clearTimelineCaches();
            $connection->clearSetCaches();
        });

        static::deleted(function ($connection) {
            if (static::$skipCacheClearingDuringImport) {
                return;
            }
            $connection->clearTimelineCaches();
            $connection->clearSetCaches();
        });
    }

    /**
     * Clear timeline caches for both spans involved in this connection
     */
    public function clearTimelineCaches(): void
    {
        // Clear caches for both parent and child spans
        $this->clearSpanTimelineCaches($this->parent_id);
        $this->clearSpanTimelineCaches($this->child_id);
        
        // Also clear caches for the connection span if it exists
        if ($this->connection_span_id) {
            $this->clearSpanTimelineCaches($this->connection_span_id);
        }
    }

    /**
     * Clear all timeline caches for a specific span
     */
    private function clearSpanTimelineCaches(string $spanId): void
    {
        ViewerCache::forget("timeline_{$spanId}");
        ViewerCache::forget("timeline_object_{$spanId}");
        ViewerCache::forget("timeline_during_{$spanId}");

        Cache::forget("connection_types_{$spanId}");

        // Connection types that may have per-type list caches for this span (schema + actually stored edges)
        $connectionTypes = \App\Models\ConnectionType::where(function ($query) use ($spanId) {
            $span = \App\Models\Span::find($spanId);
            if ($span) {
                $query->whereJsonContains('allowed_span_types->parent', $span->type_id)
                      ->orWhereJsonContains('allowed_span_types->child', $span->type_id);
            }
        })->pluck('type');
        $actualTypeIds = \App\Models\Connection::where('parent_id', $spanId)
            ->orWhere('child_id', $spanId)
            ->pluck('type_id')
            ->unique()
            ->filter();
        $connectionTypes = $connectionTypes->merge($actualTypeIds)->unique()->values();

        ViewerCache::forget("connections_all_{$spanId}");
        ViewerCache::forget("connections_all_v3_{$spanId}");
        ViewerCache::forget("connections_all_v4_{$spanId}");
        ViewerCache::forget("connections_all_v5_{$spanId}");
        ViewerCache::forget("connections_all_v9_{$spanId}");

        foreach ($connectionTypes as $type) {
            ViewerCache::forget("connections_list_{$spanId}_{$type}");
            Cache::forget("connection_count_{$spanId}_{$type}");
        }
    }

    /**
     * Clear all set-related caches for this connection
     */
    public function clearSetCaches(): void
    {
        if ($this->parent_id) {
            ViewerCache::forget("containing_sets_{$this->parent_id}");
            ViewerCache::forget("set_contents_{$this->parent_id}");
        }

        if ($this->child_id) {
            ViewerCache::forget("containing_sets_{$this->child_id}");
        }

        if ($this->connection_span_id) {
            ViewerCache::forget("containing_sets_{$this->connection_span_id}");
        }

        if ($this->parent_id && $this->child_id) {
            Cache::forget("in_set_{$this->child_id}_{$this->parent_id}");
            Cache::forget("contains_item_{$this->parent_id}_{$this->child_id}");
        }
    }

    /**
     * Get the effective sort date for this connection (handles nested connections)
     *
     * @return array
     */
    public function getEffectiveSortDate(): array
    {
        // For has_role connections, check for nested at_organisation dates
        if ($this->type_id === 'has_role' && $this->connectionSpan) {
            // Load nested connections only when not already loaded (avoids N+1 when caller eager-loads)
            $this->connectionSpan->loadMissing([
                'connectionsAsSubject.child.type',
                'connectionsAsSubject.type',
                'connectionsAsSubject.connectionSpan'
            ]);

            // Look for at_organisation connections with dates
            foreach ($this->connectionSpan->connectionsAsSubject as $nestedConnection) {
                if ($nestedConnection->type_id === 'at_organisation' && $nestedConnection->connectionSpan) {
                    $nestedSpan = $nestedConnection->connectionSpan;
                    if ($nestedSpan->start_year) {
                        return [
                            $nestedSpan->start_year,
                            $nestedSpan->start_month ?? 0,
                            $nestedSpan->start_day ?? 0
                        ];
                    }
                }
            }
        }

        // Default to connection span dates
        $span = $this->connectionSpan;
        return [
            $span?->start_year ?? PHP_INT_MAX,
            $span?->start_month ?? PHP_INT_MAX,
            $span?->start_day ?? PHP_INT_MAX
        ];
    }

    /**
     * Whether this connection is still active at the given date (time travel aware).
     * Timeless connections with no dates are treated as active.
     */
    public function isActiveAt(?\Carbon\Carbon $date = null): bool
    {
        $date = $date ?? \App\Helpers\DateHelper::getCurrentDate();
        $connectionSpan = $this->connectionSpan;

        if (! $connectionSpan) {
            return true;
        }

        $echolocationActive = $this->echolocationActiveAt($date);
        if ($echolocationActive !== null) {
            return $echolocationActive;
        }

        $state = $connectionSpan->getTemporalStateAtDateParts(
            (int) $date->year,
            (int) $date->month,
            (int) $date->day
        );

        return $state['status'] === 'active';
    }

    /**
     * Undated echolocation connections are active only inside the known window.
     * Returns null when this connection is not an undated echolocation stay.
     */
    public function echolocationActiveAt(\Carbon\Carbon $date): ?bool
    {
        $connectionSpan = $this->connectionSpan;
        if (! $connectionSpan) {
            return null;
        }

        $metadata = $connectionSpan->metadata['echolocation'] ?? null;
        if (! is_array($metadata)) {
            return null;
        }

        if ($connectionSpan->start_year || $connectionSpan->end_year) {
            return null;
        }

        $window = $this->echolocationWindow($metadata);
        if (! $window) {
            return false;
        }

        return $date->copy()->startOfDay()->betweenIncluded($window['from'], $window['to']);
    }

    /**
     * Known window for an unfinished echolocation stay, used by the timeline
     * before both span dates are written.
     *
     * @return array{from: \Carbon\Carbon, to: \Carbon\Carbon, known: \Carbon\Carbon}|null
     */
    public function echolocationTimelineWindow(): ?array
    {
        $connectionSpan = $this->connectionSpan;
        if (! $connectionSpan || $connectionSpan->start_year || $connectionSpan->end_year) {
            return null;
        }

        $metadata = $connectionSpan->metadata['echolocation'] ?? null;
        if (! is_array($metadata)) {
            return null;
        }

        $window = $this->echolocationWindow($metadata);
        if (! $window) {
            return null;
        }

        $from = $window['from'];
        $to = $window['to'];

        if (! empty($metadata['start']['year'])) {
            $from = $this->partialDateBound($metadata['start'], false);
        }

        if (! empty($metadata['end']['year'])) {
            $to = $this->partialDateBound($metadata['end'], true);
        }

        $knownFrom = collect($metadata['there'] ?? [])->pluck('from')->filter()->min();
        $known = $knownFrom
            ? \Carbon\Carbon::parse($knownFrom)->startOfDay()
            : $from->copy();

        return [
            'from' => $from,
            'to' => $to->lt($from) ? $from->copy() : $to,
            'known' => $known,
        ];
    }

    /**
     * @param  array{year?: mixed, month?: mixed, day?: mixed}  $date
     */
    private function partialDateBound(array $date, bool $end): \Carbon\Carbon
    {
        $year = (int) $date['year'];
        $month = ! empty($date['month']) ? (int) $date['month'] : ($end ? 12 : 1);
        $day = ! empty($date['day']) ? (int) $date['day'] : 1;
        $bound = \Carbon\Carbon::createFromDate($year, $month, $day)->startOfDay();

        if ($end && empty($date['day'])) {
            return $bound->endOfMonth()->startOfDay();
        }

        return $bound;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{from: \Carbon\Carbon, to: \Carbon\Carbon}|null
     */
    private function echolocationWindow(array $metadata): ?array
    {
        $there = collect($metadata['there'] ?? [])
            ->filter(fn ($point) => ! empty($point['from']) && ! empty($point['to']));

        if ($there->isEmpty() && empty($metadata['always']) && empty($metadata['still'])) {
            return null;
        }

        $from = $there->min('from');
        $to = $there->max('to');

        if (! empty($metadata['always']) && $this->parent?->start_year && $this->parent?->start_month && $this->parent?->start_day) {
            $from = sprintf(
                '%04d-%02d-%02d',
                $this->parent->start_year,
                $this->parent->start_month,
                $this->parent->start_day
            );
        }

        if (! empty($metadata['still'])) {
            $to = \App\Helpers\DateHelper::getCurrentDate()->toDateString();
        }

        if (! $from || ! $to) {
            return null;
        }

        return [
            'from' => \Carbon\Carbon::parse($from)->startOfDay(),
            'to' => \Carbon\Carbon::parse($to)->startOfDay(),
        ];
    }

    /**
     * Predicate as read from $fromSpan towards the other end, in present or past tense.
     */
    public function getDatedPredicateFrom(Span $fromSpan): string
    {
        $this->loadMissing('type');
        $inverse = $this->parent_id !== $fromSpan->id;
        $predicate = $inverse
            ? $this->type->inverse_predicate
            : $this->type->forward_predicate;

        if ($this->isActiveAt()) {
            return $predicate;
        }

        return $this->toPastTensePredicate($predicate);
    }

    /**
     * Convert a stored present-tense predicate into a simple past form.
     * Matches micro-story wording such as "had relationship with".
     */
    public function toPastTensePredicate(string $predicate): string
    {
        $lower = strtolower($predicate);
        $exact = [
            'has relationship with' => 'had relationship with',
            'has role' => 'had the role',
            'have role' => 'had the role',
        ];

        if (isset($exact[$lower])) {
            return $exact[$lower];
        }

        $leading = [
            'has ' => 'had ',
            'have ' => 'had ',
            'is ' => 'was ',
            'are ' => 'were ',
        ];

        foreach ($leading as $from => $to) {
            if (str_starts_with($lower, $from)) {
                return $to.substr($predicate, strlen($from));
            }
        }

        return $predicate;
    }
} 