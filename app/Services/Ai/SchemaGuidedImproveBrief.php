<?php

namespace App\Services\Ai;

use App\Models\ConnectionType;
use App\Models\SpanType;
use Illuminate\Support\Collection;

/**
 * System prompt for the schema-guided improver.
 *
 * The connection directions, metadata fields, and subtypes come from the
 * database at request time. The handwritten per-type prompts are not used.
 */
class SchemaGuidedImproveBrief
{
    /** @var list<string> */
    public const EXCLUDED_SPAN_TYPES = ['connection'];

    /** @var list<string> */
    private const HUB_SPAN_TYPES = [
        'person',
        'organisation',
        'place',
        'band',
        'thing',
        'event',
        'animal',
        'project',
        'journey',
    ];

    public static function supports(string $spanType): bool
    {
        if (in_array($spanType, self::EXCLUDED_SPAN_TYPES, true)) {
            return false;
        }

        return SpanType::query()->where('type_id', $spanType)->exists();
    }

    public function systemPrompt(string $spanType): string
    {
        $type = SpanType::query()->where('type_id', $spanType)->first();
        if (!$type instanceof SpanType || in_array($spanType, self::EXCLUDED_SPAN_TYPES, true)) {
            throw new \InvalidArgumentException("Span type '{$spanType}' cannot use schema-guided improvement.");
        }

        return $this->standingRules() . "\n\n" . $this->liveSchema($type);
    }

    /**
     * The connection and metadata section, read from the database for this request.
     */
    public function schemaFor(string $spanType): string
    {
        $type = SpanType::query()->where('type_id', $spanType)->first();
        if (!$type instanceof SpanType || in_array($spanType, self::EXCLUDED_SPAN_TYPES, true)) {
            throw new \InvalidArgumentException("Span type '{$spanType}' cannot use the live relationship schema.");
        }

        return $this->liveSchema($type);
    }

    private function standingRules(): string
    {
        return <<<'TEXT'
You improve an existing Lifespan YAML record. Use only publicly verifiable information from authoritative sources. If you cannot verify a fact, omit it. Accuracy comes first. Include every significant, publicly documented relationship that matches a connection group in the live schema.

If the existing record has metadata.subtype private_individual, do not look it up on public reference sites and do not add public biographical claims.

### HOW TO RESPOND

Return only the YAML. No markdown fences and no commentary.

- Keep the span's type. Preserve every existing id and connection_id.
- Top-level fields are: name, type, state, start, end, description, notes, metadata, sources, access_level.
- Do not change state.
- Quote dates as 'YYYY-MM-DD', else 'YYYY-MM', else 'YYYY'. Use end: null only when something is ongoing and the sources say so.
- start and end on the span itself are that span's own lifespan. start and end on a connection are the period of association, not the other span's birth, founding, release, or publication.
- sources is a list of quoted URLs.
- Each connection group is a YAML list. Each item needs name and type.
- Put a connected span's subtype under that item's metadata.subtype. Never put subtype next to the connection itself.
- A group named {connection_type}_incoming means the span you are writing is the object. Family is the exception: outgoing family is the children group, and incoming family is the parents group.
- Incoming groups are as important as outgoing groups. If this span is the object of a relationship, list the other party under the incoming group named in the schema.
- If a person, organisation, place, or other span is named as taking part, belonging, travelling, creating, holding a role, or otherwise related, write that as a connection. Do not leave a documented relationship only in the description.
- Acting in, presenting, or appearing in a film, series, episode, play, or similar work is features, not created. On a person, list those works under features_incoming. The work is the subject ("Interstellar features David Gyasi"). Use created only when they wrote, directed, produced, designed, or otherwise made the work.
- When sources give a role or position on a connection, put it in metadata.role.
- Omit albums, singles, EPs, and tracks. MusicBrainz imports a musician's discography. That is an import rule, not a span type.
TEXT;
    }

    private function liveSchema(SpanType $type): string
    {
        $connectionTypes = ConnectionType::query()->orderBy('type')->get();
        $sections = [
            '### LIVE SCHEMA',
            'This schema was read from Lifespan for this request. Do not invent span types, connection types, subtypes, or metadata fields.',
            '',
            '### THIS SPAN',
            '- type: ' . $type->type_id,
            '- name: ' . $type->name,
            '- description: ' . ($type->description !== '' ? $type->description : 'none'),
        ];

        if ($type->isTimeless()) {
            $sections[] = '- This span type is timeless. Do not invent start or end on the span itself. A connection period may still be dated.';
        } else {
            $sections[] = '- Date the span itself when sources support its own start and end.';
        }

        $sections[] = '';
        $sections[] = '### METADATA FIELDS';
        $fieldLines = $this->metadataFieldLines($type);
        if ($fieldLines === []) {
            $sections[] = 'No metadata fields are defined. Do not add metadata keys.';
        } else {
            array_push($sections, ...$fieldLines);
        }

        [$asSubject, $asObject, $partnerTypeIds] = $this->connectionSections($type, $connectionTypes);

        $sections[] = '';
        $sections[] = '### CONNECTIONS WHERE THIS SPAN IS THE SUBJECT';
        $sections[] = 'Write these under connections.{group}, without an _incoming suffix.';
        if ($asSubject === []) {
            $sections[] = 'None. Do not invent outgoing connections.';
        } else {
            array_push($sections, ...$asSubject);
        }

        $sections[] = '';
        $sections[] = '### CONNECTIONS WHERE THIS SPAN IS THE OBJECT';
        $sections[] = 'Write these under the incoming group named below. List the other party, who is the subject.';
        if ($asObject === []) {
            $sections[] = 'None. Do not invent incoming connections.';
        } else {
            array_push($sections, ...$asObject);
        }

        $sections[] = '';
        $sections[] = '### CONNECTION ITEM FIELDS';
        $sections[] = '- name, type, start, end. Preserve id and connection_id when they are already present.';
        $sections[] = '- metadata on the item is for the connected span, including subtype.';
        $sections[] = '- Connection-span fields other than the group name may also sit under metadata:';
        $connectionFields = $this->connectionSpanFieldLines();
        if ($connectionFields === []) {
            $sections[] = '- none';
        } else {
            array_push($sections, ...$connectionFields);
        }
        $sections[] = '- nested_connections, when a further link belongs to the connection record or to the other span. Each nested item is an object with type, target_name, target_type, and direction. Use a YAML list (a dash before each item). direction outgoing means the connected span is the subject of that nested connection.';
        $connectionRecordLinks = $this->connectionRecordLinks($connectionTypes);
        if ($connectionRecordLinks !== '') {
            $sections[] = '- ' . $connectionRecordLinks;
        }

        $sections[] = '';
        $sections[] = '### OTHER SPAN TYPES YOU MAY NAME';
        $spanTypes = SpanType::query()->orderBy('type_id')->get()->keyBy('type_id');
        $sections[] = 'A connection item\'s type must be one of: ' . $spanTypes->keys()->implode(', ') . '.';
        foreach ($partnerTypeIds as $partnerTypeId) {
            $partner = $spanTypes->get($partnerTypeId);
            if (!$partner instanceof SpanType || $partner->type_id === $type->type_id) {
                continue;
            }
            $line = '- ' . $partner->type_id . ': ' . $partner->description;
            $subtypes = $partner->getSubtypeOptions();
            if ($subtypes !== []) {
                $line .= ' Subtypes: ' . implode(', ', $subtypes) . '.';
            }
            $sections[] = $line;
        }

        return implode("\n", $sections);
    }

    /**
     * @return list<string>
     */
    private function metadataFieldLines(SpanType $type): array
    {
        $lines = [];
        foreach ($type->getMetadataSchema() as $field => $config) {
            if (!is_string($field) || !is_array($config)) {
                continue;
            }
            $lines[] = '- metadata.' . $field . ': ' . $this->describeField($config);
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function connectionSpanFieldLines(): array
    {
        $connectionType = SpanType::query()->where('type_id', 'connection')->first();
        if (!$connectionType instanceof SpanType) {
            return [];
        }

        $lines = [];
        foreach ($connectionType->getMetadataSchema() as $field => $config) {
            if ($field === 'connection_type' || !is_string($field) || !is_array($config)) {
                continue;
            }
            $lines[] = '- metadata.' . $field . ': ' . $this->describeField($config);
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function describeField(array $config): string
    {
        $parts = [(string) ($config['type'] ?? 'text')];
        if (!empty($config['label'])) {
            $parts[] = (string) $config['label'];
        }
        if (!empty($config['required'])) {
            $parts[] = 'required';
        }
        $options = $this->optionValues($config['options'] ?? null);
        if ($options !== []) {
            $parts[] = 'one of: ' . implode(', ', $options);
        }
        if (!empty($config['help'])) {
            $parts[] = (string) $config['help'];
        }

        return implode('; ', $parts);
    }

    /**
     * @return list<string>
     */
    private function optionValues(mixed $options): array
    {
        if (!is_array($options) || $options === []) {
            return [];
        }

        $values = [];
        foreach ($options as $option) {
            if (is_string($option) || is_numeric($option)) {
                $values[] = (string) $option;
                continue;
            }
            if (is_array($option) && isset($option['value'])) {
                $values[] = (string) $option['value'];
            }
        }

        return $values;
    }

    /**
     * @param Collection<int, ConnectionType> $connectionTypes
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private function connectionSections(SpanType $type, Collection $connectionTypes): array
    {
        $asSubject = [];
        $asObject = [];
        $partnerTypeIds = [];

        foreach ($connectionTypes as $connectionType) {
            $parents = $connectionType->subjectTypesForObject($type->type_id);
            $children = $connectionType->objectTypesForSubject($type->type_id);
            $isSubject = $children !== [] && in_array($type->type_id, $connectionType->getAllowedSubjectTypes(), true);
            $isObject = $parents !== [] && in_array($type->type_id, $connectionType->getAllowedObjectTypes(), true);

            if ($isSubject) {
                $asSubject[] = $this->subjectLine($connectionType, $type->type_id, $children, $connectionTypes);
                array_push($partnerTypeIds, ...$children);
            }
            if ($isObject) {
                $asObject[] = $this->objectLine($connectionType, $parents);
                array_push($partnerTypeIds, ...$parents);
            }
        }

        $partnerTypeIds = array_values(array_unique(array_filter($partnerTypeIds, 'is_string')));
        sort($asSubject);
        sort($asObject);
        sort($partnerTypeIds);

        return [$asSubject, $asObject, $partnerTypeIds];
    }

    /**
     * @param list<string> $objectTypes
     * @param Collection<int, ConnectionType> $connectionTypes
     */
    private function subjectLine(ConnectionType $connectionType, string $subjectType, array $objectTypes, Collection $connectionTypes): string
    {
        $group = $connectionType->type === 'family' ? 'children' : $connectionType->type;
        $others = $objectTypes === [] ? 'any span type' : implode(', ', $objectTypes);

        $line = '- connections.' . $group . ': "' . $connectionType->forward_predicate . '" (' . $connectionType->forward_description . '). The other span\'s type must be one of: ' . $others . '. Constraint: ' . $connectionType->constraint_type . '.';

        $ownRule = $connectionType->subtypeRuleSentence($subjectType, 'parent', 'This span');
        if ($ownRule !== '') {
            $line .= ' ' . $ownRule;
        }

        foreach ($objectTypes as $objectType) {
            $objectRule = $connectionType->subtypeRuleSentence($objectType, 'child', 'A ' . $objectType);
            if ($objectRule !== '') {
                $line .= ' ' . $objectRule;
            }
        }

        if ($objectTypes === ['geometry']) {
            $line .= ' Omit this group unless the existing YAML already has it. Do not invent coordinates.';
        }

        $nest = $this->nestHint($connectionType, $objectTypes, $connectionTypes);
        if ($nest !== '') {
            $line .= ' ' . $nest;
        }

        return $line;
    }

    /**
     * @param list<string> $subjectTypes
     */
    private function objectLine(ConnectionType $connectionType, array $subjectTypes): string
    {
        $group = $connectionType->type === 'family' ? 'parents' : $connectionType->type . '_incoming';
        $others = $subjectTypes === [] ? 'any span type' : implode(', ', $subjectTypes);

        $line = '- connections.' . $group . ': the other span "' . $connectionType->forward_predicate . '" this one (' . $connectionType->inverse_predicate . '). The other span\'s type must be one of: ' . $others . '. Constraint: ' . $connectionType->constraint_type . '.';

        foreach ($subjectTypes as $subjectType) {
            $rule = $connectionType->subtypeRuleSentence($subjectType, 'parent', 'A ' . $subjectType);
            if ($rule !== '') {
                $line .= ' ' . $rule;
            }
        }

        return $line;
    }

    /**
     * Connections whose subject is the connection record itself, such as a role held at an organisation.
     *
     * @param Collection<int, ConnectionType> $connectionTypes
     */
    private function connectionRecordLinks(Collection $connectionTypes): string
    {
        $hints = [];
        foreach ($connectionTypes as $connectionType) {
            if (!in_array('connection', $connectionType->getAllowedSubjectTypes(), true)) {
                continue;
            }
            $children = $connectionType->getAllowedObjectTypes();
            $childList = $children === [] ? 'any span type' : implode(', ', $children);
            $hints[] = $connectionType->type . ' → ' . $childList . ' ("' . $connectionType->forward_predicate . '")';
        }

        if ($hints === []) {
            return '';
        }

        return 'The connection record may itself be the subject of: ' . implode('; ', $hints) . '. Write those as nested_connections on the item, direction outgoing, when sources support that further link.';
    }

    /**
     * @param list<string> $objectTypes
     * @param Collection<int, ConnectionType> $connectionTypes
     */
    private function nestHint(ConnectionType $connectionType, array $objectTypes, Collection $connectionTypes): string
    {
        $specificObjects = array_values(array_filter(
            $objectTypes,
            fn (string $objectType) => !in_array($objectType, self::HUB_SPAN_TYPES, true)
        ));
        if ($specificObjects === []) {
            return '';
        }

        $hints = [];
        foreach ($specificObjects as $objectType) {
            foreach ($connectionTypes as $other) {
                if ($other->type === $connectionType->type) {
                    continue;
                }
                if (!in_array($objectType, $other->getAllowedSubjectTypes(), true)) {
                    continue;
                }
                $children = $other->getAllowedObjectTypes();
                $childList = $children === [] ? 'any span type' : implode(', ', $children);
                $hints[] = $objectType . ' ' . $other->forward_predicate . ' ' . $childList . ' (nested_connections type "' . $other->type . '", direction outgoing)';
            }
        }

        if ($hints === []) {
            return '';
        }

        return 'Further connections to nest when evidenced: ' . implode('; ', $hints) . '.';
    }
}
