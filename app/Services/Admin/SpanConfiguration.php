<?php

namespace App\Services\Admin;

use App\Models\ConnectionType;
use App\Models\SpanType;
use App\Support\SpanTypeColours;
use Illuminate\Support\Collection;

/**
 * Span types with the connection types each one can take, in both directions.
 */
class SpanConfiguration
{
    /**
     * @return array{span_types: list<array<string, mixed>>}
     */
    public function build(): array
    {
        $spanTypes = SpanType::query()
            ->withCount('spans')
            ->orderBy('name')
            ->get();

        $connectionTypes = ConnectionType::query()
            ->withCount('connections')
            ->orderBy('forward_predicate')
            ->get();

        $knownIds = $spanTypes->pluck('type_id')->all();
        $names = $spanTypes->pluck('name', 'type_id');

        $cards = [];
        foreach ($spanTypes as $index => $spanType) {
            $cards[] = $this->card($spanType, $connectionTypes, $knownIds, $names, $index);
        }

        return [
            'span_types' => $cards,
        ];
    }

    /**
     * @param  Collection<int, ConnectionType>  $connectionTypes
     * @param  list<string>  $knownIds
     * @param  Collection<string, string>  $names
     * @return array<string, mixed>
     */
    private function card(
        SpanType $spanType,
        Collection $connectionTypes,
        array $knownIds,
        Collection $names,
        int $index
    ): array {
        $metadata = is_array($spanType->metadata) ? $spanType->metadata : [];
        $schema = is_array($metadata['schema'] ?? null) ? $metadata['schema'] : [];
        $requiredFields = is_array($metadata['required_fields'] ?? null) ? $metadata['required_fields'] : [];

        $asSubject = [];
        $asObject = [];

        foreach ($connectionTypes as $connectionType) {
            if ($this->canBeSubject($connectionType, $spanType->type_id, $knownIds)) {
                $asSubject[] = $this->connectionSummary(
                    $connectionType,
                    $spanType->type_id,
                    'parent',
                    $knownIds,
                    $names
                );
            }

            if ($this->canBeObject($connectionType, $spanType->type_id, $knownIds)) {
                $asObject[] = $this->connectionSummary(
                    $connectionType,
                    $spanType->type_id,
                    'child',
                    $knownIds,
                    $names
                );
            }
        }

        return [
            'id' => $spanType->type_id,
            'name' => $spanType->name,
            'description' => $spanType->description,
            'spans_count' => (int) $spanType->spans_count,
            'timeless' => (bool) ($metadata['timeless'] ?? false),
            'colour' => SpanTypeColours::forType($spanType->type_id, $index),
            'schema_fields' => $this->schemaFields($schema),
            'subtypes' => $spanType->getSubtypeOptions(),
            'required_fields' => array_values(array_filter($requiredFields, 'is_string')),
            'show_url' => route('admin.span-types.show', $spanType),
            'edit_url' => route('admin.span-types.edit', $spanType),
            'as_subject' => $asSubject,
            'as_object' => $asObject,
        ];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<array{name: string, label: string, type: string, component: string, help: string, required: bool, default: string|null, options: list<string>}>
     */
    private function schemaFields(array $schema): array
    {
        $fields = [];

        foreach ($schema as $name => $fieldSchema) {
            $fieldSchema = is_array($fieldSchema) ? $fieldSchema : [];
            $options = [];
            foreach ($fieldSchema['options'] ?? [] as $option) {
                if (is_string($option) || is_numeric($option)) {
                    $options[] = (string) $option;
                } elseif (is_array($option) && isset($option['value']) && (is_string($option['value']) || is_numeric($option['value']))) {
                    $options[] = (string) $option['value'];
                }
            }

            $default = $fieldSchema['default'] ?? null;

            $fields[] = [
                'name' => (string) $name,
                'label' => (string) ($fieldSchema['label'] ?? $name),
                'type' => (string) ($fieldSchema['type'] ?? 'text'),
                'component' => (string) ($fieldSchema['component'] ?? ''),
                'help' => (string) ($fieldSchema['help'] ?? ''),
                'required' => (bool) ($fieldSchema['required'] ?? false),
                'default' => is_string($default) || is_numeric($default) ? (string) $default : null,
                'options' => $options,
            ];
        }

        return $fields;
    }

    /**
     * @param  list<string>  $knownIds
     */
    private function canBeSubject(ConnectionType $connectionType, string $spanTypeId, array $knownIds): bool
    {
        return $this->typeIsListed($connectionType->getAllowedSubjectTypes(), $spanTypeId, $knownIds);
    }

    /**
     * @param  list<string>  $knownIds
     */
    private function canBeObject(ConnectionType $connectionType, string $spanTypeId, array $knownIds): bool
    {
        if ($this->typeIsListed($connectionType->getAllowedObjectTypes(), $spanTypeId, $knownIds)) {
            return true;
        }

        return $connectionType->unrestrictedChildParentTypes() !== [];
    }

    /**
     * @param  list<string>  $allowed
     * @param  list<string>  $knownIds
     */
    private function typeIsListed(array $allowed, string $spanTypeId, array $knownIds): bool
    {
        if (in_array('*', $allowed, true)) {
            return in_array($spanTypeId, $knownIds, true);
        }

        return in_array($spanTypeId, $allowed, true);
    }

    /**
     * @param  list<string>  $knownIds
     * @param  Collection<string, string>  $names
     * @return array<string, mixed>
     */
    private function connectionSummary(
        ConnectionType $connectionType,
        string $spanTypeId,
        string $direction,
        array $knownIds,
        Collection $names
    ): array {
        $asSubject = $direction === 'parent';
        $unrestrictedObjects = $asSubject
            && in_array($spanTypeId, $connectionType->unrestrictedChildParentTypes(), true);
        $listedAsObject = $this->typeIsListed(
            $connectionType->getAllowedObjectTypes(),
            $spanTypeId,
            $knownIds
        );
        $viaUnrestricted = ! $asSubject && ! $listedAsObject;

        if ($asSubject) {
            $counterpartIds = $unrestrictedObjects
                ? $knownIds
                : $this->expand($connectionType->objectTypesForSubject($spanTypeId), $knownIds);
        } elseif ($viaUnrestricted) {
            $counterpartIds = $connectionType->unrestrictedChildParentTypes();
        } else {
            $counterpartIds = $this->expand($connectionType->subjectTypesForObject($spanTypeId), $knownIds);
        }

        $notes = $this->subtypeNotes($connectionType, $spanTypeId, $direction);
        if ($unrestrictedObjects) {
            $notes[] = 'This type can connect to any span type.';
        }
        if ($viaUnrestricted) {
            $notes[] = 'A listed subject type can connect to any span type, including this one.';
        }

        return [
            'type' => $connectionType->type,
            'predicate' => $asSubject ? $connectionType->forward_predicate : $connectionType->inverse_predicate,
            'forward_predicate' => $connectionType->forward_predicate,
            'inverse_predicate' => $connectionType->inverse_predicate,
            'description' => $asSubject ? $connectionType->forward_description : $connectionType->inverse_description,
            'constraint' => $connectionType->constraint_type,
            'constraint_label' => $this->constraintLabel($connectionType->constraint_type),
            'counterpart_types' => $this->namedTypes($counterpartIds, $names),
            'unrestricted_counterparts' => $unrestrictedObjects,
            'notes' => $notes,
            'connections_count' => (int) $connectionType->connections_count,
            'url' => route('admin.connection-types.show', $connectionType),
        ];
    }

    /**
     * @return list<string>
     */
    private function subtypeNotes(ConnectionType $connectionType, string $spanTypeId, string $direction): array
    {
        $notes = [];
        $own = $connectionType->allowedSubtypes($spanTypeId, $direction);
        if ($own !== null && $own !== []) {
            $notes[] = 'This type must have subtype ' . implode(', ', $own) . '.';
        }

        $otherDirection = $direction === 'parent' ? 'child' : 'parent';
        $otherTypes = $otherDirection === 'parent'
            ? $connectionType->getAllowedSubjectTypes()
            : $connectionType->getAllowedObjectTypes();

        foreach ($otherTypes as $otherType) {
            if (! is_string($otherType) || $otherType === '*') {
                continue;
            }

            $subtypes = $connectionType->allowedSubtypes($otherType, $otherDirection);
            if ($subtypes === null || $subtypes === []) {
                continue;
            }

            $notes[] = ucfirst($otherType) . ' must have subtype ' . implode(', ', $subtypes) . '.';
        }

        return $notes;
    }

    /**
     * @param  list<string>  $typeIds
     * @param  list<string>  $knownIds
     * @return list<string>
     */
    private function expand(array $typeIds, array $knownIds): array
    {
        $expanded = [];
        foreach ($typeIds as $typeId) {
            if ($typeId === '*') {
                foreach ($knownIds as $knownId) {
                    $expanded[$knownId] = $knownId;
                }
                continue;
            }
            $expanded[$typeId] = $typeId;
        }

        return array_values($expanded);
    }

    /**
     * @param  list<string>  $typeIds
     * @param  Collection<string, string>  $names
     * @return list<array{id: string, name: string}>
     */
    private function namedTypes(array $typeIds, Collection $names): array
    {
        $named = [];
        foreach ($typeIds as $typeId) {
            $named[] = [
                'id' => $typeId,
                'name' => (string) ($names[$typeId] ?? $typeId),
            ];
        }

        usort($named, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $named;
    }

    private function constraintLabel(?string $constraint): string
    {
        return match ($constraint) {
            'single' => 'Single',
            'non_overlapping' => 'Non-overlapping',
            'timeless' => 'Timeless',
            default => $constraint ? ucfirst(str_replace('_', ' ', $constraint)) : 'None',
        };
    }
}
