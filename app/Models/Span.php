<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\SpanCapabilities\SpanCapabilityRegistry;
use App\Models\SpanCapabilities\SpanCapability;
use App\Models\Traits\HasSpanCapabilities;
use App\Models\Traits\HasFamilyCapabilities;
use App\Models\Traits\HasGeospatialCapabilities;
use App\Models\Traits\HasBandCapabilities;
use App\Traits\Versionable;
use App\Models\User;
use App\Models\Connection;
use App\Services\SetFilterService;
use App\Support\ViewerCache;
use Illuminate\Database\Eloquent\Builder;

/**
 * Represents a span of time or an entity that exists in time.
 * This is the core model of the Lifespan system.
 *
 * A span can be of any type defined in the span_types table, with common examples being:
 * - person: An individual with birth date and optional death date
 * - event: A historical event with start and end dates
 * - place: A location with founding date and optional closure date
 * - connection: A relationship between two spans with its own temporal existence
 * 
 * Access control is managed through three levels:
 * - private: Only visible to owner and admin
 * - shared: Visible to owner, admin, and users with explicit permissions
 * - public: Visible to all users
 * 
 * @property string $id UUID of the span
 * @property string $name Human-readable name
 * @property string $short_id Unique 8-char base62 id (for URLs / sharing)
 * @property string $type_id Foreign key to span_types table
 * @property string $state Current state (placeholder, draft, or complete)
 * @property string|null $description Optional long-form description
 * @property bool $description_from_wikipedia Whether the current description text is a Wikipedia extract
 * @property string|null $notes Internal notes about the span
 * @property string $access_level Access level (private, shared, public)
 * @property int|null $start_year Starting year
 * @property int|null $start_month Starting month (1-12)
 * @property int|null $start_day Starting day (1-31)
 * @property string $start_precision Precision of start date ('year', 'month', 'day')
 * @property int|null $end_year Ending year (null for ongoing)
 * @property int|null $end_month Ending month (1-12)
 * @property int|null $end_day Ending day (1-31)
 * @property string $end_precision Precision of end date ('year', 'month', 'day')
 * @property array $metadata JSON metadata specific to the span type
 * @property array $sources Array of source information
 * @property \Carbon\Carbon $created_at When the span was created
 * @property \Carbon\Carbon $updated_at When the span was last updated
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $users Users with access to this span
 * @property-read User $owner User who owns this span
 * @property-read User $updater User who last updated this span
 * @property-read SpanType $type The type definition for this span
 * @property-read string $formatted_start_date Formatted start date based on precision
 * @property-read string $formatted_end_date Formatted end date based on precision
 * @property-read string|null $formatted_date_range Compact range with en dash, or one date when start and end match
 * @property-read string|null $formatted_year_range Year-only range for compact cards
 * @property-read bool $is_ongoing Whether the span has no end date
 */
class Span extends Model
{
    use HasUuids, HasFactory, HasSpanCapabilities, HasFamilyCapabilities, HasGeospatialCapabilities, HasBandCapabilities, Versionable;

    public const IMPROVEMENT_AUTO = 'auto';

    public const IMPROVEMENT_DEFER = 'defer';

    /**
     * Place state changes waiting to be geocoded after the current save.
     *
     * @var array<string, array{old: string|null, new: string|null}>
     */
    protected static array $pendingPlaceGeocodeTransitions = [];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'type_id',
        'slug',
        'short_id',
        'start_year',
        'start_month',
        'start_day',
        'end_year',
        'end_month',
        'end_day',
        'metadata',
        'owner_id',
        'updater_id',
        'access_level',
        'state',
        'description',
        'description_from_wikipedia',
        'notes',
        'start_precision',
        'end_precision',
        'sources',
        'permissions_value',
        'permission_mode',
        'filter_type',
        'filter_criteria',
        'is_predefined',
        'improvement_mode',
        'improvement_generation',
        'improvement_parent_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'id' => 'string',
        'owner_id' => 'string',
        'updater_id' => 'string',
        'metadata' => 'array',
        'sources' => 'array',
        'description_from_wikipedia' => 'boolean',
        'is_personal_span' => 'boolean',
        'permissions' => 'integer',
        'permissions_value' => 'integer',
        'start_year' => 'integer',
        'start_month' => 'integer',
        'start_day' => 'integer',
        'end_year' => 'integer',
        'end_month' => 'integer',
        'end_day' => 'integer',
        'start_precision' => 'string',
        'end_precision' => 'string',
        'permission_mode' => 'string',
        'access_level' => 'string',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'improvement_generation' => 'integer',
    ];

    /**
     * Set for the duration of a Wikipedia description import so the saving hook
     * keeps the flag that was chosen for this save.
     */
    public bool $syncingWikipediaDescription = false;

    /**
     * Generated columns. Not part of the span payload.
     * Date bounds stay uncast: Postgres can store infinity for an open end.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'place_latitude',
        'place_longitude',
        'start_min',
        'start_max',
        'end_min',
        'end_max',
    ];

    /**
     * Collapse line breaks and other whitespace in a single-line field to spaces.
     */
    public static function sanitiseSingleLineText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $sanitised = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($sanitised);
    }

    /**
     * Oldest first, then name. People with no birth date go last.
     *
     * @param  iterable<int, self>  $spans
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function sortByAgeOldestFirst(iterable $spans): \Illuminate\Support\Collection
    {
        return collect($spans)
            ->sortBy(fn (self $span) => $span->ageSortTuple())
            ->values();
    }

    /**
     * @param  iterable<int, Connection>  $connections
     * @return \Illuminate\Support\Collection<int, Connection>
     */
    public static function sortFeaturedConnectionsByAge(iterable $connections): \Illuminate\Support\Collection
    {
        return collect($connections)
            ->sortBy(function (Connection $connection) {
                if (! $connection->child) {
                    return [2, '', ''];
                }

                return $connection->child->ageSortTuple();
            })
            ->values();
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     */
    public function ageSortTuple(): array
    {
        $birth = $this->ageSortDate();

        return [$birth === null ? 1 : 0, $birth ?? '', $this->name];
    }

    protected function ageSortDate(): ?string
    {
        if ($this->start_min) {
            return substr((string) $this->start_min, 0, 10);
        }

        if (! $this->start_year) {
            return null;
        }

        return sprintf(
            '%04d-%02d-%02d',
            (int) $this->start_year,
            (int) ($this->start_month ?: 1),
            (int) ($this->start_day ?: 1)
        );
    }

    public function setNameAttribute(?string $value): void
    {
        $this->attributes['name'] = static::sanitiseSingleLineText($value);
    }

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Generate UUID if not set
        static::creating(function ($span) {
            if (!$span->id) {
                $span->id = (string) Str::uuid();
            }
        });

        // Generate short_id for all spans (canonical URL for connections, sharing for nouns)
        static::creating(function ($span) {
            if (empty($span->short_id)) {
                $span->short_id = self::generateUniqueShortId();
            }
        });

        // Set things as public by default (track and album subtypes always public)
        static::creating(function ($span) {
            $subtype = $span->metadata['subtype'] ?? null;
            $isTrackOrAlbum = in_array($subtype, ['track', 'album'], true);
            if ($span->type_id === 'thing' && $isTrackOrAlbum) {
                $span->access_level = 'public';
            } elseif ($span->type_id === 'thing' && !isset($span->access_level)) {
                $span->access_level = 'public';
            }

            // System-owned spans should always be public (sets, connections, etc.)
            if (!isset($span->access_level)) {
                $systemUser = User::where('email', 'system@lifespan.app')->first();
                if ($systemUser && $span->owner_id === $systemUser->id) {
                    $span->access_level = 'public';
                }
            }
            
            // Connection spans should always be public
            if ($span->type_id === 'connection' && !isset($span->access_level)) {
                $span->access_level = 'public';
            }
        });

        // Validate metadata for all capabilities
        static::saving(function ($span) {
            foreach ($span->getCapabilities() as $capability) {
                $capability->validateMetadata();
            }
        });

        // Capture place state changes before save. Geocoding must run after the
        // save finishes: applying OSM data saves the same span, and doing that
        // during updating re-enters this hook while state is still dirty.
        static::updating(function ($span) {
            if ($span->type_id === 'place' && $span->isDirty('state')) {
                static::$pendingPlaceGeocodeTransitions[$span->id] = [
                    'old' => $span->getOriginal('state'),
                    'new' => $span->state,
                ];
            }
        });

        static::updated(function ($span) {
            if ($span->type_id !== 'place' || empty(static::$pendingPlaceGeocodeTransitions[$span->id])) {
                return;
            }

            $transition = static::$pendingPlaceGeocodeTransitions[$span->id];
            unset(static::$pendingPlaceGeocodeTransitions[$span->id]);

            $geocodingService = app(\App\Services\PlaceGeocodingWorkflowService::class);
            $geocodingService->processStateTransition(
                $span,
                (string) $transition['old'],
                (string) $transition['new']
            );
        });

        // Load type-specific capabilities
        static::created(function ($span) {
            $span->loadTypeCapabilities();
        });

        static::retrieved(function ($span) {
            $span->loadTypeCapabilities();
        });

        // Editing the description outside a Wikipedia import clears the source flag.
        // An import sets the flag on the model before save and marks this request so
        // a repeat import of an already-flagged span is not treated as a manual edit.
        static::saving(function (Span $span) {
            if ($span->syncingWikipediaDescription) {
                return;
            }

            if (! $span->isDirty('description')) {
                return;
            }

            $span->description_from_wikipedia = false;
        });

        // Validate required fields
        static::saving(function ($span) {
            // Check if this span type is marked as timeless in its metadata
            $spanType = $span->type;
            $isTimeless = $spanType && ($spanType->metadata['timeless'] ?? false);
            
            // Also check if this individual span is marked as timeless
            $isTimeless = $isTimeless || ($span->metadata['timeless'] ?? false);
            
            // Placeholder spans don't require start year
            $isPlaceholder = $span->state === 'placeholder';
            
            if (!$span->start_year && !$isPlaceholder && !$isTimeless) {
                throw new \InvalidArgumentException(sprintf(
                    'Start year is required for %s span "%s". Expected format: YYYY-MM-DD, YYYY-MM, or YYYY',
                    $span->type_id ?? 'unknown type',
                    $span->name ?? 'unnamed'
                ));
            }
        });

        // Generate slug if not set
        static::saving(function ($span) {
            if (!$span->slug && $span->name) {
                $baseSlug = Str::slug($span->name);
                
                // For sets, include the owner's name to ensure uniqueness
                if ($span->type_id === 'set' && $span->owner_id) {
                    $owner = User::find($span->owner_id);
                    if ($owner) {
                        $ownerSlug = Str::slug($owner->name ?? 'user');
                        $baseSlug = $ownerSlug . '-' . $baseSlug;
                    }
                }
                
                $slug = $baseSlug;
                $counter = 1;

                // Check for reserved route names and database uniqueness
                $reservedNames = static::getReservedRouteNames();

                while (
                    static::where('slug', $slug)->where('id', '!=', $span->id)->exists() ||
                    in_array(strtolower($slug), array_map('strtolower', $reservedNames))
                ) {
                    $slug = $baseSlug . '-' . ++$counter;
                }

                $span->slug = $slug;
            }
        });

        // Ensure required fields are set before saving
        static::saving(function ($span) {
            Log::info('Validating span data', [
                'name' => $span->name,
                'type' => $span->type,
                'start_year' => $span->start_year
            ]);

            // Cast date fields to ensure they're integers or null
            $span->start_year = $span->start_year ? (int)$span->start_year : null;
            $span->start_month = $span->start_month ? (int)$span->start_month : null;
            $span->start_day = $span->start_day ? (int)$span->start_day : null;
            $span->end_year = $span->end_year ? (int)$span->end_year : null;
            $span->end_month = $span->end_month ? (int)$span->end_month : null;
            $span->end_day = $span->end_day ? (int)$span->end_day : null;

            // Infer and set precision levels based on date values
            $span->start_precision = $span->inferPrecisionLevel(
                $span->start_year,
                $span->start_month,
                $span->start_day
            );

            $span->end_precision = $span->inferPrecisionLevel(
                $span->end_year,
                $span->end_month,
                $span->end_day
            );

            // Automatically update state based on date presence
            // Check if this span type is timeless
            $spanType = $span->type;
            $isTimeless = $spanType && ($spanType->metadata['timeless'] ?? false);
            // Also check if this individual span is marked as timeless
            $isTimeless = $isTimeless || ($span->metadata['timeless'] ?? false);

            // Only auto-update state for non-timeless spans
            if (!$isTimeless) {
                // Check if span has any dates
                $hasDates = !is_null($span->start_year) || !is_null($span->end_year);

                // Auto-update state based on dates
                if ($hasDates && $span->state === 'placeholder') {
                    // Has dates but was placeholder → become draft
                    $span->state = 'draft';
                    Log::debug('Auto-updated span state: placeholder → draft (dates added)', [
                        'span_id' => $span->id,
                        'span_name' => $span->name,
                    ]);
                } elseif (!$hasDates && $span->state === 'draft') {
                    // No dates but was draft → become placeholder
                    // Only downgrade draft, never touch complete
                    $span->state = 'placeholder';
                    Log::debug('Auto-updated span state: draft → placeholder (dates removed)', [
                        'span_id' => $span->id,
                        'span_name' => $span->name,
                    ]);
                }
                // Note: We never auto-downgrade 'complete' state
            }

            // Validate date consistency
            if (!$span->hasValidDateCombination('start')) {
                throw new \InvalidArgumentException(sprintf(
                    'Invalid start date combination for %s span "%s". Expected format: YYYY-MM-DD, YYYY-MM, or YYYY',
                    $span->type_id ?? 'unknown type',
                    $span->name ?? 'unnamed'
                ));
            }
            if (!$span->hasValidDateCombination('end')) {
                throw new \InvalidArgumentException(sprintf(
                    'Invalid end date combination for %s span "%s". Expected format: YYYY-MM-DD, YYYY-MM, or YYYY',
                    $span->type_id ?? 'unknown type',
                    $span->name ?? 'unnamed'
                ));
            }

            // Generate slug if not provided (handled in creating event)
            if (empty($span->slug)) {
                Log::debug('Slug will be generated in creating event', ['name' => $span->name]);
            }

            // Set metadata to empty array if not provided
            if (empty($span->metadata)) {
                $span->metadata = [];
            }

            // Validate required fields
            if (empty($span->name)) {
                Log::channel('spans')->error('Validation failed: Name field is required');
                throw new \InvalidArgumentException('Name is required');
            }
            if (empty($span->type_id)) {
                Log::channel('spans')->error('Validation failed: type_id field is required');
                throw new \InvalidArgumentException('type_id is required');
            }
            if (empty($span->owner_id)) {
                Log::error('Validation failed: Owner is required');
                throw new \InvalidArgumentException('Owner is required');
            }
            if (empty($span->updater_id)) {
                $span->updater_id = $span->owner_id;
                Log::debug('Set updater_id to match owner_id', ['value' => $span->updater_id]);
            }

            Log::info('Span validation passed');
        });

        // Log creation
        static::created(function ($span) {
            Log::info('Span created successfully', [
                'id' => $span->id,
                'type' => $span->type,
                'name' => $span->name,
                'start_year' => $span->start_year,
                'start_month' => $span->start_month,
                'start_day' => $span->start_day,
                'end_year' => $span->end_year,
                'end_month' => $span->end_month,
                'end_day' => $span->end_day,
                'owner' => $span->owner_id
            ]);
        });

        // Log updates
        static::updated(function ($span) {
            Log::info('Span updated', [
                'id' => $span->id,
                'type' => $span->type,
                'name' => $span->name,
                'updated_by' => $span->updater_id,
                'changes' => $span->getDirty()
            ]);
        });

        // Log deletion
        static::deleted(function ($span) {
            Log::warning('Span deleted', [
                'id' => $span->id,
                'type' => $span->type,
                'name' => $span->name
            ]);
        });

        // Clear timeline caches when spans are updated or deleted
        static::saved(function ($span) {
            // Check if access level or permissions have changed
            $accessLevelChanged = $span->wasChanged('access_level');
            $permissionsChanged = $span->wasChanged('permission_mode');
            
            if ($accessLevelChanged || $permissionsChanged) {
                // Use comprehensive cache clearing for access control changes
                $span->clearAllTimelineCaches();
            } else {
                // Use basic cache clearing for other changes
                $span->clearTimelineCaches();
            }
            
            $span->clearSetCaches($span);
        });

        // Clear caches before deletion so we can still access relationships
        static::deleting(function ($span) {
            $spanId = $span->id;
            
            // Get all spans that have connections to/from this span BEFORE deletion
            // This ensures we can access the connections before they're cascade-deleted
            $connectedSpanIds = collect();
            
            // Spans that this span connects to (as parent/subject)
            $connectionsAsParent = \App\Models\Connection::where('parent_id', $spanId)
                ->pluck('child_id')
                ->filter();
            $connectedSpanIds = $connectedSpanIds->merge($connectionsAsParent);
            
            // Spans that connect to this span (as child/object)
            $connectionsAsChild = \App\Models\Connection::where('child_id', $spanId)
                ->pluck('parent_id')
                ->filter();
            $connectedSpanIds = $connectedSpanIds->merge($connectionsAsChild);
            
            // Clear connection caches for all spans connected to this deleted span
            // This ensures deleted spans don't appear in connection lists
            $connectedSpanIds->unique()->each(function ($connectedSpanId) {
                if ($connectedSpanId) {
                    Cache::forget("connection_types_{$connectedSpanId}");
                    ViewerCache::forget("connections_all_v3_{$connectedSpanId}");
                    ViewerCache::forget("connections_all_v4_{$connectedSpanId}");
                    ViewerCache::forget("connections_all_v5_{$connectedSpanId}");
                    ViewerCache::forget("connections_all_v9_{$connectedSpanId}");
                    ViewerCache::forget("connections_all_{$connectedSpanId}");
                }
            });
        });
        
        static::deleted(function ($span) {
            $span->clearTimelineCaches();
            $span->clearSetCaches($span);
        });

        static::creating(function ($span) {
            if (empty($span->slug)) {
                $baseSlug = Str::slug($span->name);
                
                // For sets, include the owner's name to ensure uniqueness
                if ($span->type_id === 'set' && $span->owner_id) {
                    $owner = User::find($span->owner_id);
                    if ($owner) {
                        $ownerSlug = Str::slug($owner->name ?? 'user');
                        $baseSlug = $ownerSlug . '-' . $baseSlug;
                    }
                }
                
                $slug = $baseSlug;
                $counter = 1;

                // Check for reserved route names and database uniqueness
                $reservedNames = static::getReservedRouteNames();

                while (
                    static::where('slug', $slug)->exists() ||
                    in_array(strtolower($slug), array_map('strtolower', $reservedNames))
                ) {
                    $slug = $baseSlug . '-' . ++$counter;
                }

                $span->slug = $slug;
            }
        });

        static::updating(function (Span $span) {
            ConnectionType::assertSpanStillMatchesConnections($span);
            if ($span->isDirty('metadata') || $span->isDirty('type_id')) {
                Cache::forget('connection_types_' . $span->id);
            }
        });

        static::updating(function ($span) {
            if ($span->isDirty('name')) {
                $oldName = $span->getOriginal('name');
                $oldSlug = Str::slug($oldName);
                // Only update slug if it was empty or matched the old name's slug
                if (empty($span->slug) || $span->slug === $oldSlug) {
                    $baseSlug = Str::slug($span->name);
                    
                    // For sets, include the owner's name to ensure uniqueness
                    if ($span->type_id === 'set' && $span->owner_id) {
                        $owner = User::find($span->owner_id);
                        if ($owner) {
                            $ownerSlug = Str::slug($owner->name ?? 'user');
                            $baseSlug = $ownerSlug . '-' . $baseSlug;
                        }
                    }
                    
                    $slug = $baseSlug;
                    $counter = 1;
                    
                    // Check for reserved route names and database uniqueness
                    $reservedNames = static::getReservedRouteNames();
                    
                    while (
                        static::where('slug', $slug)->where('id', '!=', $span->id)->exists() ||
                        in_array(strtolower($slug), array_map('strtolower', $reservedNames))
                    ) {
                        $slug = $baseSlug . '-' . $counter++;
                    }
                    $span->slug = $slug;
                }
            }
        });

        static::saved(function ($span) {
            // If this is a person span and dates have changed, update family connections
            if ($span->type_id === 'person' && 
                ($span->isDirty(['start_year', 'start_month', 'start_day', 'end_year', 'end_month', 'end_day']))) {
                
                // Get all family connections where this span is either parent or child
                $connections = Connection::where('type_id', 'family')
                    ->where(function ($query) use ($span) {
                        $query->where('parent_id', $span->id)
                            ->orWhere('child_id', $span->id);
                    })
                    ->get();

                // Re-save each connection to trigger the date sync
                foreach ($connections as $connection) {
                    $connection->touch(); // This will trigger the saving event
                }
            }
        });
    }

    /**
     * Base62 alphabet for short_id (0-9, A-Z, a-z).
     */
    private const SHORT_ID_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const SHORT_ID_LENGTH = 8;

    /**
     * Generate a globally unique 8-character base62 short_id for use in URLs.
     */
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

        throw new \RuntimeException('Could not generate unique short_id after ' . $maxAttempts . ' attempts');
    }

    /**
     * Get the route key for the model.
     * Use slug if available, otherwise fall back to UUID
     */
    public function getRouteKey()
    {
        return $this->slug ?? $this->id;
    }

    /**
     * Resolve the model for route model binding.
     * Supports both UUID and slug resolution.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        // If no field is specified, try to resolve by both UUID and slug
        if ($field === null) {
            // First check if the value looks like a UUID
            if (Str::isUuid($value)) {
                $span = static::where('id', $value)->first();
                if ($span) {
                    return $span;
                }
            }
            
            // If not a UUID or not found by UUID, try to find by slug
            $span = static::where('slug', $value)->first();
            if ($span) {
                return $span;
            }
            
            // Log when we can't find a span
            \Log::warning('Route binding failed for span value', [
                'value' => $value,
                'is_uuid' => Str::isUuid($value)
            ]);
            
            return null;
        }
        
        // If a specific field is provided, use the default behavior
        return parent::resolveRouteBinding($value, $field);
    }

    /**
     * Request-level cache for find-by-id to avoid N+1 when the same span is loaded repeatedly (e.g. creator in interactive cards).
     */
    protected static array $findByIdRequestCache = [];

    /**
     * Find a span by id, with a per-request cache so repeated lookups for the same id only hit the DB once.
     * Creator metadata is sometimes a person's name rather than an id. Anything that is not a UUID
     * is ignored, so a name is not sent to Postgres as a uuid and the page can still render.
     */
    public static function findCached(mixed $id): ?static
    {
        if (!is_string($id) || !Str::isUuid($id)) {
            return null;
        }
        if (!array_key_exists($id, static::$findByIdRequestCache)) {
            static::$findByIdRequestCache[$id] = static::find($id);
        }
        return static::$findByIdRequestCache[$id];
    }

    /**
     * Load capabilities specific to this span's type
     */
    protected function loadTypeCapabilities()
    {
        // Only load capabilities if we have a type
        if (!$this->type_id) {
            return;
        }

        // No need for dynamic loading since traits are now statically declared
        // Each span type will use the capabilities it needs through the traits
    }

    /**
     * Dynamically add a trait to this instance
     */
    protected function addTrait(string $traitClass)
    {
        // Remove this method as we're not using dynamic trait loading
    }

    /**
     * Infer the precision level based on provided date components
     */
    public function inferPrecisionLevel(?int $year, ?int $month, ?int $day): string
    {
        if ($day !== null && $month !== null && $year !== null) {
            return 'day';
        }
        if ($month !== null && $year !== null) {
            return 'month';
        }
        return 'year';
    }

    /**
     * Validate that the date combination is valid
     * - If day is present, month must be present
     * - If month is present, year must be present
     * - Values must be within valid ranges
     */
    protected function hasValidDateCombination(string $prefix): bool
    {
        $year = $this->{$prefix . '_year'};
        $month = $this->{$prefix . '_month'};
        $day = $this->{$prefix . '_day'};

        // Allow null dates for placeholder state, end dates, or timeless span types
        if ($year === null) {
            $spanType = $this->type;
            $isTimeless = $spanType && ($spanType->metadata['timeless'] ?? false);
            
            // Also check if this individual span is marked as timeless
            $isTimeless = $isTimeless || ($this->metadata['timeless'] ?? false);
            
            return $this->state === 'placeholder' || 
                   $prefix === 'end' || 
                   $isTimeless;
        }

        // Allow astronomical year numbering and deep time values.
        if (!is_int($year)) {
            return false;
        }

        // If we have a day, we must have a month
        if ($day !== null && $month === null) {
            return false;
        }

        // If we have a month, validate its range
        if ($month !== null) {
            if ($month < 1 || $month > 12) {
                return false;
            }
        }

        // If we have a day, validate its range
        if ($day !== null) {
            if ($day < 1 || $day > 31) {
                return false;
            }
            // More precise day validation based on month
            if ($month !== null) {
                return checkdate($month, $day, $year);
            }
        }

        return true;
    }

    /**
     * Get the maximum possible precision based on available date components
     */
    public function getMaxPrecision(string $prefix = 'start'): string
    {
        return $this->inferPrecisionLevel(
            $this->{$prefix . '_year'},
            $this->{$prefix . '_month'},
            $this->{$prefix . '_day'}
        );
    }

    /**
     * Check if this place span needs geocoding
     */
    public function needsGeocoding(): bool
    {
        return $this->type_id === 'place' && 
               (!$this->getCoordinates() || !$this->getOsmData());
    }

    /**
     * Check if this place span is a placeholder
     */
    public function isPlaceholder(): bool
    {
        return $this->state === 'placeholder';
    }

    /**
     * Scope query to places that need geocoding
     */
    public function scopeNeedsGeocoding($query)
    {
        return $query->where('type_id', 'place')
                     ->where(function ($q) {
                         $q->whereRaw("metadata->>'coordinates' IS NULL")
                           ->orWhereRaw("metadata->>'osm_data' IS NULL");
                     });
    }

    /**
     * Scope query to placeholder places
     */
    public function scopePlaceholders($query)
    {
        return $query->where('type_id', 'place')
                     ->where('state', 'placeholder');
    }

    /**
     * Static method to get places that need geocoding
     */
    public static function needsGeocodingStatic()
    {
        return static::where('type_id', 'place')
                     ->where(function ($query) {
                         $query->whereRaw("metadata->>'coordinates' IS NULL")
                               ->orWhereRaw("metadata->>'osm_data' IS NULL");
                     });
    }

    /**
     * Static method to get placeholder places
     */
    public static function placeholdersStatic()
    {
        return static::where('type_id', 'place')
                     ->where('state', 'placeholder');
    }

    /**
     * Get a specific metadata value with dot notation support
     *
     * @param string $key Dot notation key (e.g., 'person.birth.place')
     * @param mixed $default Default value if key doesn't exist
     * @return mixed
     */
    public function getMeta(string $key, mixed $default = null): mixed
    {
        return data_get($this->metadata, $key, $default);
    }

    /**
     * Set a specific metadata value with dot notation support
     *
     * @param string $key Dot notation key
     * @param mixed $value Value to set
     * @return self
     */
    public function setMeta(string $key, mixed $value): self
    {
        $metadata = $this->metadata ?? [];
        data_set($metadata, $key, $value);
        $this->metadata = $metadata;

        return $this;
    }

    /**
     * Track if we're currently resolving a time-aware name to prevent infinite recursion
     */
    protected static $resolvingTimeAwareName = [];
    
    /**
     * Get the span's display title
     * This might be different from the name based on type-specific rules
     * Now includes time-aware name resolution from has_name connections
     *
     * @param \Carbon\Carbon|null $asOfDate Optional date to get the name as of (defaults to current viewing context)
     * @return string
     */
    public function getDisplayTitle(?\Carbon\Carbon $asOfDate = null): string
    {
        return $this->getTimeAwareName($asOfDate);
    }

    /**
     * Get display title with date range appended when the span has start/end dates.
     * e.g. "Winston Churchill (1874–1965)" or "Battle of Britain (Jul 1940 – Oct 1940)"
     */
    public function getDisplayTitleWithDates(): string
    {
        $name = $this->getDisplayTitle();
        $range = $this->getDisplayDateRange();

        return $range ? $name.' ('.$range.')' : $name;
    }

    /**
     * Human-readable date range for chrome such as the span status bar.
     * e.g. "3 January, 1978 – now" or "1874 – 1965"
     */
    public function getDisplayDateRange(): ?string
    {
        $start = $this->formatDayMonthYearDate($this->start_year, $this->start_month, $this->start_day);
        $end = $this->formatDayMonthYearDate($this->end_year, $this->end_month, $this->end_day);

        if (! $start && ! $end) {
            return null;
        }

        if ($start && $end && $this->hasIdenticalStartAndEndDates()) {
            return $start;
        }

        return trim(($start ?? '…').' – '.($end ?? 'now'));
    }

    /**
     * Format a date as day month, year when the day is known.
     * e.g. "3 January, 1978", "January 1978", or "1978"
     */
    public function formatDayMonthYearDate($year, $month = null, $day = null): ?string
    {
        if (! $year) {
            return null;
        }

        if ($day && $month) {
            return date('j F, Y', mktime(0, 0, 0, (int) $month, (int) $day, (int) $year));
        }

        if ($month) {
            return date('F Y', mktime(0, 0, 0, (int) $month, 1, (int) $year));
        }

        return (string) $year;
    }
    
    /**
     * Get the raw database name without time-aware resolution
     * Useful when you need the actual stored name value
     *
     * @return string
     */
    public function getRawName(): string
    {
        return $this->attributes['name'] ?? '';
    }

    /**
     * Get the time-aware name for this span
     * Checks for has_name connections active at the specified date
     * Falls back to the default spans.name if no active has_name connection exists
     *
     * @param \Carbon\Carbon|null $asOfDate Date to check for active names (defaults to current viewing context)
     * @return string
     */
    public function getTimeAwareName(?\Carbon\Carbon $asOfDate = null): string
    {
        // Get the viewing date (respects time-travel mode)
        $viewingDate = $asOfDate ?? \App\Helpers\DateHelper::getCurrentDate();
        
        // Query for has_name connections where this span is the parent (subject)
        $nameConnections = $this->connectionsAsSubject()
            ->where('type_id', 'has_name')
            ->with(['connectionSpan', 'child']) // Load the connection span (for dates) and the name span
            ->get();
        
        if ($nameConnections->isEmpty()) {
            return $this->attributes['name'] ?? ''; // No name connections, use default
        }
        
        // Filter to only connections active at the viewing date
        $activeNames = $nameConnections->filter(function($connection) use ($viewingDate) {
            return $this->isConnectionActiveAtDate($connection, $viewingDate);
        });
        
        if ($activeNames->isEmpty()) {
            return $this->attributes['name'] ?? ''; // No active names at this date, use default
        }
        
        // If multiple names are active, use priority: regnal_name > legal_name > others
        // Then sort by most recently started
        $priorityOrder = ['regnal_name', 'legal_name', 'stage_name', 'married_name', 'birth_name', 'other'];
        
        $sortedNames = $activeNames->sort(function($a, $b) use ($priorityOrder) {
            $aSubtype = $a->child->getMeta('subtype') ?? 'other';
            $bSubtype = $b->child->getMeta('subtype') ?? 'other';
            
            $aPriority = array_search($aSubtype, $priorityOrder);
            $bPriority = array_search($bSubtype, $priorityOrder);
            
            // If priorities are different, use priority
            if ($aPriority !== $bPriority) {
                return $aPriority <=> $bPriority;
            }
            
            // Otherwise, use most recently started connection
            $aStart = $this->getConnectionSortDate($a);
            $bStart = $this->getConnectionSortDate($b);
            
            return $bStart <=> $aStart; // Most recent first
        });
        
        $selectedConnection = $sortedNames->first();
        
        return $selectedConnection->child->attributes['name'] ?? $this->attributes['name'] ?? '';
    }
    
    /**
     * Check if a connection is active at a specific date
     * Uses the same logic as SpanController::isConnectionOngoingAtDate
     *
     * @param Connection $connection
     * @param \Carbon\Carbon $targetDate
     * @return bool
     */
    public function isConnectionActiveOn(Connection $connection, \Carbon\Carbon $targetDate): bool
    {
        return $this->isConnectionActiveAtDate($connection, $targetDate);
    }

    private function isConnectionActiveAtDate(Connection $connection, \Carbon\Carbon $targetDate): bool
    {
        $connectionSpan = $connection->connectionSpan;
        
        if (!$connectionSpan) {
            // For timeless connections without a connection span, consider them always active
            return true;
        }

        // Check if the connection has start/end dates
        $hasStartDate = $connectionSpan->start_year || $connectionSpan->start_month || $connectionSpan->start_day;
        $hasEndDate = $connectionSpan->end_year || $connectionSpan->end_month || $connectionSpan->end_day;

        $echolocationActive = $connection->echolocationActiveAt($targetDate);
        if ($echolocationActive !== null) {
            return $echolocationActive;
        }

        if (!$hasStartDate && !$hasEndDate) {
            // No temporal data - connection is always active
            return true;
        }

        // Get the expanded date ranges based on precision
        $startRange = $connectionSpan->getStartDateRange();
        $endRange = $connectionSpan->getEndDateRange();

        // Check if the target date falls within the connection's date range
        if ($startRange[0] && $targetDate < $startRange[0]) {
            return false; // Connection hasn't started yet
        }

        if ($endRange[1] && $targetDate > $endRange[1]) {
            return false; // Connection has already ended
        }

        return true; // Connection is active at this date
    }
    
    /**
     * Get a sortable date value from a connection's start date
     *
     * @param Connection $connection
     * @return int
     */
    private function getConnectionSortDate(Connection $connection): int
    {
        $connectionSpan = $connection->connectionSpan;
        
        if (!$connectionSpan || !$connectionSpan->start_year) {
            return 0; // No start date
        }
        
        $year = $connectionSpan->start_year;
        $month = $connectionSpan->start_month ?? 1;
        $day = $connectionSpan->start_day ?? 1;
        
        return (int) sprintf('%04d%02d%02d', $year, $month, $day);
    }

    /**
     * Save attributes while recording whether the description text is a Wikipedia extract.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateWithWikipediaDescription(array $attributes, bool $fromWikipedia): bool
    {
        $description = array_key_exists('description', $attributes)
            ? $attributes['description']
            : $this->description;
        $hasDescription = is_string($description) && trim($description) !== '';

        $this->syncingWikipediaDescription = true;
        $attributes['description_from_wikipedia'] = $fromWikipedia && $hasDescription;

        try {
            return $this->update($attributes);
        } finally {
            $this->syncingWikipediaDescription = false;
        }
    }

    /**
     * Wikipedia page to credit when the current description is a Wikipedia extract.
     */
    public function wikipediaDescriptionUrl(): ?string
    {
        $fallback = null;
        $preferred = null;

        foreach ($this->sources ?? [] as $source) {
            $url = null;
            $addedBy = null;

            if (is_string($source)) {
                $url = $source;
            } elseif (is_array($source)) {
                $url = $source['url'] ?? null;
                $addedBy = $source['added_by'] ?? null;
            }

            if (! is_string($url) || ! str_contains($url, 'wikipedia.org')) {
                continue;
            }

            if ($addedBy === 'wikipedia_connection_extract') {
                return $url;
            }

            if ($preferred === null && in_array($addedBy, ['wikidata_fetch', 'wikipedia_bulk_import'], true)) {
                $preferred = $url;
            }

            $fallback ??= $url;
        }

        return $preferred ?? $fallback;
    }

    /**
     * Get a brief description of the span
     * This is used in listings and previews
     *
     * @return string
     */
    public function getBriefDescription(): string
    {
        // TODO: Implement type-specific descriptions
        return $this->getMeta('description', '');
    }

    /**
     * Get a formatted date range for the span
     * Returns a human-readable string like "Jan 15, 2020 - Mar 3, 2021"
     *
     * @return string
     */
    public function getFormattedDateRange(): string
    {
        $startDate = $this->getStartDate();
        $endDate = $this->getEndDate();

        if (!$startDate && !$endDate) {
            return 'Date unknown';
        }

        if ($startDate && !$endDate) {
            return $startDate;
        }

        if (!$startDate && $endDate) {
            return 'Until ' . $endDate;
        }

        // If start and end are the same day
        if ($startDate === $endDate) {
            return $startDate;
        }

        return $startDate . ' - ' . $endDate;
    }

    /**
     * Get the formatted start date
     *
     * @return string|null
     */
    private function getStartDate(): ?string
    {
        if (!$this->start_year) {
            return null;
        }

        if ($this->start_month && $this->start_day) {
            return \Carbon\Carbon::createFromDate($this->start_year, $this->start_month, $this->start_day)->format('M d, Y');
        } elseif ($this->start_month) {
            return \Carbon\Carbon::createFromDate($this->start_year, $this->start_month, 1)->format('M Y');
        }

        return (string) $this->start_year;
    }

    /**
     * Get the formatted end date
     *
     * @return string|null
     */
    private function getEndDate(): ?string
    {
        if (!$this->end_year) {
            return null;
        }

        if ($this->end_month && $this->end_day) {
            return \Carbon\Carbon::createFromDate($this->end_year, $this->end_month, $this->end_day)->format('M d, Y');
        } elseif ($this->end_month) {
            return \Carbon\Carbon::createFromDate($this->end_year, $this->end_month, 1)->format('M Y');
        }

        return (string) $this->end_year;
    }

    /**
     * Get the subtype of the span
     * This is a semantic accessor for the subtype metadata field
     * For connection spans, returns the connection type
     *
     * @return string|null
     */
    public function getSubtypeAttribute(): ?string
    {
        // For connection spans, get the connection type from the related connection
        if ($this->type_id === 'connection') {
            $connection = \App\Models\Connection::where('connection_span_id', $this->id)->first();
            return $connection ? $connection->type_id : null;
        }
        
        // For other spans, get the subtype from metadata
        return $this->getMeta('subtype');
    }

    /**
     * A place above country, such as the Moon. These are not Earth OSM places.
     */
    public function isCelestialBody(): bool
    {
        return $this->type_id === 'place' && $this->subtype === 'celestial_body';
    }

    /**
     * Get the MusicBrainz ID for this span
     */
    public function getMusicBrainzIdAttribute(): ?string
    {
        return $this->getMeta('musicbrainz_id');
    }

    /**
     * Get the ISRC for tracks
     */
    public function getIsrcAttribute(): ?string
    {
        return $this->getMeta('isrc');
    }

    /**
     * Get the track length in milliseconds
     */
    public function getTrackLengthAttribute(): ?int
    {
        return $this->getMeta('length');
    }

    /**
     * Get the artist credits for tracks
     */
    public function getArtistCreditsAttribute(): ?string
    {
        return $this->getMeta('artist_credits');
    }

    /**
     * Get the MusicBrainz URL for this span
     */
    public function getMusicBrainzUrlAttribute(): ?string
    {
        $mbid = $this->music_brainz_id;
        if (!$mbid) {
            return null;
        }

        // Determine the type of entity and construct the appropriate URL
        if ($this->type_id === 'thing' && $this->subtype === 'album') {
            return "https://musicbrainz.org/release-group/{$mbid}";
        } elseif ($this->type_id === 'thing' && $this->subtype === 'track') {
            return "https://musicbrainz.org/recording/{$mbid}";
        } elseif ($this->type_id === 'band' || $this->type_id === 'person') {
            return "https://musicbrainz.org/artist/{$mbid}";
        }

        return null;
    }

    /**
     * Stored front-cover URL for this album (no HTTP).
     */
    public function storedCoverArtUrl(string $size = 'small'): ?string
    {
        if ($this->type_id !== 'thing' || $this->subtype !== 'album') {
            return null;
        }

        $key = match ($size) {
            'large', '1200' => 'cover_art.large',
            'medium', '500' => 'cover_art.medium',
            default => 'cover_art.small',
        };

        $url = $this->getMeta($key);
        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * True when this album has a MusicBrainz ID but no stored cover yet.
     */
    public function needsCoverArtFetch(): bool
    {
        if ($this->type_id !== 'thing' || $this->subtype !== 'album' || !$this->music_brainz_id) {
            return false;
        }

        if ($this->getMeta('cover_art.missing') === true) {
            return false;
        }

        return $this->storedCoverArtUrl('small') === null;
    }

    /**
     * Get the front cover art URL for this album
     */
    public function getCoverArtUrlAttribute(): ?string
    {
        return $this->storedCoverArtUrl('medium');
    }

    /**
     * Get the large front cover art URL for this album
     */
    public function getCoverArtLargeUrlAttribute(): ?string
    {
        return $this->storedCoverArtUrl('large');
    }

    /**
     * Get the small front cover art URL for this album
     */
    public function getCoverArtSmallUrlAttribute(): ?string
    {
        return $this->storedCoverArtUrl('small');
    }

    /**
     * Check if this album has stored cover art
     */
    public function getHasCoverArtAttribute(): bool
    {
        return $this->storedCoverArtUrl('small') !== null;
    }

    /**
     * Clear the cover art cache for this album
     */
    public function clearCoverArtCache(): void
    {
        if ($this->type_id !== 'thing' || $this->subtype !== 'album' || !$this->music_brainz_id) {
            return;
        }

        $coverArtService = \App\Services\MusicBrainzCoverArtService::getInstance();
        $coverArtService->clearCache($this->music_brainz_id);
    }

    /**
     * Get the album that contains this track
     */
    public function getContainingAlbum(): ?Span
    {
        // Only tracks can have containing albums
        if ($this->type_id !== 'thing' || ($this->metadata['subtype'] ?? null) !== 'track') {
            return null;
        }

        $cacheKey = "containing_album_{$this->id}";
        return \Cache::remember($cacheKey, 604800, function () {
            return $this->connectionsAsObject()
                ->whereHas('type', function ($query) {
                    $query->where('type', 'contains');
                })
                ->whereHas('parent', function ($query) {
                    $query->where('type_id', 'thing')
                          ->whereJsonContains('metadata->subtype', 'album');
                })
                ->with(['parent:id,name,type_id,description,start_year,end_year,owner_id,access_level,metadata'])
                ->first()
                ?->parent;
        });
    }

    /**
     * Get the formatted start date
     */
    public function getFormattedStartDateAttribute(): ?string
    {
        if (!$this->start_year) {
            return null;
        }

        $date = $this->start_year;
        if ($this->start_month) {
            $date .= '-' . str_pad($this->start_month, 2, '0', STR_PAD_LEFT);
            if ($this->start_day) {
                $date .= '-' . str_pad($this->start_day, 2, '0', STR_PAD_LEFT);
            }
        }
        return $date;
    }

    /**
     * Get the formatted end date
     */
    public function getFormattedEndDateAttribute(): ?string
    {
        if (!$this->end_year) {
            return null;
        }

        $date = $this->end_year;
        if ($this->end_month) {
            $date .= '-' . str_pad($this->end_month, 2, '0', STR_PAD_LEFT);
            if ($this->end_day) {
                $date .= '-' . str_pad($this->end_day, 2, '0', STR_PAD_LEFT);
            }
        }
        return $date;
    }

    /**
     * Format a date for human-readable display (like YAML editor)
     */
    public function formatDateForDisplay($year, $month = null, $day = null): string
    {
        if (!$year) {
            return '';
        }

        if ($day && $month) {
            return date('F j, Y', mktime(0, 0, 0, $month, $day, $year));
        } elseif ($month) {
            return date('F Y', mktime(0, 0, 0, $month, 1, $year));
        } else {
            return (string) $year;
        }
    }

    /**
     * Get the human-readable start date
     */
    public function getHumanReadableStartDateAttribute(): ?string
    {
        if (!$this->start_year) {
            return null;
        }
        return $this->formatDateForDisplay($this->start_year, $this->start_month, $this->start_day);
    }

    /**
     * Get the human-readable end date
     */
    public function getHumanReadableEndDateAttribute(): ?string
    {
        if (!$this->end_year) {
            return null;
        }
        return $this->formatDateForDisplay($this->end_year, $this->end_month, $this->end_day);
    }

    /**
     * True when start and end use the same year, month, and day fields (null month/day treated as 0 for comparison).
     */
    public function hasIdenticalStartAndEndDates(): bool
    {
        if (!$this->start_year || !$this->end_year) {
            return false;
        }

        return (int) $this->start_year === (int) $this->end_year
            && (int) ($this->start_month ?? 0) === (int) ($this->end_month ?? 0)
            && (int) ($this->start_day ?? 0) === (int) ($this->end_day ?? 0);
    }

    /**
     * Single-line range using formatted_start/end (e.g. 1990-06 or 1990-06-01), or "from"/"until" when one side is missing.
     * When start and end match at the same precision, returns one value only.
     */
    public function getFormattedDateRangeAttribute(): ?string
    {
        $hasStart = (bool) $this->start_year;
        $hasEnd = (bool) $this->end_year;

        if (!$hasStart && !$hasEnd) {
            return null;
        }

        if ($hasStart && $hasEnd) {
            if ($this->hasIdenticalStartAndEndDates()) {
                return (string) ($this->formatted_start_date ?? $this->start_year);
            }

            return ($this->formatted_start_date ?? $this->start_year).' – '.($this->formatted_end_date ?? $this->end_year);
        }

        if ($hasStart) {
            return 'from '.($this->formatted_start_date ?? $this->start_year);
        }

        return 'until '.($this->formatted_end_date ?? $this->end_year);
    }

    /**
     * Year-only range for compact cards (e.g. 1999 or 1999 – 2001).
     * Open ranges keep "from" / "until" so an ongoing span is not shown as a single finished year.
     */
    public function getFormattedYearRangeAttribute(): ?string
    {
        $hasStart = (bool) $this->start_year;
        $hasEnd = (bool) $this->end_year;

        if (! $hasStart && ! $hasEnd) {
            return null;
        }

        if ($hasStart && $hasEnd) {
            if ((int) $this->start_year === (int) $this->end_year) {
                return (string) $this->start_year;
            }

            return $this->start_year.' – '.$this->end_year;
        }

        if ($hasStart) {
            return 'from '.$this->start_year;
        }

        return 'until '.$this->end_year;
    }

    /**
     * Get the start date link for date exploration
     */
    public function getStartDateLinkAttribute(): ?string
    {
        if (!$this->start_year) {
            return null;
        }

        if ($this->start_month && $this->start_day) {
            // Full date: YYYY-MM-DD
            return sprintf('%04d-%02d-%02d', $this->start_year, $this->start_month, $this->start_day);
        } elseif ($this->start_month) {
            // Month and year: YYYY-MM
            return sprintf('%04d-%02d', $this->start_year, $this->start_month);
        } else {
            // Year only: YYYY
            return (string)$this->start_year;
        }
    }

    /**
     * Get the end date link for date exploration
     */
    public function getEndDateLinkAttribute(): ?string
    {
        if (!$this->end_year) {
            return null;
        }

        if ($this->end_month && $this->end_day) {
            // Full date: YYYY-MM-DD
            return sprintf('%04d-%02d-%02d', $this->end_year, $this->end_month, $this->end_day);
        } elseif ($this->end_month) {
            // Month and year: YYYY-MM
            return sprintf('%04d-%02d', $this->end_year, $this->end_month);
        } else {
            // Year only: YYYY
            return (string)$this->end_year;
        }
    }

    /**
     * Get the start year display
     */
    public function getStartYearDisplayAttribute(): ?string
    {
        return $this->start_year ? (string)$this->start_year : null;
    }

    /**
     * Get the start month display
     */
    public function getStartMonthDisplayAttribute(): ?string
    {
        return $this->start_month ? date('F', mktime(0, 0, 0, $this->start_month, 1)) : null;
    }

    /**
     * Get the start day display
     */
    public function getStartDayDisplayAttribute(): ?string
    {
        return $this->start_day ? (string)$this->start_day : null;
    }

    /**
     * Check if the span is ongoing (no end date)
     */
    public function getIsOngoingAttribute(): bool
    {
        return $this->end_year === null;
    }

    /**
     * Get all users associated with this span
     *
     * @return BelongsToMany<User>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_spans')
            ->withPivot('access_level')
            ->withTimestamps();
    }

    /**
     * Get the user who owns this span
     *
     * @return BelongsTo<User>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Get the user who last updated this span
     *
     * @return BelongsTo<User>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updater_id');
    }

    /**
     * Get the type of this span
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(SpanType::class, 'type_id', 'type_id');
    }

    /**
     * Get all permissions for this span
     */
    public function spanPermissions(): HasMany
    {
        return $this->hasMany(SpanPermission::class);
    }

    /**
     * Get the connections where this span is the subject (parent)
     */
    public function connectionsAsSubject(): HasMany
    {
        return $this->hasMany(Connection::class, 'parent_id');
    }

    /**
     * Get the connections where this span is the object (child)
     */
    public function connectionsAsObject(): HasMany
    {
        return $this->hasMany(Connection::class, 'child_id');
    }

    /**
     * Get all connections for this span (either as subject or object)
     */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class, 'parent_id')
            ->orWhere('child_id', $this->id);
    }

    /**
     * Get connections where this span is the subject (parent) - with access control
     */
    public function connectionsAsSubjectWithAccess(?User $user = null): HasMany
    {
        $user = $user ?? auth()->user();
        
        $query = $this->hasMany(Connection::class, 'parent_id');
        
        if (!$user) {
            // Guest users can only see connections to public spans
            return $query->whereHas('child', function ($q) {
                $q->where('access_level', 'public');
            });
        }
        
        // Admins can see all connections
        if ($user->is_admin) {
            return $query;
        }
        
        // Regular users can see connections to spans they have permission to view
        return $query->whereHas('child', function ($q) use ($user) {
            $q->where(function ($subQ) use ($user) {
                $subQ->where('access_level', 'public')
                    ->orWhere('owner_id', $user->id)
                    ->orWhere(function ($sharedQuery) use ($user) {
                        $sharedQuery->grantedToViewer($user);
                    });
            });
        });
    }

    /**
     * Get connections where this span is the object (child) - with access control
     */
    public function connectionsAsObjectWithAccess(?User $user = null): HasMany
    {
        $user = $user ?? auth()->user();
        
        $query = $this->hasMany(Connection::class, 'child_id');
        
        if (!$user) {
            // Guest users can only see connections from public spans
            return $query->whereHas('parent', function ($q) {
                $q->where('access_level', 'public');
            });
        }
        
        // Admins can see all connections
        if ($user->is_admin) {
            return $query;
        }
        
        // Regular users can see connections from spans they have permission to view
        return $query->whereHas('parent', function ($q) use ($user) {
            $q->where(function ($subQ) use ($user) {
                $subQ->where('access_level', 'public')
                    ->orWhere('owner_id', $user->id)
                    ->orWhere(function ($sharedQuery) use ($user) {
                        $sharedQuery->grantedToViewer($user);
                    });
            });
        });
    }

    /**
     * Get the cached metrics for this span
     */
    public function metrics(): HasOne
    {
        return $this->hasOne(SpanMetric::class);
    }

    /**
     * Get the cached metrics for this span, or calculate them if not cached
     */
    public function getMetrics(): ?SpanMetric
    {
        $metrics = $this->metrics()->fresh()->first();
        
        if (!$metrics || $metrics->isStale()) {
            // Dispatch job to calculate metrics in background
            \App\Jobs\CalculateSpanMetrics::dispatch($this->id);
            
            // Return stale metrics if available, otherwise null
            return $metrics;
        }
        
        return $metrics;
    }

    /**
     * Get friend connections for this span
     */
    public function friends()
    {
        return $this->belongsToMany(Span::class, 'connections', 'parent_id', 'child_id')
            ->select('spans.*', 'connections.parent_id as pivot_parent_id', 'connections.child_id as pivot_child_id')
            ->where('connections.type_id', 'friend')
            ->union(
                $this->belongsToMany(Span::class, 'connections', 'child_id', 'parent_id')
                    ->select('spans.*', 'connections.parent_id as pivot_parent_id', 'connections.child_id as pivot_child_id')
                    ->where('connections.type_id', 'friend')
            );
    }

    /**
     * Get connection counts by access level for this span
     * 
     * @return array Array with 'public', 'shared', 'private' counts
     */
    public function getConnectionCountsByAccessLevel(): array
    {
        // Get all connections where this span is involved (as subject or object)
        $subjectConnections = \App\Models\Connection::where('parent_id', $this->id)->get();
        $objectConnections = \App\Models\Connection::where('child_id', $this->id)->get();
        $allConnections = $subjectConnections->merge($objectConnections);
        
        $counts = [
            'public' => 0,
            'shared' => 0,
            'private' => 0
        ];
        
        foreach ($allConnections as $connection) {
            if ($connection->connectionSpan) {
                $accessLevel = $connection->connectionSpan->access_level;
                if (isset($counts[$accessLevel])) {
                    $counts[$accessLevel]++;
                }
            }
        }
        
        return $counts;
    }

    /**
     * Span IDs that should have their public page cache invalidated when this span is updated.
     * Includes this span, every span connected to it (subject/object of any connection),
     * and each connection span (the span representing the relationship). Used for
     * cache invalidation and targeted rewarming so we can use long TTLs.
     *
     * @return array<int, string>
     */
    public function getPublicCacheAffectedSpanIds(): array
    {
        $ids = [(string) $this->id];

        $rows = Connection::query()
            ->where('parent_id', $this->id)
            ->orWhere('child_id', $this->id)
            ->get(['parent_id', 'child_id', 'connection_span_id']);

        foreach ($rows as $row) {
            $ids[] = $row->parent_id;
            $ids[] = $row->child_id;
            if ($row->connection_span_id) {
                $ids[] = $row->connection_span_id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Get relationship connections for this span
     */
    public function relationships()
    {
        return $this->belongsToMany(Span::class, 'connections', 'parent_id', 'child_id')
            ->select('spans.*', 'connections.parent_id as pivot_parent_id', 'connections.child_id as pivot_child_id')
            ->where('connections.type_id', 'relationship')
            ->union(
                $this->belongsToMany(Span::class, 'connections', 'child_id', 'parent_id')
                    ->select('spans.*', 'connections.parent_id as pivot_parent_id', 'connections.child_id as pivot_child_id')
                    ->where('connections.type_id', 'relationship')
            );
    }

    /**
     * Get spans that have a specific temporal relationship with this span
     * 
     * @param string $relation The temporal relation ('during', 'before', 'after', 'overlaps', etc.)
     * @param array $filters Additional filters to apply
     * @param User|null $user User for access control
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getTemporalSpans(string $relation, array $filters = [], ?User $user = null): \Illuminate\Database\Eloquent\Collection
    {
        $user = $user ?? auth()->user();

        // Get this span's expanded date range
        [$refStart, $refStartEnd] = $this->getStartDateRange();
        [$refEnd, $refEndEnd] = $this->getEndDateRange();
        $refStart = $refStart ?? $this->getExpandedStartDate();
        $refEnd = $refEndEnd ?? $this->getExpandedEndDate();

        $query = Span::query();

        // Exclude this span from results
        $query->where('id', '!=', $this->id);

        // Apply temporal relationship logic using precision-aware comparison
        $query->where(function ($q) use ($relation, $refStart, $refEnd, $refStartEnd) {
            switch ($relation) {
                case 'during':
                    // Spans whose expanded range is fully within this span's expanded range
                    $q->where(function ($subQ) use ($refStart, $refEnd, $refStartEnd) {
                        $subQ->where(function ($spanQ) use ($refStart) {
                            $spanQ->whereRaw('(
                                (start_year, COALESCE(start_month, 1), COALESCE(start_day, 1)) >= (?, ?, ?)
                            )', [
                                $refStart?->year ?? 0,
                                $refStart?->month ?? 1,
                                $refStart?->day ?? 1
                            ]);
                        });
                        if ($refEnd) {
                            $subQ->where(function ($spanQ) use ($refEnd) {
                                $spanQ->whereRaw('(
                                    (end_year, COALESCE(end_month, 12), COALESCE(end_day, 31)) <= (?, ?, ?)
                                )', [
                                    $refEnd->year,
                                    $refEnd->month,
                                    $refEnd->day
                                ]);
                            });
                        } else {
                            // If reference span is ongoing, spans must have an end date AND start after or on the ongoing span's start date
                            $subQ->whereNotNull('end_year')
                                 ->where(function ($ongoingQ) use ($refStart) {
                                     $ongoingQ->whereRaw('(
                                         (start_year, COALESCE(start_month, 1), COALESCE(start_day, 1)) >= (?, ?, ?)
                                     )', [
                                         $refStart->year,
                                         $refStart->month,
                                         $refStart->day
                                     ]);
                                 });
                        }
                    });
                    break;
                case 'before':
                    // Spans whose expanded end is before this span's expanded start
                    $q->where(function ($spanQ) use ($refStart) {
                        $spanQ->whereRaw('(
                            (end_year, COALESCE(end_month, 12), COALESCE(end_day, 31)) < (?, ?, ?)
                        )', [
                            $refStart?->year ?? 0,
                            $refStart?->month ?? 1,
                            $refStart?->day ?? 1
                        ]);
                    });
                    break;
                case 'after':
                    // Spans whose expanded start is after this span's expanded end
                    if ($refEnd) {
                        $q->where(function ($spanQ) use ($refEnd) {
                            $spanQ->whereRaw('(
                                (start_year, COALESCE(start_month, 1), COALESCE(start_day, 1)) > (?, ?, ?)
                            )', [
                                $refEnd->year,
                                $refEnd->month,
                                $refEnd->day
                            ]);
                        });
                    } else {
                        // Ongoing reference span: nothing can be after
                        $q->whereRaw('1 = 0');
                    }
                    break;
                default:
                    throw new \InvalidArgumentException("Unknown temporal relation: {$relation}");
            }
        });

        // Apply access control
        $this->applyAccessControl($query, $user);

        // Apply additional filters
        $this->applyFilters($query, $filters);

        return $query->get();
    }

    /**
     * Apply temporal relationship logic to a query
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $relation
     */
    protected function applyTemporalRelation(\Illuminate\Database\Eloquent\Builder $query, string $relation): void
    {
        switch ($relation) {
            case 'during':
                // Spans that occur completely within this span's time period
                $query->where(function ($q) {
                    // Start date must be >= this span's start
                    $q->where(function ($startQ) {
                        $startQ->where('start_year', '>', $this->start_year)
                              ->orWhere(function ($yearQ) {
                                  $yearQ->where('start_year', '=', $this->start_year);
                                  if ($this->start_month) {
                                      $yearQ->where(function ($monthQ) {
                                          $monthQ->where('start_month', '>', $this->start_month)
                                                ->orWhere(function ($dayQ) {
                                                    $dayQ->where('start_month', '=', $this->start_month);
                                                    if ($this->start_day) {
                                                        $dayQ->where('start_day', '>=', $this->start_day);
                                                    }
                                                });
                                      });
                                  }
                              });
                    });
                    
                    // End date must be <= this span's end (if this span has an end)
                    if ($this->end_year) {
                        $q->where(function ($endQ) {
                            $endQ->where('end_year', '<', $this->end_year)
                                 ->orWhere(function ($yearQ) {
                                     $yearQ->where('end_year', '=', $this->end_year);
                                     if ($this->end_month) {
                                         $yearQ->where(function ($monthQ) {
                                             $monthQ->where('end_month', '<', $this->end_month)
                                                   ->orWhere(function ($dayQ) {
                                                       $dayQ->where('end_month', '=', $this->end_month);
                                                       if ($this->end_day) {
                                                           $dayQ->where('end_day', '<=', $this->end_day);
                                                       }
                                                   });
                                         });
                                     }
                                 });
                        });
                    } else {
                        // This span is ongoing, so any span with an end date is during
                        $q->whereNotNull('end_year');
                    }
                });
                break;
                
            case 'before':
                // Spans that end before this span starts
                $query->where(function ($q) {
                    $q->where('end_year', '<', $this->start_year)
                      ->orWhere(function ($yearQ) {
                          $yearQ->where('end_year', '=', $this->start_year);
                          if ($this->start_month) {
                              $yearQ->where(function ($monthQ) {
                                  $monthQ->where('end_month', '<', $this->start_month)
                                        ->orWhere(function ($dayQ) {
                                            $dayQ->where('end_month', '=', $this->start_month);
                                            if ($this->start_day) {
                                                $dayQ->where('end_day', '<', $this->start_day);
                                            }
                                        });
                              });
                          }
                      });
                });
                break;
                
            case 'after':
                // Spans that start after this span ends
                if ($this->end_year) {
                    $query->where(function ($q) {
                        $q->where('start_year', '>', $this->end_year)
                          ->orWhere(function ($yearQ) {
                              $yearQ->where('start_year', '=', $this->end_year);
                              if ($this->end_month) {
                                  $yearQ->where(function ($monthQ) {
                                      $monthQ->where('start_month', '>', $this->end_month)
                                            ->orWhere(function ($dayQ) {
                                                $dayQ->where('start_month', '=', $this->end_month);
                                                if ($this->end_day) {
                                                    $dayQ->where('start_day', '>', $this->end_day);
                                                }
                                            });
                                  });
                              }
                          });
                    });
                } else {
                    // This span is ongoing, so no spans can be after it
                    $query->whereRaw('1 = 0');
                }
                break;
                
            default:
                throw new \InvalidArgumentException("Unknown temporal relation: {$relation}");
        }
        
        // Exclude this span from results
        $query->where('id', '!=', $this->id);
    }

    /**
     * Limit a spans query to rows the user may view.
     *
     * Matches {@see hasPermission} with {@code 'view'}: guests see public spans only;
     * users with {@see User::getEffectiveAdminStatus()} have no extra constraint; others
     * see public spans, spans they own, and shared spans with a matching {@code span_permissions}
     * grant (direct user or via group membership).
     */
    public function scopeViewableBy(Builder $query, ?User $user): void
    {
        static::constrainQueryForViewer($query, $user);
    }

    /**
     * Shared spans the user can view through a direct or group grant.
     */
    public function scopeGrantedToViewer(Builder $query, User $user): void
    {
        $query->where('access_level', 'shared')
            ->where(function ($grantQuery) use ($user) {
                $grantQuery->whereHas('spanPermissions', function ($permQ) use ($user) {
                    $permQ->where('user_id', $user->id)
                        ->whereIn('permission_type', ['view', 'edit']);
                })->orWhereHas('spanPermissions', function ($permQ) use ($user) {
                    $permQ->whereNotNull('group_id')
                        ->whereIn('permission_type', ['view', 'edit'])
                        ->whereHas('group', function ($groupQ) use ($user) {
                            $groupQ->whereHas('users', function ($userQuery) use ($user) {
                                $userQuery->where('user_id', $user->id);
                            });
                        });
                });
            });
    }

    /**
     * @see scopeViewableBy
     */
    public static function constrainQueryForViewer(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->where('access_level', 'public');

            return;
        }

        if ($user->getEffectiveAdminStatus()) {
            return;
        }

        $query->where(function ($q) use ($user) {
            $q->where('access_level', 'public')
                ->orWhere('owner_id', $user->id)
                ->orWhere(function ($sharedQuery) use ($user) {
                    $sharedQuery->grantedToViewer($user);
                });
        });
    }

    /**
     * Apply access control to a query
     *
     * @param Builder $query
     * @param User|null $user
     */
    protected function applyAccessControl(Builder $query, ?User $user): void
    {
        static::constrainQueryForViewer($query, $user);
    }

    /**
     * Apply additional filters to a query
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param array $filters
     */
    protected function applyFilters(\Illuminate\Database\Eloquent\Builder $query, array $filters): void
    {
        // Type filter
        if (isset($filters['type_id'])) {
            $query->where('type_id', $filters['type_id']);
        }
        
        // Subtype filter
        if (isset($filters['subtype'])) {
            $query->whereJsonContains('metadata->subtype', $filters['subtype']);
        }
        
        // Owner filter
        if (isset($filters['owner_id'])) {
            $query->where('owner_id', $filters['owner_id']);
        }
        
        // State filter
        if (isset($filters['state'])) {
            $query->where('state', $filters['state']);
        }
        
        // Limit
        if (isset($filters['limit'])) {
            $query->limit($filters['limit']);
        }
        
        // Order by
        if (isset($filters['order_by'])) {
            $direction = $filters['order_direction'] ?? 'asc';
            $query->orderBy($filters['order_by'], $direction);
        } else {
            // Default ordering by start date
            $query->orderBy('start_year', 'asc')
                  ->orderBy('start_month', 'asc')
                  ->orderBy('start_day', 'asc');
        }
    }

    /**
     * Clear all timeline caches for this span
     */
    public function clearTimelineCaches(): void
    {
        Cache::forget("span_show_data_{$this->id}");

        ViewerCache::forget("timeline_{$this->id}");
        ViewerCache::forget("timeline_object_{$this->id}");
        ViewerCache::forget("timeline_during_{$this->id}");
    }

    /**
     * Clear all timeline caches for this span and all connected spans
     * This is more comprehensive and should be used when access permissions change
     */
    public function clearAllTimelineCaches(): void
    {
        // Clear caches for this span
        $this->clearTimelineCaches();
        
        // Clear caches for all spans connected to this span
        // This ensures that when access permissions change, all related timelines are updated
        
        // Get all spans that have connections to/from this span
        $connectedSpanIds = collect();
        
        // Spans that this span connects to (as subject)
        $this->connectionsAsSubject()->pluck('child_id')->each(function ($childId) use ($connectedSpanIds) {
            $connectedSpanIds->push($childId);
        });
        
        // Spans that connect to this span (as object)
        $this->connectionsAsObject()->pluck('parent_id')->each(function ($parentId) use ($connectedSpanIds) {
            $connectedSpanIds->push($parentId);
        });
        
        // Connection spans
        $this->connectionsAsSubject()->pluck('connection_span_id')->each(function ($connectionSpanId) use ($connectedSpanIds) {
            if ($connectionSpanId) {
                $connectedSpanIds->push($connectionSpanId);
            }
        });
        
        $this->connectionsAsObject()->pluck('connection_span_id')->each(function ($connectionSpanId) use ($connectedSpanIds) {
            if ($connectionSpanId) {
                $connectedSpanIds->push($connectionSpanId);
            }
        });
        
        // Clear caches for all connected spans
        $connectedSpanIds->unique()->each(function ($spanId) {
            if ($spanId && $spanId !== $this->id) {
                ViewerCache::forget("timeline_{$spanId}");
                ViewerCache::forget("timeline_object_{$spanId}");
                ViewerCache::forget("timeline_during_{$spanId}");
            }
        });
    }



    /**
     * Clear all set-related caches for this span and an item
     */
    private function clearSetCaches(Span $item): void
    {
        ViewerCache::forget("set_contents_{$this->id}");
        ViewerCache::forget("containing_sets_{$item->id}");
        \Cache::forget("in_set_{$item->id}_{$this->id}");
        \Cache::forget("contains_item_{$this->id}_{$item->id}");
    }

    /**
     * Scope to exclude sets from queries
     */
    public function scopeExcludeSets($query)
    {
        return $query->where('type_id', '!=', 'set');
    }

    /**
     * Scope to only include sets
     */
    public function scopeOnlySets($query)
    {
        return $query->where('type_id', 'set');
    }

    /**
     * Get or create the user's default "Starred" set
     */
    public static function getOrCreateStarredSet(User $user): Span
    {
        return static::getOrCreateDefaultSet($user, 'Starred', 'starred', 'Your starred items', 'bi-star-fill');
    }

    /**
     * Get or create the user's default "Desert Island Discs" set
     */
    public static function getOrCreateDesertIslandDiscsSet(User $user): Span
    {
        // Get the personalized name from the user's personal span
        $personalSpan = $user->personalSpan;
        $setName = $personalSpan ? ($personalSpan->name . "'s Desert Island Discs") : 'Desert Island Discs';
        
        return static::getOrCreateDefaultSet($user, $setName, 'desert-island-discs', 'Your desert island discs', 'bi-music-note-beamed');
    }

    /**
     * Get an existing public "Desert Island Discs" set for a person span
     */
    public static function getPublicDesertIslandDiscsSet(Span $person): ?Span
    {
        if ($person->type_id !== 'person') {
            throw new \InvalidArgumentException('Can only get Desert Island Discs sets for person spans');
        }

        // Check if this person already has a public Desert Island Discs set via created connection
        $existingConnection = $person->connectionsAsSubject()
            ->where('type_id', 'created')
            ->whereHas('child', function($q) {
                $q->where('type_id', 'set')
                  ->whereJsonContains('metadata->subtype', 'desertislanddiscs')
                  ->where('access_level', 'public');
            })
            ->first();

        return $existingConnection ? $existingConnection->child : null;
    }

    /**
     * Get any existing "Desert Island Discs" set for a person span (regardless of access level)
     */
    public static function getDesertIslandDiscsSet(Span $person): ?Span
    {
        if ($person->type_id !== 'person') {
            throw new \InvalidArgumentException('Can only get Desert Island Discs sets for person spans');
        }

        // Check if this person already has a Desert Island Discs set via created connection
        $existingConnection = $person->connectionsAsSubject()
            ->where('type_id', 'created')
            ->whereHas('child', function($q) {
                $q->where('type_id', 'set')
                  ->whereJsonContains('metadata->subtype', 'desertislanddiscs');
            })
            ->first();

        return $existingConnection ? $existingConnection->child : null;
    }

    /**
     * Get or create a public "Desert Island Discs" set for a person span
     */
    public static function getOrCreatePublicDesertIslandDiscsSet(Span $person): Span
    {
        if ($person->type_id !== 'person') {
            throw new \InvalidArgumentException('Can only create Desert Island Discs sets for person spans');
        }

        // Check if this person already has a public Desert Island Discs set via created connection
        $existingConnection = $person->connectionsAsSubject()
            ->where('type_id', 'created')
            ->whereHas('child', function($q) {
                $q->where('type_id', 'set')
                  ->whereJsonContains('metadata->subtype', 'desertislanddiscs')
                  ->where('access_level', 'public');
            })
            ->first();

        if ($existingConnection) {
            return $existingConnection->child;
        }

        // Get or create system user to own the set
        $systemUser = User::where('email', 'system@lifespan.app')->first();
        if (!$systemUser) {
            $systemUser = User::create([
                'email' => 'system@lifespan.app',
                'password' => Hash::make(Str::random(32)),
                'is_admin' => true,
                'email_verified_at' => now(),
            ]);
        }

        // Create a new public set owned by system user
        $set = static::create([
            'name' => 'Desert Island Discs',
            'type_id' => 'set',
            'description' => "{$person->name}'s desert island discs",
            'metadata' => [
                'is_public_desert_island_discs' => true,
                'icon' => 'bi-music-note-beamed',
                'subtype' => 'desertislanddiscs'
            ],
            'owner_id' => $systemUser->id,
            'updater_id' => $systemUser->id,
            'access_level' => 'public',
            'state' => 'complete'
        ]);

        // Create the "created" connection between person and set
        $connectionSpan = static::create([
            'name' => "{$person->name} created Desert Island Discs set",
            'type_id' => 'connection',
            'owner_id' => $systemUser->id,
            'updater_id' => $systemUser->id,
            'state' => 'complete',
            'metadata' => ['timeless' => true] // Connection spans for sets are timeless
        ]);

        Connection::create([
            'parent_id' => $person->id,
            'child_id' => $set->id,
            'type_id' => 'created',
            'connection_span_id' => $connectionSpan->id,
            'metadata' => [
                'set_type' => 'desert_island_discs'
            ]
        ]);

        return $set;
    }

    /**
     * Get or create a default set for a user
     */
    public static function getOrCreateDefaultSet(User $user, string $name, string $baseSlug, string $description, string $icon): Span
    {
        // Get personal span name for slug generation
        $personalSpan = $user->personalSpan;
        $personalSpanName = $personalSpan ? $personalSpan->name : ($user->name ?? 'user');
        $expectedSlug = Str::slug($personalSpanName) . '-' . $baseSlug;
        
        // First try to find by slug
        $set = static::where('owner_id', $user->id)
            ->where('type_id', 'set')
            ->where('slug', $expectedSlug)
            ->first();

        if ($set) {
            return $set;
        }

        // If not found by slug, try by name
        $set = static::where('owner_id', $user->id)
            ->where('type_id', 'set')
            ->where('name', $name)
            ->first();

        if ($set) {
            return $set;
        }

        // If still not found, create a new one with a unique slug based on personal span name
        $slug = $expectedSlug;
        $counter = 1;

        while (static::where('slug', $slug)->exists()) {
            $slug = $expectedSlug . '-' . ++$counter;
        }

        try {
            $set = static::create([
                'name' => $name,
                'slug' => $slug, // Explicitly set slug to prevent auto-generation
                'type_id' => 'set',
                'is_personal_span' => true,
                'state' => 'complete',
                'description' => $description,
                'metadata' => [
                    'is_default' => true,
                    'icon' => $icon,
                    'subtype' => $baseSlug === 'starred' ? 'starred' : ($baseSlug === 'desert-island-discs' ? 'desertislanddiscs' : null)
                ],
                'owner_id' => $user->id,
                'updater_id' => $user->id,
                'access_level' => 'private'
            ]);
        } catch (\Exception $e) {
            // If creation fails due to race condition, try to find it again
            $set = static::where('owner_id', $user->id)
                ->where('type_id', 'set')
                ->where('name', $name)
                ->first();
                
            if (!$set) {
                throw $e;
            }
        }

        return $set;
    }

    /**
     * Get all default sets for a user (both traditional and smart sets)
     */
    public static function getDefaultSets(User $user): \Illuminate\Support\Collection
    {
        $sets = collect();
        
        // Ensure traditional default sets exist (Starred, Desert Island Discs)
        $starredSet = static::getOrCreateStarredSet($user);
        $desertIslandSet = static::getOrCreateDesertIslandDiscsSet($user);
        
        // Get traditional default sets (Starred, Desert Island Discs)
        $traditionalSets = static::where('owner_id', $user->id)
            ->where('type_id', 'set')
            ->whereJsonContains('metadata->is_default', true)
            ->get();
        
        $sets = $sets->merge($traditionalSets);
        
        // Get predefined smart sets
        $predefinedSets = static::getPredefinedSets($user);
        $sets = $sets->merge($predefinedSets);
        
        return $sets;
    }

    /**
     * Get predefined smart sets for a user
     */
    public static function getPredefinedSets(User $user): \Illuminate\Support\Collection
    {
        $predefinedConfigs = SetFilterService::getPredefinedSets();
        $sets = collect();
        
        foreach ($predefinedConfigs as $key => $config) {
            // Create a virtual set object for predefined sets
            $set = new static([
                'id' => 'smart-' . $key,
                'name' => $config['name'],
                'description' => $config['description'],
                'type_id' => 'set',
                'filter_type' => $config['filter_type'],
                'filter_criteria' => $config['criteria'],
                'is_predefined' => true,
                'metadata' => [
                    'icon' => $config['icon'],
                    'is_smart_set' => true
                ],
                'owner_id' => $user->id,
                'slug' => $key // Use the key as the slug for smart sets
            ]);
            
            $sets->push($set);
        }
        
        return $sets;
    }

    /**
     * Check if this span is a set
     */
    public function isSet(): bool
    {
        return $this->type_id === 'set';
    }

    /**
     * Check if a user has access to this span
     * This is a convenience method that wraps hasPermission for 'view'
     */
    public function isAccessibleBy(?User $user = null): bool
    {
        return $this->hasPermission($user, 'view');
    }

    /**
     * Get all sets that belong to a user (default sets + user-created sets)
     * 
     * @param User $user The user to get sets for
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public static function getUserSets(User $user)
    {
        $allSets = collect();
        
        // Add default sets (Starred, Desert Island Discs) - these belong to the user
        $defaultSets = static::where('owner_id', $user->id)
            ->where('type_id', 'set')
            ->whereJsonContains('metadata->is_default', true)
            ->get();
        $allSets = $allSets->merge($defaultSets);
        
        // Get the user's personal span
        $personalSpan = $user->personalSpan;
        
        if ($personalSpan) {
            // Get sets that either:
            // 1. Have a "creates" connection from the user's personal span (user owns them)
            // 2. Have NO "creates" connection at all AND are owned by the current user (excluding default sets)
            $userCreatedSets = static::where('type_id', 'set')
                ->where(function($query) use ($personalSpan, $user) {
                    $query->whereHas('connectionsAsObject', function($subQuery) use ($personalSpan) {
                        $subQuery->where('parent_id', $personalSpan->id)
                                ->where('type_id', 'created');
                    })
                    ->orWhere(function($subQuery) use ($user) {
                        $subQuery->whereDoesntHave('connectionsAsObject', function($subSubQuery) {
                            $subSubQuery->where('type_id', 'created');
                        })
                        ->where('owner_id', $user->id); // Must be owned by current user
                    });
                })
                ->whereNotIn('id', $defaultSets->pluck('id')) // Exclude default sets
                ->orderBy('name')
                ->get();
            $allSets = $allSets->merge($userCreatedSets);
        } else {
            // Fallback: if no personal span, use owner_id filtering
            $userSets = static::where('owner_id', $user->id)
                ->where('type_id', 'set')
                ->where('is_predefined', false)
                ->whereNotIn('id', $defaultSets->pluck('id')) // Exclude default sets
                ->orderBy('name')
                ->get();
            $allSets = $allSets->merge($userSets);
        }
        
        // Sort all sets by name
        return $allSets->sortBy('name');
    }

    /**
     * Check if this span can be edited by the given user
     */
    public function isEditableBy(?User $user = null): bool
    {
        if (!$user) {
            return false;
        }

        // Admins can edit everything
        if ($user->is_admin) {
            return true;
        }

        // Owner can edit their own spans
        if ($this->owner_id === $user->id) {
            return true;
        }

        // Check if user has edit permission
        return $this->hasPermission($user, 'edit');
    }

    /**
     * Check if a user has permission to perform an action on this span
     * 
     * @param User|null $user The user to check permissions for
     * @param string $permission The permission to check ('view' or 'edit')
     * @return bool True if the user has the requested permission
     * 
     * Permission logic:
     * - Admins can do anything
     * - Span owners can always view and edit their own spans
     * - Personal spans: Only editable by owner/admin, but viewable by group members
     * - Non-personal spans: Fully editable and viewable by group members
     * 
     * Permission hierarchy:
     * - 'edit' permission includes 'view' permission
     * - 'view' permission does not include 'edit' permission
     */
    public function hasPermission($user, string $permission): bool
    {
        // Guest: may view public spans only; private/shared require login or permissions
        if (!$user) {
            return $permission === 'view' && $this->access_level === 'public';
        }

        // Admins can do anything (respects admin mode toggle)
        if ($user->getEffectiveAdminStatus()) {
            return true;
        }
        
        // Owner can always view and edit
        if ($this->owner_id === $user->id) {
            return true;
        }
        
        // Public spans are viewable by everyone
        if ($this->access_level === 'public' && $permission === 'view') {
            return true;
        }

        // User and group grants apply only while the span is shared
        if (!$this->isShared()) {
            return false;
        }
        
        // Define permission hierarchy - higher permissions include lower ones
        $permissionHierarchy = [
            'edit' => ['edit'],
            'view' => ['view', 'edit']  // 'edit' permission includes 'view'
        ];
        
        // Get all permissions that grant the requested permission
        $grantingPermissions = $permissionHierarchy[$permission] ?? [$permission];
        
        // Check explicit user permissions
        $hasUserPermission = $this->spanPermissions()
            ->where('user_id', $user->id)
            ->whereIn('permission_type', $grantingPermissions)
            ->exists();
            
        if ($hasUserPermission) {
            return true;
        }
        
        // Check group permissions
        $hasGroupPermission = $this->spanPermissions()
            ->whereIn('permission_type', $grantingPermissions)
            ->whereNotNull('group_id')
            ->whereHas('group', function ($query) use ($user) {
                $query->whereHas('users', function ($userQuery) use ($user) {
                    $userQuery->where('user_id', $user->id);
                });
            })
            ->exists();
            
        return $hasGroupPermission;
    }

    /**
     * Change access level and drop stored grants when the span is no longer shared.
     */
    public function changeAccessLevel(string $level): void
    {
        $this->update(['access_level' => $level]);

        if ($level === 'private') {
            $this->spanPermissions()->delete();
            $this->clearAllTimelineCaches();
        }
    }

    /**
     * Get all sets that contain this span
     */
    public function getContainingSets()
    {
        $user = auth()->user();
        $cacheKey = "containing_sets_{$this->id}_" . ($user?->id ?? 'guest');
        return \Cache::remember($cacheKey, 604800, function () {
            return $this->connectionsAsObject()
                ->whereHas('type', function ($query) {
                    $query->where('type', 'contains');
                })
                ->whereHas('parent', function ($query) {
                    $query->where('type_id', 'set');
                })
                ->with(['parent:id,name,description,owner_id,access_level'])
                ->get()
                ->pluck('parent');
        });
    }

    /**
     * Check if this span is contained in a specific set
     */
    public function isInSet(Span $set): bool
    {
        if (!$set->isSet()) {
            return false;
        }
        $cacheKey = "in_set_{$this->id}_{$set->id}";
        return \Cache::remember($cacheKey, 604800, function () use ($set) {
            return $this->connectionsAsObject()
                ->where('parent_id', $set->id)
                ->whereHas('type', function ($query) {
                    $query->where('type', 'contains');
                })
                ->exists();
        });
    }

    /**
     * Get all items contained in this set
     */
    public function getSetContents()
    {
        if (!$this->isSet()) {
            return collect();
        }
        $user = auth()->user();
        $cacheKey = "set_contents_{$this->id}_" . ($user?->id ?? 'guest');
        return \Cache::remember($cacheKey, 604800, function () {
            return $this->connectionsAsSubject()
                ->whereHas('type', function ($query) {
                    $query->where('type', 'contains');
                })
                ->with([
                    'connectionSpan:id,description',
                    'child:id,name,type_id,description,start_year,end_year,owner_id,access_level,metadata',
                    // Eager load ALL connections for children (tracks/books)
                    // This includes both creators AND album containers for tracks
                    'child.connectionsAsObject' => function ($query) {
                        $query->where(function ($q) {
                            // Load creators (artists/authors)
                            $q->whereHas('type', function ($subQ) {
                                $subQ->where('type', 'created');
                            })
                            ->whereHas('parent', function ($subQ) {
                                $subQ->whereIn('type_id', ['person', 'band']);
                            });
                        })->orWhere(function ($q) {
                            // Load album containers (for tracks)
                            $q->whereHas('type', function ($subQ) {
                                $subQ->where('type', 'contains');
                            })
                            ->whereHas('parent', function ($subQ) {
                                $subQ->where('type_id', 'thing')
                                    ->whereJsonContains('metadata->subtype', 'album');
                            });
                        })
                        ->with([
                            'type:type,forward_predicate,inverse_predicate', // Eager load connection type
                            'parent:id,name,type_id,description,start_year,end_year,owner_id,access_level,metadata',
                            // For albums: eager load their creators too
                            'parent.connectionsAsObject' => function ($subQuery) {
                                $subQuery->whereHas('type', function ($q) {
                                    $q->where('type', 'created');
                                })
                                ->whereHas('parent', function ($q) {
                                    $q->whereIn('type_id', ['person', 'band']);
                                })
                                ->with([
                                    'type:type,forward_predicate,inverse_predicate', // Eager load connection type
                                    'parent:id,name,type_id'
                                ]);
                            }
                        ]);
                    }
                ])
                ->get()
                ->map(function ($connection) {
                    $child = $connection->child;
                    // Expose the contains-connection description to the child for views
                    $child->set_connection_description = $connection->connectionSpan?->description;
                    $child->pivot = (object) [
                        'created_at' => $connection->created_at,
                        'updated_at' => $connection->updated_at
                    ];
                    return $child;
                });
        });
    }

    /**
     * Add an item to this set
     */
    public function addToSet(Span $item): bool
    {
        if (!$this->isSet()) {
            return false;
        }
        if ($this->containsItem($item)) {
            return false;
        }
        $connection = new \App\Models\Connection([
            'parent_id' => $this->id,
            'child_id' => $item->id,
            'type_id' => 'contains',
            'connection_span_id' => self::create([
                'name' => "{$this->name} contains {$item->name}",
                'type_id' => 'connection',
                'owner_id' => auth()->id(),
                'updater_id' => auth()->id(),
                'state' => 'complete',
                'metadata' => ['timeless' => true]
            ])->id
        ]);
        $result = $connection->save();
        if ($result) {
            $this->clearSetCaches($item);
        }
        return $result;
    }

    /**
     * Remove an item from this set
     */
    public function removeFromSet(Span $item): bool
    {
        if (!$this->isSet()) {
            return false;
        }
        $connection = $this->connectionsAsSubject()
            ->where('child_id', $item->id)
            ->whereHas('type', function ($query) {
                $query->where('type', 'contains');
            })
            ->first();
        if ($connection) {
            if ($connection->connectionSpan) {
                $connection->connectionSpan->delete();
            }
            $result = $connection->delete();
            if ($result) {
                $this->clearSetCaches($item);
            }
            return $result;
        }
        return false;
    }

    /**
     * Check if this set contains a specific item
     */
    public function containsItem(Span $item): bool
    {
        if (!$this->isSet()) {
            return false;
        }
        $cacheKey = "contains_item_{$this->id}_{$item->id}";
        return \Cache::remember($cacheKey, 604800, function () use ($item) {
            return $this->connectionsAsSubject()
                ->where('child_id', $item->id)
                ->whereHas('type', function ($query) {
                    $query->where('type', 'contains');
                })
                ->exists();
        });
    }

    // ==================== Collection Methods ====================

    /**
     * Check if this span is a collection
     */
    public function isCollection(): bool
    {
        return $this->type_id === 'collection';
    }

    /**
     * Check if this span is a photo.
     */
    public function isPhoto(): bool
    {
        return $this->type_id === 'thing'
            && (($this->metadata['subtype'] ?? null) === 'photo');
    }

    /**
     * Photo connections that feature this collection as its cover.
     * The photo is the subject and the collection is the object.
     *
     * @return \Illuminate\Support\Collection<int, Connection>
     */
    public function coverPhotoConnections()
    {
        if (! $this->isCollection()) {
            return collect();
        }

        return Connection::query()
            ->where('type_id', 'features')
            ->where('child_id', $this->id)
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'thing')
                    ->whereJsonContains('metadata->subtype', 'photo');
            })
            ->with('parent')
            ->get();
    }

    /**
     * The current cover photo connection for this collection, if any.
     */
    public function coverPhotoConnection(): ?Connection
    {
        return $this->coverPhotoConnections()->first();
    }

    /**
     * The photo span used as this collection's cover, if any.
     */
    public function coverPhotoSpan(): ?Span
    {
        $photo = $this->coverPhotoConnection()?->parent;
        if ($photo) {
            return $photo;
        }

        return $this->backwardsCoverPhotoConnections()->first()?->child;
    }

    /**
     * Set or replace this collection's cover photo.
     * Stores the photo as the subject and the collection as the object.
     */
    public function setCoverPhoto(Span $photo): bool
    {
        if (! $this->isCollection() || ! $photo->isPhoto()) {
            return false;
        }

        if ($photo->access_level !== 'public') {
            return false;
        }

        if (! \App\Support\StoredImageUrl::forSpan($photo, 'large')) {
            return false;
        }

        $features = ConnectionType::find('features');
        if (! $features || ! $features->allowsConnection($photo, $this)) {
            return false;
        }

        $this->orientCoverPhotoConnections();

        $existing = $this->coverPhotoConnections();
        if ($existing->count() === 1
            && $existing->first()->parent_id === $photo->id
            && $existing->first()->child_id === $this->id) {
            return true;
        }

        $this->removeCoverPhoto();

        $connectionSpan = self::create([
            'name' => "{$photo->name} features {$this->name}",
            'type_id' => 'connection',
            'owner_id' => auth()->id(),
            'updater_id' => auth()->id(),
            'state' => 'complete',
            'access_level' => 'public',
            'metadata' => [
                'connection_type' => 'features',
                'timeless' => true,
            ],
        ]);

        Connection::create([
            'parent_id' => $photo->id,
            'child_id' => $this->id,
            'type_id' => 'features',
            'connection_span_id' => $connectionSpan->id,
        ]);

        return true;
    }

    /**
     * Remove this collection's cover photo connection, if it has one.
     */
    public function removeCoverPhoto(): bool
    {
        if (! $this->isCollection()) {
            return false;
        }

        $connections = $this->coverPhotoConnections()
            ->concat($this->backwardsCoverPhotoConnections());
        if ($connections->isEmpty()) {
            return false;
        }

        foreach ($connections as $connection) {
            if ($connection->connectionSpan) {
                $connection->connectionSpan->delete();
            }

            $connection->delete();
        }

        return true;
    }

    /**
     * Swap any cover connection stored as collection features photo.
     */
    public function orientCoverPhotoConnections(): void
    {
        if (! $this->isCollection()) {
            return;
        }

        $yamlSpanService = app(\App\Services\YamlSpanService::class);
        foreach ($this->backwardsCoverPhotoConnections() as $connection) {
            $yamlSpanService->orientStoredConnection($connection);
        }
    }

    /**
     * Cover connections stored with the collection as subject and the photo as object.
     *
     * @return \Illuminate\Support\Collection<int, Connection>
     */
    public function backwardsCoverPhotoConnections()
    {
        if (! $this->isCollection()) {
            return collect();
        }

        return Connection::query()
            ->where('type_id', 'features')
            ->where('parent_id', $this->id)
            ->whereHas('child', function ($query) {
                $query->where('type_id', 'thing')
                    ->whereJsonContains('metadata->subtype', 'photo');
            })
            ->with(['parent', 'child', 'type', 'connectionSpan'])
            ->get();
    }

    /**
     * Add an item to this collection
     */
    public function addToCollection(Span $item): bool
    {
        if (!$this->isCollection()) {
            return false;
        }
        if ($this->containsItem($item)) {
            return false;
        }
        $connection = new \App\Models\Connection([
            'parent_id' => $this->id,
            'child_id' => $item->id,
            'type_id' => 'contains',
            'connection_span_id' => self::create([
                'name' => "{$this->name} contains {$item->name}",
                'type_id' => 'connection',
                'owner_id' => auth()->id(),
                'updater_id' => auth()->id(),
                'state' => 'complete',
                'access_level' => 'public',
                'metadata' => ['timeless' => true]
            ])->id
        ]);
        $result = $connection->save();
        if ($result) {
            $this->clearCollectionCaches($item);
        }
        return $result;
    }

    /**
     * Remove an item from this collection
     */
    public function removeFromCollection(Span $item): bool
    {
        if (!$this->isCollection()) {
            return false;
        }
        $connection = $this->connectionsAsSubject()
            ->where('child_id', $item->id)
            ->whereHas('type', function ($query) {
                $query->where('type', 'contains');
            })
            ->first();

        return $connection ? $this->removeContainsConnection($connection) : false;
    }

    /**
     * Remove one contains row from this collection.
     * The same child can appear twice, for example a start and an end.
     */
    public function removeContainsConnection(Connection $connection): bool
    {
        if (! $this->isCollection()) {
            return false;
        }

        if ($connection->parent_id !== $this->id || $connection->type_id !== 'contains') {
            return false;
        }

        $item = $connection->child;
        if ($connection->connectionSpan) {
            $connection->connectionSpan->delete();
        }

        $result = $connection->delete();
        if ($result && $item) {
            $this->clearCollectionCaches($item);
        }

        return $result;
    }

    /**
     * Get the contents of this collection
     */
    public function getCollectionContents()
    {
        if (!$this->isCollection()) {
            return collect();
        }
        $user = auth()->user();
        $cacheKey = "collection_contents_{$this->id}_" . ($user?->id ?? 'guest');
        return \Cache::remember($cacheKey, 604800, function () {
            return $this->connectionsAsSubject()
                ->whereHas('type', function ($query) {
                    $query->where('type', 'contains');
                })
                ->with([
                    'connectionSpan:id,description,metadata',
                    'child:id,name,type_id,description,start_year,end_year,owner_id,access_level,metadata',
                    'child.connectionsAsObject' => function ($query) {
                        $query->where(function ($q) {
                            $q->whereHas('type', function ($subQ) {
                                $subQ->where('type', 'created');
                            })
                            ->whereHas('parent', function ($subQ) {
                                $subQ->whereIn('type_id', ['person', 'band']);
                            });
                        })->orWhere(function ($q) {
                            $q->whereHas('type', function ($subQ) {
                                $subQ->where('type', 'contains');
                            })
                            ->whereHas('parent', function ($subQ) {
                                $subQ->where('type_id', 'album');
                            });
                        });
                    },
                    'child.connectionsAsObject.parent:id,name,type_id',
                    'child.connectionsAsObject.type:type,forward_description',
                    'child.type:type_id,name'
                ])
                ->get();
        });
    }

    /**
     * Get all collections that contain this span
     */
    public function getContainingCollections()
    {
        $user = auth()->user();
        $cacheKey = "containing_collections_{$this->id}_" . ($user?->id ?? 'guest');
        return \Cache::remember($cacheKey, 604800, function () {
            return $this->connectionsAsObject()
                ->whereHas('type', function ($query) {
                    $query->where('type', 'contains');
                })
                ->whereHas('parent', function ($query) {
                    $query->where('type_id', 'collection')
                        ->where('access_level', 'public');
                })
                ->with(['parent:id,name,description,slug,owner_id,access_level'])
                ->get()
                ->pluck('parent');
        });
    }

    /**
     * Drop every viewer's cached copy of this collection's contents.
     */
    public function clearCollectionContentsCaches(): void
    {
        if (! $this->isCollection()) {
            return;
        }

        ViewerCache::forget("collection_contents_{$this->id}", ViewerCache::everyViewerId());
    }

    /**
     * Clear collection-related caches
     */
    public function clearCollectionCaches(Span $item): void
    {
        $viewerIds = ViewerCache::everyViewerId();
        ViewerCache::forget("collection_contents_{$this->id}", $viewerIds);
        ViewerCache::forget("containing_collections_{$item->id}", $viewerIds);
        \Cache::forget("contains_item_{$this->id}_{$item->id}");
    }

    /**
     * Check if this span is public
     */
    public function isPublic(): bool
    {
        return $this->access_level === 'public';
    }

    /**
     * Check if this span is private
     */
    public function isPrivate(): bool
    {
        return $this->access_level === 'private';
    }

    /**
     * Check if this span is shared/group access
     */
    public function isShared(): bool
    {
        return $this->access_level === 'shared' || $this->access_level === 'group';
    }

    /**
     * Get effective permissions for this span
     */
    public function getEffectivePermissions(): array
    {
        if ($this->permission_mode === 'inherit' && $this->parent) {
            return $this->parent->getEffectivePermissions();
        }

        // For now, return basic permissions based on access level
        $permissions = [
            'owner_read' => true,
            'owner_write' => true,
            'owner_execute' => true,
            'group_read' => $this->access_level === 'shared' || $this->access_level === 'public',
            'group_write' => $this->access_level === 'shared',
            'group_execute' => $this->access_level === 'shared',
            'others_read' => $this->access_level === 'public',
            'others_write' => false,
            'others_execute' => false,
        ];

        return $permissions;
    }

    /**
     * Get a human-readable string representation of permissions
     */
    public function getPermissionsString(): string
    {
        $permissions = $this->getEffectivePermissions();
        
        $parts = [];
        if ($permissions['owner_read']) $parts[] = 'owner:r';
        if ($permissions['owner_write']) $parts[] = 'owner:w';
        if ($permissions['owner_execute']) $parts[] = 'owner:x';
        if ($permissions['group_read']) $parts[] = 'group:r';
        if ($permissions['group_write']) $parts[] = 'group:w';
        if ($permissions['group_execute']) $parts[] = 'group:x';
        if ($permissions['others_read']) $parts[] = 'others:r';
        if ($permissions['others_write']) $parts[] = 'others:w';
        if ($permissions['others_execute']) $parts[] = 'others:x';

        return implode(', ', $parts) ?: 'no permissions';
    }

    /**
     * Set this span to use its own permissions
     */
    public function useOwnPermissions(?int $permissions = null): void
    {
        $this->permission_mode = 'own';
        
        if ($permissions !== null) {
            // Convert numeric permissions to access level
            if ($permissions & 0004) { // others read
                $this->access_level = 'public';
            } elseif ($permissions & 0040) { // group read
                $this->access_level = 'shared';
            } else {
                $this->access_level = 'private';
            }
        }
        
        $this->save();
    }

    /**
     * Set this span to inherit permissions from its parent
     */
    public function inheritPermissions(): void
    {
        if (!$this->parent_id) {
            throw new \InvalidArgumentException('Cannot inherit permissions without a parent');
        }
        
        $this->permission_mode = 'inherit';
        $this->save();
    }

    /**
     * Make this span public
     */
    public function makePublic(): void
    {
        $this->access_level = 'public';
        $this->save();
        
        // Clear all timeline caches since access level has changed
        $this->clearAllTimelineCaches();
    }

    /**
     * Grant permission to a user for this span
     */
    public function grantPermission(User $user, string $permissionType): void
    {
        // Remove any existing permissions for this user on this span
        $this->spanPermissions()
            ->where('user_id', $user->id)
            ->delete();

        // Create new permission
        $this->spanPermissions()->create([
            'user_id' => $user->id,
            'permission_type' => $permissionType
        ]);

        // Clear all timeline caches since access permissions have changed
        $this->clearAllTimelineCaches();
    }

    /**
     * Grant permission to a group for this span
     */
    public function grantGroupPermission(Group $group, string $permissionType): void
    {
        // Remove any existing permission of this type for this group
        $this->spanPermissions()
            ->where('group_id', $group->id)
            ->where('permission_type', $permissionType)
            ->delete();

        // Create new permission
        $this->spanPermissions()->create([
            'group_id' => $group->id,
            'permission_type' => $permissionType
        ]);

        // Update access level to shared since the span is now accessible to group members
        if ($this->access_level === 'private') {
            $this->access_level = 'shared';
            $this->save();
        }

        // Clear all timeline caches since access permissions have changed
        $this->clearAllTimelineCaches();
    }

    /**
     * Revoke permission from a user for this span
     */
    public function revokePermission(User $user, string $permissionType): void
    {
        $this->spanPermissions()
            ->where('user_id', $user->id)
            ->where('permission_type', $permissionType)
            ->delete();

        // Clear all timeline caches since access permissions have changed
        $this->clearAllTimelineCaches();
    }

    /**
     * Revoke permission from a group for this span
     */
    public function revokeGroupPermission(Group $group, string $permissionType): void
    {
        $this->spanPermissions()
            ->where('group_id', $group->id)
            ->where('permission_type', $permissionType)
            ->delete();

        // Clear all timeline caches since access permissions have changed
        $this->clearAllTimelineCaches();
    }

    /**
     * Get reserved route names that cannot be used as span slugs
     */
    private static function getReservedRouteNames(): array
    {
        return app(\App\Services\RouteReservationService::class)->getReservedRouteNames();
    }

    /**
     * Get the expanded start date as a Carbon object (based on precision)
     */
    public function getExpandedStartDate(): ?\Carbon\Carbon
    {
        if (!$this->start_year) return null;
        $year = $this->start_year;
        $month = $this->start_month ?? 1;
        $day = $this->start_day ?? 1;
        return \Carbon\Carbon::create($year, $month, $day, 0, 0, 0);
    }

    /**
     * Get the expanded end date as a Carbon object (based on precision)
     * If no end date, returns null (ongoing)
     */
    public function getExpandedEndDate(): ?\Carbon\Carbon
    {
        if (!$this->end_year) return null;
        $year = $this->end_year;
        $month = $this->end_month ?? 12;
        // If month precision, use last day of month
        if ($this->end_month && !$this->end_day) {
            $day = \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->day;
        } else {
            $day = $this->end_day ?? 31;
        }
        return \Carbon\Carbon::create($year, $month, $day, 23, 59, 59);
    }

    /**
     * Whether this span's life covers the given date.
     * A missing end date means the span was still open on that date.
     */
    public function wasAliveOn(\Carbon\Carbon $date): bool
    {
        $born = $this->getExpandedStartDate();
        if ($born === null || $born->copy()->startOfDay()->gt($date->copy()->startOfDay())) {
            return false;
        }

        $died = $this->getExpandedEndDate();
        if ($died !== null && $died->lt($date->copy()->startOfDay())) {
            return false;
        }

        return true;
    }

    /**
     * Completed years of age at a date. Null when the birth year or the date
     * year is missing, the span had not started, or it had already ended.
     * Month and day refine the year count only when both dates have them.
     */
    public function ageInYearsOn(?int $year, ?int $month = null, ?int $day = null): ?int
    {
        if (!$this->start_year || !$year || $year < (int) $this->start_year) {
            return null;
        }

        if ($this->end_year !== null && $year > (int) $this->end_year) {
            return null;
        }

        $birthIsComplete = $this->start_month && $this->start_day;
        $dateIsComplete = $month && $day;

        if ($birthIsComplete && $dateIsComplete) {
            $born = \Carbon\Carbon::create($this->start_year, $this->start_month, $this->start_day)->startOfDay();
            $on = \Carbon\Carbon::create($year, $month, $day)->startOfDay();
            if ($on->lt($born)) {
                return null;
            }

            if ($this->end_year && $this->end_month && $this->end_day) {
                $ended = \Carbon\Carbon::create($this->end_year, $this->end_month, $this->end_day)->startOfDay();
                if ($on->gt($ended)) {
                    return null;
                }
            }

            return \App\Helpers\DateDurationCalculator::calculateDuration(
                (object) [
                    'year' => (int) $this->start_year,
                    'month' => (int) $this->start_month,
                    'day' => (int) $this->start_day,
                ],
                (object) [
                    'year' => $year,
                    'month' => $month,
                    'day' => $day,
                ],
            )['years'];
        }

        return $year - (int) $this->start_year;
    }

    /**
     * "34 years old", or null when ageInYearsOn() cannot tell.
     */
    public function ageOnLabel(?int $year, ?int $month = null, ?int $day = null): ?string
    {
        $age = $this->ageInYearsOn($year, $month, $day);
        if ($age === null) {
            return null;
        }

        if ($age === 0) {
            return 'under a year old';
        }

        return $age.' '.($age === 1 ? 'year' : 'years').' old';
    }

    /**
     * Age across a connection period, for the education and work cards.
     * A range is "18 – 28 years old". One date, or the same age at both ends, uses ageOnLabel().
     */
    public function ageDuringLabel(?self $period): ?string
    {
        if ($period === null) {
            return null;
        }

        $startLabel = $this->ageOnLabel($period->start_year, $period->start_month, $period->start_day);
        $endLabel = $this->ageOnLabel($period->end_year, $period->end_month, $period->end_day);

        if ($startLabel === null) {
            return $endLabel;
        }

        if ($endLabel === null || $startLabel === $endLabel) {
            return $startLabel;
        }

        $startAge = $this->ageInYearsOn($period->start_year, $period->start_month, $period->start_day);
        $endAge = $this->ageInYearsOn($period->end_year, $period->end_month, $period->end_day);

        if ($startAge > 0 && $endAge > 0) {
            return $startAge.' – '.$endAge.' years old';
        }

        return $startLabel.' – '.$endLabel;
    }

    /**
     * Get the expanded start date range (for precision-aware comparison)
     */
    public function getStartDateRange(): array
    {
        if (!$this->start_year) return [null, null];
        $year = $this->start_year;
        $month = $this->start_month;
        $day = $this->start_day;
        if ($this->start_precision === 'year' || (!$month && !$day)) {
            // Whole year
            return [
                \Carbon\Carbon::create($year, 1, 1, 0, 0, 0),
                \Carbon\Carbon::create($year, 12, 31, 23, 59, 59)
            ];
        } elseif ($this->start_precision === 'month' || (!$day)) {
            // Whole month
            return [
                \Carbon\Carbon::create($year, $month, 1, 0, 0, 0),
                \Carbon\Carbon::create($year, $month, \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->day, 23, 59, 59)
            ];
        } else {
            // Exact day
            return [
                \Carbon\Carbon::create($year, $month, $day, 0, 0, 0),
                \Carbon\Carbon::create($year, $month, $day, 23, 59, 59)
            ];
        }
    }

    /**
     * Get the expanded end date range (for precision-aware comparison)
     */
    public function getEndDateRange(): array
    {
        if (!$this->end_year) return [null, null];
        $year = $this->end_year;
        $month = $this->end_month;
        $day = $this->end_day;
        if ($this->end_precision === 'year' || (!$month && !$day)) {
            // Whole year
            return [
                \Carbon\Carbon::create($year, 1, 1, 0, 0, 0),
                \Carbon\Carbon::create($year, 12, 31, 23, 59, 59)
            ];
        } elseif ($this->end_precision === 'month' || (!$day)) {
            // Whole month
            return [
                \Carbon\Carbon::create($year, $month, 1, 0, 0, 0),
                \Carbon\Carbon::create($year, $month, \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->day, 23, 59, 59)
            ];
        } else {
            // Exact day
            return [
                \Carbon\Carbon::create($year, $month, $day, 0, 0, 0),
                \Carbon\Carbon::create($year, $month, $day, 23, 59, 59)
            ];
        }
    }

    public function toTemporalDatePayload(string $prefix): ?array
    {
        $year = $this->{$prefix . '_year'};
        if ($year === null) {
            return null;
        }

        return [
            'year' => $year,
            'month' => $this->{$prefix . '_month'},
            'day' => $this->{$prefix . '_day'},
            'precision' => $this->{$prefix . '_precision'} ?? $this->inferPrecisionLevel(
                $this->{$prefix . '_year'},
                $this->{$prefix . '_month'},
                $this->{$prefix . '_day'}
            ),
        ];
    }

    public function getTemporalStateAtDateParts(?int $year, ?int $month, ?int $day): array
    {
        if ($year === null || $month === null || $day === null) {
            return [
                'status' => $this->end_year === null ? 'active' : 'ended',
                'starts' => null,
                'ended' => $this->end_year === null ? null : $this->formatTemporalDateString('end'),
            ];
        }

        $target = [$year, $month, $day];

        if ($this->type_id === 'connection' && empty($this->start_year) && empty($this->end_year)) {
            $connection = Connection::query()->where('connection_span_id', $this->id)->first();
            $echolocationActive = $connection?->echolocationActiveAt(
                \Carbon\Carbon::createFromDate($year, $month, $day)
            );
            if ($echolocationActive !== null) {
                return [
                    'status' => $echolocationActive ? 'active' : 'ended',
                    'starts' => null,
                    'ended' => null,
                ];
            }
        }

        $startRange = $this->dateRangeForPrefix('start');
        $endRange = $this->dateRangeForPrefix('end');

        if ($startRange !== null && $this->compareDateTuple($target, $startRange[0]) < 0) {
            return [
                'status' => 'not-yet',
                'starts' => $this->formatTemporalDateString('start'),
                'ended' => null,
            ];
        }

        if ($endRange !== null && $this->compareDateTuple($target, $endRange[1]) > 0) {
            return [
                'status' => 'ended',
                'starts' => null,
                'ended' => $this->formatTemporalDateString('end'),
            ];
        }

        return [
            'status' => 'active',
            'starts' => null,
            'ended' => null,
        ];
    }

    public function isKnownByDateParts(int $year, int $month, int $day): bool
    {
        if ($this->created_at === null) {
            return true;
        }

        $created = [
            (int) $this->created_at->format('Y'),
            (int) $this->created_at->format('m'),
            (int) $this->created_at->format('d'),
        ];

        return $this->compareDateTuple([$year, $month, $day], $created) >= 0;
    }

    private function dateRangeForPrefix(string $prefix): ?array
    {
        $year = $this->{$prefix . '_year'};
        if ($year === null) {
            return null;
        }

        $month = $this->{$prefix . '_month'};
        $day = $this->{$prefix . '_day'};
        $precision = $this->{$prefix . '_precision'} ?? $this->inferPrecisionLevel($year, $month, $day);

        if ($precision === 'day' && $month !== null && $day !== null) {
            return [[$year, $month, $day], [$year, $month, $day]];
        }

        if ($precision === 'month' && $month !== null) {
            return [[$year, $month, 1], [$year, $month, $this->daysInMonth($year, $month)]];
        }

        return [[$year, 1, 1], [$year, 12, 31]];
    }

    private function formatTemporalDateString(string $prefix): ?string
    {
        $year = $this->{$prefix . '_year'};
        if ($year === null) {
            return null;
        }

        $month = $this->{$prefix . '_month'} ?? 1;
        $day = $this->{$prefix . '_day'} ?? 1;

        return sprintf('%d-%02d-%02d', $year, $month, $day);
    }

    private function compareDateTuple(array $left, array $right): int
    {
        foreach ([0, 1, 2] as $index) {
            if ($left[$index] < $right[$index]) {
                return -1;
            }
            if ($left[$index] > $right[$index]) {
                return 1;
            }
        }

        return 0;
    }

    private function daysInMonth(int $year, int $month): int
    {
        if (in_array($month, [1, 3, 5, 7, 8, 10, 12], true)) {
            return 31;
        }
        if (in_array($month, [4, 6, 9, 11], true)) {
            return 30;
        }

        if ($year % 400 === 0) {
            return 29;
        }
        if ($year % 100 === 0) {
            return 28;
        }

        return $year % 4 === 0 ? 29 : 28;
    }

    /**
     * Get all subtypes for a given span type with counts
     * 
     * @param string $type The span type ID
     * @return \Illuminate\Support\Collection Collection of objects with subtype and count properties
     */
    public static function getSubtypesForType(string $type): \Illuminate\Support\Collection
    {
        return collect(\Illuminate\Support\Facades\DB::select("
            SELECT DISTINCT TRIM(metadata->>'subtype') AS subtype, COUNT(*) as count 
            FROM spans 
            WHERE type_id = ? 
            AND metadata->>'subtype' IS NOT NULL 
            AND TRIM(metadata->>'subtype') != '' 
            GROUP BY TRIM(metadata->>'subtype') 
            ORDER BY subtype
        ", [$type]));
    }

    /**
     * Check if this person is a public figure
     */
    public function isPublicFigure(): bool
    {
        return $this->type_id === 'person' && $this->getMeta('subtype') === 'public_figure';
    }

    /**
     * Check if this person is a private individual
     */
    public function isPrivateIndividual(): bool
    {
        return $this->type_id === 'person' && $this->getMeta('subtype') === 'private_individual';
    }

    /**
     * Magic spanner reads this person's notes. Public figures use Wikipedia instead.
     * A person with no subtype is treated as a private individual, which is the schema default.
     */
    public function offersNotesMagicSpanner(): bool
    {
        return $this->type_id === 'person' && !$this->isPublicFigure();
    }

    /**
     * Private individuals, and connections that include one, are not looked up on Wikipedia.
     */
    public function offersWikipediaDescriptionImport(?Connection $connection = null): bool
    {
        if ($this->isPrivateIndividual()) {
            return false;
        }

        if ($this->type_id !== 'connection') {
            return true;
        }

        if (! $connection || $connection->connection_span_id !== $this->id) {
            $connection = Connection::query()
                ->where('connection_span_id', $this->id)
                ->with(['parent', 'child'])
                ->first();
        } else {
            $connection->loadMissing(['parent', 'child']);
        }

        if (! $connection) {
            return true;
        }

        return ! (
            ($connection->parent && $connection->parent->isPrivateIndividual())
            || ($connection->child && $connection->child->isPrivateIndividual())
        );
    }

    /**
     * Get the person subtype (public_figure or private_individual)
     */
    public function getPersonSubtype(): ?string
    {
        if ($this->type_id !== 'person') {
            return null;
        }
        return $this->getMeta('subtype');
    }

    /**
     * Set the person subtype
     */
    public function setPersonSubtype(string $subtype): self
    {
        if ($this->type_id !== 'person') {
            throw new \InvalidArgumentException('Can only set person subtype on person spans');
        }
        
        if (!in_array($subtype, ['public_figure', 'private_individual'])) {
            throw new \InvalidArgumentException('Person subtype must be public_figure or private_individual');
        }
        
        $this->setMeta('subtype', $subtype);
        return $this;
    }

    /**
     * Scope to get only public figures
     */
    public function scopePublicFigures($query)
    {
        return $query->where('type_id', 'person')
                    ->whereJsonContains('metadata->subtype', 'public_figure');
    }

    /**
     * Scope to get only private individuals
     */
    public function scopePrivateIndividuals($query)
    {
        return $query->where('type_id', 'person')
                    ->whereJsonContains('metadata->subtype', 'private_individual');
    }
}