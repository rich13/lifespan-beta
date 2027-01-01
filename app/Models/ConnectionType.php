<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * Represents a type of connection between spans
 * 
 * @property string $type Type identifier (primary key)
 * @property string $forward_predicate Predicate describing the forward relationship
 * @property string $forward_description Description of the forward relationship
 * @property string $inverse_predicate Predicate describing the inverse relationship
 * @property string $inverse_description Description of the inverse relationship
 * @property string $constraint_type The temporal constraint type ('single' or 'non_overlapping')
 * @property \Carbon\Carbon $created_at When the connection type was created
 * @property \Carbon\Carbon $updated_at When the connection type was last updated
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Connection> $connections Connections of this type
 */
class ConnectionType extends Model
{
    use HasFactory;

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'type';

    /**
     * The "type" of the primary key.
     *
     * @var string
     */
    protected $keyType = 'string';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<string>
     */
    protected $fillable = [
        'type',
        'forward_predicate',
        'forward_description',
        'inverse_predicate',
        'inverse_description',
        'constraint_type',
        'allowed_span_types'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'allowed_span_types' => 'array'
    ];

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'type';
    }

    /**
     * Get all connections of this type
     *
     * @return HasMany<Connection>
     */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class, 'type_id', 'type');
    }

    /**
     * Get the predicate for a given direction.
     */
    public function getPredicate(bool $inverse = false): string
    {
        return $inverse ? $this->inverse_predicate : $this->forward_predicate;
    }

    /**
     * Get the description for a given direction.
     */
    public function getDescription(bool $inverse = false): string
    {
        return $inverse ? $this->inverse_description : $this->forward_description;
    }

    /**
     * Get an example sentence using this connection type.
     */
    public function getExample(bool $inverse = false): string
    {
        $predicate = $inverse ? $this->inverse_predicate : $this->forward_predicate;
        $subject = 'Subject';
        $object = 'Object';

        return $inverse
            ? "$object $predicate $subject"
            : "$subject $predicate $object";
    }

    /**
     * Get the allowed subject types for this connection type.
     */
    public function getAllowedSubjectTypes(): array
    {
        return $this->allowed_span_types['parent'] ?? [];
    }

    /**
     * Get the allowed object types for this connection type.
     */
    public function getAllowedObjectTypes(): array
    {
        return $this->allowed_span_types['child'] ?? [];
    }

    /**
     * Check if a span type is allowed for a given direction
     */
    public function isSpanTypeAllowed(string $spanType, string $direction): bool
    {
        if (!isset($this->allowed_span_types[$direction])) {
            return false;
        }

        return in_array($spanType, $this->allowed_span_types[$direction]);
    }

    /**
     * Type and subtype. A missing subtype list means every subtype of that type.
     * A listed type with no subtype supplied is refused.
     */
    public function allowsTypeAndSubtype(string $spanType, ?string $subtype, string $direction): bool
    {
        if (!$this->isSpanTypeAllowed($spanType, $direction)) {
            return false;
        }

        $allowed = $this->allowedSubtypes($spanType, $direction);
        if ($allowed === null) {
            return true;
        }

        return is_string($subtype) && $subtype !== '' && in_array($subtype, $allowed, true);
    }

    public function allowsSpan(Span $span, string $direction): bool
    {
        return $this->allowsTypeAndSubtype($span->type_id, $span->subtype, $direction);
    }

    /**
     * Subject types that may feature any object type.
     * The ordinary child list still applies to every other subject.
     *
     * @return list<string>
     */
    public function unrestrictedChildParentTypes(): array
    {
        $types = $this->allowed_span_types['unrestricted_child_parents'] ?? [];
        if (!is_array($types)) {
            return [];
        }

        return array_values(array_filter($types, 'is_string'));
    }

    /**
     * Explicit subject/object pairs. Empty when the parent and child lists are a product.
     *
     * @return list<array{parent: string, child: string}>
     */
    public function allowedPairs(): array
    {
        $pairs = $this->allowed_span_types['pairs'] ?? [];
        if (!is_array($pairs)) {
            return [];
        }

        $normalised = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !is_string($pair['parent'] ?? null) || !is_string($pair['child'] ?? null)) {
                continue;
            }
            $normalised[] = [
                'parent' => $pair['parent'],
                'child' => $pair['child'],
            ];
        }

        return $normalised;
    }

    public function pairIsAllowed(string $parentType, string $childType): bool
    {
        $pairs = $this->allowedPairs();
        if ($pairs === []) {
            return true;
        }

        foreach ($pairs as $pair) {
            if ($pair['parent'] === $parentType && $pair['child'] === $childType) {
                return true;
            }
        }

        return false;
    }

    /**
     * Object types this subject may connect to. The child list when no pairs are set.
     *
     * @return list<string>
     */
    public function objectTypesForSubject(string $subjectType): array
    {
        $pairs = $this->allowedPairs();
        if ($pairs === []) {
            return $this->getAllowedObjectTypes();
        }

        $types = [];
        foreach ($pairs as $pair) {
            if ($pair['parent'] === $subjectType) {
                $types[] = $pair['child'];
            }
        }

        $types = array_values(array_unique($types));
        sort($types);

        return $types;
    }

    /**
     * Subject types that may connect to this object. The parent list when no pairs are set.
     *
     * @return list<string>
     */
    public function subjectTypesForObject(string $objectType): array
    {
        $pairs = $this->allowedPairs();
        if ($pairs === []) {
            return $this->getAllowedSubjectTypes();
        }

        $types = [];
        foreach ($pairs as $pair) {
            if ($pair['child'] === $objectType) {
                $types[] = $pair['parent'];
            }
        }

        $types = array_values(array_unique($types));
        sort($types);

        return $types;
    }

    /**
     * Whether this pair is allowed. A listed unrestricted subject may take any object type.
     */
    public function allowsConnection(Span $parent, Span $child): bool
    {
        if (!$this->allowsSpan($parent, 'parent')) {
            return false;
        }

        if (in_array($parent->type_id, $this->unrestrictedChildParentTypes(), true)) {
            return true;
        }

        if (!$this->allowsSpan($child, 'child')) {
            return false;
        }

        return $this->pairIsAllowed($parent->type_id, $child->type_id);
    }

    public function connectionRejectionMessage(Span $parent, Span $child): string
    {
        if (!$this->allowsSpan($parent, 'parent')) {
            return $this->rejectionMessage($parent, 'parent');
        }

        if (!$this->allowsSpan($child, 'child')) {
            return $this->rejectionMessage($child, 'child');
        }

        if (!$this->pairIsAllowed($parent->type_id, $child->type_id)) {
            return $parent->name . ' cannot ' . $this->forward_predicate . ' ' . $child->name
                . ': ' . $this->type . ' does not allow a ' . $parent->type_id
                . ' as the subject of a ' . $child->type_id . '.';
        }

        return $this->rejectionMessage($child, 'child');
    }

    /**
     * Whether the add-connection picker should offer this type for a span.
     * Reverse mode includes types whose subject may feature any object.
     */
    public function appliesToSpanType(string $spanType, ?string $subtype, string $direction): bool
    {
        if ($this->allowsTypeAndSubtype($spanType, $subtype, $direction)) {
            return true;
        }

        return $direction === 'child' && $this->unrestrictedChildParentTypes() !== [];
    }

    /**
     * Null means the span type has no subtype restriction in this direction.
     *
     * @return list<string>|null
     */
    public function allowedSubtypes(string $spanType, string $direction): ?array
    {
        $rules = $this->allowed_span_types[$direction . '_subtypes'] ?? null;
        if (!is_array($rules) || !array_key_exists($spanType, $rules) || !is_array($rules[$spanType])) {
            return null;
        }

        return array_values(array_filter($rules[$spanType], 'is_string'));
    }

    public function rejectionMessage(Span $span, string $direction): string
    {
        $role = $direction === 'parent' ? 'subject' : 'object';
        if (!$this->isSpanTypeAllowed($span->type_id, $direction)) {
            $allowed = $this->getAllowedSpanTypes($direction);

            return $span->name . ' is ' . $this->article($span->type_id) . ' ' . $span->type_id
                . ', and the ' . $role . ' of ' . $this->type
                . ' must be one of: ' . ($allowed === [] ? 'nothing' : implode(', ', $allowed)) . '.';
        }

        $subtypes = $this->allowedSubtypes($span->type_id, $direction) ?? [];
        $current = $span->subtype ?: 'none';

        return $span->name . ' has subtype ' . $current . ', and ' . $this->article($span->type_id) . ' ' . $span->type_id
            . ' ' . $role . ' of ' . $this->type . ' must have subtype ' . implode(', ', $subtypes) . '.';
    }

    private function article(string $word): string
    {
        return preg_match('/^[aeiou]/i', $word) === 1 ? 'an' : 'a';
    }

    /**
     * Sentence for a schema brief. Empty when this type is unrestricted.
     */
    public function subtypeRuleSentence(string $spanType, string $direction, string $subject): string
    {
        $allowed = $this->allowedSubtypes($spanType, $direction);
        if ($allowed === null || $allowed === []) {
            return '';
        }

        return $subject . ' must have subtype ' . implode(', ', $allowed) . '.';
    }

    /**
     * Refuse a save that would leave an existing connection outside its rule.
     */
    public static function assertSpanStillMatchesConnections(Span $span): void
    {
        if (!$span->exists || (!$span->isDirty('metadata') && !$span->isDirty('type_id'))) {
            return;
        }

        $connections = Connection::query()
            ->where(function ($query) use ($span) {
                $query->where('parent_id', $span->id)
                    ->orWhere('child_id', $span->id);
            })
            ->with(['type', 'parent', 'child'])
            ->get();

        $before = self::spanBeforeUpdate($span);

        foreach ($connections as $connection) {
            $type = $connection->type;
            if (!$type instanceof self) {
                continue;
            }

            $parent = $connection->parent_id === $span->id ? $span : $connection->parent;
            $child = $connection->child_id === $span->id ? $span : $connection->child;
            if ($parent && $child && $type->allowsConnection($parent, $child)) {
                continue;
            }

            $beforeParent = $connection->parent_id === $span->id ? $before : $connection->parent;
            $beforeChild = $connection->child_id === $span->id ? $before : $connection->child;
            if ($beforeParent && $beforeChild && !$type->allowsConnection($beforeParent, $beforeChild)) {
                continue;
            }

            $other = $connection->parent_id === $span->id ? $connection->child : $connection->parent;
            $otherName = $other?->name ?? 'another span';

            throw ValidationException::withMessages([
                'metadata.subtype' => $span->name . ' must keep a subtype that allows the '
                    . $type->type . ' connection with ' . $otherName . '.',
            ]);
        }
    }

    private static function spanBeforeUpdate(Span $span): Span
    {
        $before = clone $span;
        $before->type_id = $span->getOriginal('type_id');
        $before->metadata = $span->getOriginal('metadata');

        return $before;
    }

    /**
     * Get allowed span types for a given direction
     */
    public function getAllowedSpanTypes(string $direction): array
    {
        return $this->allowed_span_types[$direction] ?? [];
    }
} 