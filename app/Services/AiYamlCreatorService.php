<?php

namespace App\Services;

use App\Models\ConnectionType;
use App\Models\SpanType;
use App\Services\Ai\SchemaGuidedImproveBrief;
use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Yaml\Yaml;

class AiYamlCreatorService
{
    /**
     * Claude Sonnet 5 counts adaptive thinking against max_tokens.
     * 4096 was ending improvement YAML mid-value once thinking had used the budget.
     * The model allows 128000 output tokens.
     */
    private const YAML_MAX_TOKENS = 32000;

    private Client $anthropic;
    private string $model;

    public function __construct()
    {
        $apiKey = config('services.anthropic.api_key');
        if (!$apiKey) {
            throw new \Exception('Anthropic API key not configured');
        }

        $this->anthropic = new Client(apiKey: $apiKey);
        $this->model = config('services.anthropic.model', 'claude-sonnet-5');
    }

    /**
     * Generate YAML for any span type based on their name and optional disambiguation
     */
    public function generateYaml(string $name, string $spanType, string $disambiguation = null): array
    {
        $cacheKey = $this->getCacheKey($name, $disambiguation, $spanType);
        
        // Check cache first
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $prompt = $this->buildPrompt($name, $spanType, $disambiguation);
        
        try {
            $response = $this->anthropic->messages->create(
                model: $this->model,
                system: $this->getSystemPrompt($spanType),
                messages: [
                    [
                        'role' => 'user',
                        'content' => $prompt
                    ]
                ],
                maxTokens: self::YAML_MAX_TOKENS
            );

            $yamlContent = $this->extractTextFromResponse($response);
            
            // Clean up the response - remove any markdown formatting
            $yamlContent = $this->cleanYamlResponse($yamlContent);
            
            $result = [
                'success' => true,
                'yaml' => $yamlContent,
                'usage' => [
                    'prompt_tokens' => $response->usage->inputTokens,
                    'completion_tokens' => $response->usage->outputTokens,
                    'total_tokens' => $response->usage->inputTokens + $response->usage->outputTokens
                ]
            ];

            // Cache the result for 24 hours
            Cache::put($cacheKey, $result, now()->addHours(24));
            
            return $result;

        } catch (\Exception $e) {
            Log::error('Anthropic API error for ' . $spanType, [
                'error' => $e->getMessage(),
                'name' => $name,
                'span_type' => $spanType,
                'disambiguation' => $disambiguation
            ]);

            return [
                'success' => false,
                'error' => 'Failed to generate YAML: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Generate YAML with the handwritten research rules and the live relationships.
     * The handwritten per-type prompts stay available through generateYaml().
     */
    public function generateYamlFromRelationships(string $name, string $spanType, string $disambiguation = null): array
    {
        if (!SchemaGuidedImproveBrief::supports($spanType)) {
            return [
                'success' => false,
                'error' => "Relationship-guided generation is not available for span type '{$spanType}'.",
            ];
        }

        $cacheKey = $this->getCacheKey($name, $disambiguation, $spanType) . '_relationships';
        $system = $this->relationshipSystemPrompt($spanType);

        $result = $this->improveUntilStructurallyValid(
            $cacheKey,
            $name,
            $spanType,
            function (?string $validationError) use ($system, $name, $spanType, $disambiguation) {
                $userPrompt = $this->buildPrompt($name, $spanType, $disambiguation);
                if ($validationError) {
                    $userPrompt .= "\n\nThe previous YAML failed validation: {$validationError}\nReturn corrected YAML only. Write description as one quoted string. Do not use folded or literal blocks.";
                }

                return $this->requestWithSystem(
                    $system,
                    $userPrompt,
                    $name,
                    $spanType,
                    $disambiguation,
                    $validationError,
                    'relationships'
                );
            }
        );

        if ($result['success'] ?? false) {
            $result['approach'] = 'relationships';
        }

        return $result;
    }

    /**
     * Ask the model what kind of span a query refers to. Nothing is saved.
     *
     * @return array{success: bool, suggestion?: array<string, string>, alternatives?: array<int, array<string, string>>, error?: string, usage?: array<string, int>}
     */
    /**
     * @param  array{span_type?: ?string, subtype?: ?string, description?: ?string, sources?: list<string>}|null  $existing
     */
    public function identifySpan(string $query, ?string $hint = null, ?array $existing = null): array
    {
        $existing = $this->normaliseExistingIdentifyContext($existing);
        $cacheKey = 'ai_identify_' . md5(
            mb_strtolower(trim($query))
            . '|' . mb_strtolower(trim((string) $hint))
            . '|' . json_encode($existing)
            . '|' . implode(',', self::relationshipAiSpanTypes())
        );

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            $response = $this->anthropic->messages->create(
                model: $this->model,
                system: 'You identify what kind of span a short query refers to. Reply with JSON only.',
                messages: [
                    [
                        'role' => 'user',
                        'content' => $this->buildIdentifyPrompt($query, $hint, $existing)
                    ]
                ],
                maxTokens: 1024
            );

            $parsed = $this->parseIdentification($this->extractTextFromResponse($response));
            if (!$parsed['success']) {
                return $parsed;
            }

            $parsed = $this->preferExistingSpanIdentity($parsed, $existing);

            $parsed['usage'] = [
                'prompt_tokens' => $response->usage->inputTokens,
                'completion_tokens' => $response->usage->outputTokens,
                'total_tokens' => $response->usage->inputTokens + $response->usage->outputTokens
            ];
            Cache::put($cacheKey, $parsed, now()->addHours(24));

            return $parsed;
        } catch (\Exception $e) {
            Log::error('Anthropic API error during span identification', [
                'error' => $e->getMessage(),
                'query' => $query,
                'hint' => $hint
            ]);

            return [
                'success' => false,
                'error' => 'Failed to identify span: ' . $e->getMessage()
            ];
        }
    }

    /**
     * @return array{success: bool, suggestion?: array<string, string>, alternatives?: array<int, array<string, string>>, error?: string}
     */
    public function parseIdentification(string $raw): array
    {
        $cleaned = trim($raw);
        $cleaned = preg_replace('/^```(?:json)?\s*/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/```\s*$/', '', $cleaned) ?? $cleaned;

        $start = strpos($cleaned, '{');
        $end = strrpos($cleaned, '}');
        if ($start === false || $end === false || $end <= $start) {
            return [
                'success' => false,
                'error' => 'AI did not return a usable identification.'
            ];
        }

        $decoded = json_decode(substr($cleaned, $start, $end - $start + 1), true);
        if (!is_array($decoded) || !isset($decoded['suggestion']) || !is_array($decoded['suggestion'])) {
            return [
                'success' => false,
                'error' => 'AI did not return a usable identification.'
            ];
        }

        $suggestion = $this->normaliseIdentificationCandidate($decoded['suggestion']);
        if ($suggestion === null) {
            return [
                'success' => false,
                'error' => 'AI could not match this to a supported span type.'
            ];
        }

        $alternatives = [];
        foreach ($decoded['alternatives'] ?? [] as $alternative) {
            if (!is_array($alternative)) {
                continue;
            }
            $normalised = $this->normaliseIdentificationCandidate($alternative);
            if ($normalised === null) {
                continue;
            }
            $alternatives[] = $normalised;
            if (count($alternatives) >= 3) {
                break;
            }
        }

        return [
            'success' => true,
            'suggestion' => $suggestion,
            'alternatives' => $alternatives
        ];
    }

    /**
     * @param array<string, mixed> $candidate
     * @return array<string, string>|null
     */
    private function normaliseIdentificationCandidate(array $candidate): ?array
    {
        $name = trim((string) ($candidate['name'] ?? ''));
        $type = strtolower(trim((string) ($candidate['type'] ?? '')));
        if ($name === '' || !self::supportsRelationshipResearch($type)) {
            return null;
        }

        return [
            'name' => mb_substr($name, 0, 255),
            'type' => $type,
            'summary' => mb_substr(trim((string) ($candidate['summary'] ?? '')), 0, 500),
            'disambiguation' => mb_substr(trim((string) ($candidate['disambiguation'] ?? '')), 0, 500)
        ];
    }

    /**
     * @param  array{span_type?: ?string, subtype?: ?string, description?: ?string, sources?: list<string>}|null  $existing
     */
    private function buildIdentifyPrompt(string $query, ?string $hint, ?array $existing = null): string
    {
        $hintLine = $hint ? "\nDisambiguation hint from the user: {$hint}" : '';
        $typeIds = implode(', ', self::relationshipAiSpanTypes());
        $typeGuide = $this->identifyTypeGuide();
        $existing = $this->normaliseExistingIdentifyContext($existing);
        $existingBlock = $this->existingIdentifyContextBlock($existing);

        if ($existingBlock !== '') {
            return <<<PROMPT
The user is improving an existing span. Keep this identity.

{$existingBlock}

Query name:
{$query}{$hintLine}

Decide which real-world identity this existing span already describes. Reply with JSON only, no markdown, in this shape:
{
  "suggestion": {
    "name": "canonical name",
    "type": "one of: {$typeIds}",
    "summary": "one sentence on why this is the match",
    "disambiguation": "short hint that pins this identity, such as the Radiohead guitarist"
  },
  "alternatives": []
}

Rules:
- type must be one of: {$typeIds}.
- Use these meanings:
{$typeGuide}
- Keep the existing span type. Do not switch to a more famous namesake of a different type.
- Use the subtype, description, and sources to pin the identity.
- A Wikipedia source, when present, is strong evidence for the intended article, even if the page title later changed.
- A named voyage, flight, or spaceflight is a journey. An organised effort towards a stated goal is a project. A happening at a time and place is an event.
- Put other plausible matches of the same type in alternatives (up to 3).
- Use an empty alternatives array when the match is unambiguous.
- If nothing fits those types, pick the closest type and say so in the summary.
PROMPT;
        }

        return <<<PROMPT
The user wants to create a span for this query:
{$query}{$hintLine}

Decide what real-world thing they mean. Reply with JSON only, no markdown, in this shape:
{
  "suggestion": {
    "name": "canonical name",
    "type": "one of: {$typeIds}",
    "summary": "one sentence on why this is the match",
    "disambiguation": "short hint that pins this identity, such as the Radiohead guitarist"
  },
  "alternatives": []
}

Rules:
- type must be one of: {$typeIds}.
- Use these meanings:
{$typeGuide}
- A named voyage, flight, or spaceflight is a journey. An organised effort towards a stated goal is a project. A happening at a time and place is an event.
- Prefer the best-known match when the query is ambiguous, and put other plausible matches in alternatives (up to 3).
- When several well-known namesakes share the query, include those namesakes in alternatives, each with a disambiguation hint that pins the identity.
- Use an empty alternatives array when the match is unambiguous.
- If nothing fits those types, pick the closest type and say so in the summary.
PROMPT;
    }

    /**
     * @param  array<string, mixed>|null  $existing
     * @return array{span_type: ?string, subtype: ?string, description: ?string, sources: list<string>}|null
     */
    private function normaliseExistingIdentifyContext(?array $existing): ?array
    {
        if ($existing === null) {
            return null;
        }

        $spanType = strtolower(trim((string) ($existing['span_type'] ?? '')));
        $subtype = trim((string) ($existing['subtype'] ?? ''));
        $description = trim((string) ($existing['description'] ?? ''));
        $sources = [];
        foreach ($existing['sources'] ?? [] as $source) {
            if (is_string($source)) {
                $url = trim($source);
            } elseif (is_array($source) && isset($source['url']) && is_string($source['url'])) {
                $url = trim($source['url']);
            } else {
                continue;
            }
            if ($url !== '') {
                $sources[] = mb_substr($url, 0, 500);
            }
        }

        if ($spanType === '' && $subtype === '' && $description === '' && $sources === []) {
            return null;
        }

        return [
            'span_type' => $spanType !== '' ? $spanType : null,
            'subtype' => $subtype !== '' ? mb_substr($subtype, 0, 100) : null,
            'description' => $description !== '' ? mb_substr($description, 0, 2000) : null,
            'sources' => array_values(array_unique($sources)),
        ];
    }

    /**
     * @param  array{span_type: ?string, subtype: ?string, description: ?string, sources: list<string>}|null  $existing
     */
    private function existingIdentifyContextBlock(?array $existing): string
    {
        if ($existing === null) {
            return '';
        }

        $lines = ['Existing span:'];
        if ($existing['span_type']) {
            $lines[] = '- type: ' . $existing['span_type'];
        }
        if ($existing['subtype']) {
            $lines[] = '- subtype: ' . $existing['subtype'];
        }
        if ($existing['description']) {
            $lines[] = '- description: ' . $existing['description'];
        }
        if ($existing['sources'] !== []) {
            $lines[] = '- sources:';
            foreach ($existing['sources'] as $source) {
                $lines[] = '  - ' . $source;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Keep an improve identification on the existing span type when a matching candidate exists.
     *
     * @param  array{success: bool, suggestion?: array<string, string>, alternatives?: array<int, array<string, string>>}  $parsed
     * @param  array{span_type: ?string, subtype: ?string, description: ?string, sources: list<string>}|null  $existing
     * @return array{success: bool, suggestion?: array<string, string>, alternatives?: array<int, array<string, string>>}
     */
    private function preferExistingSpanIdentity(array $parsed, ?array $existing): array
    {
        $spanType = $existing['span_type'] ?? null;
        if (!$parsed['success'] || !is_string($spanType) || $spanType === '' || !isset($parsed['suggestion'])) {
            return $parsed;
        }

        $candidates = array_merge([$parsed['suggestion']], $parsed['alternatives'] ?? []);
        $matching = [];
        $others = [];
        foreach ($candidates as $candidate) {
            if (($candidate['type'] ?? '') === $spanType) {
                $matching[] = $candidate;
            } else {
                $others[] = $candidate;
            }
        }

        if ($matching === []) {
            return $parsed;
        }

        $parsed['suggestion'] = $matching[0];
        $parsed['alternatives'] = array_slice(array_merge(array_slice($matching, 1), $others), 0, 3);

        return $parsed;
    }

    private function identifyTypeGuide(): string
    {
        $types = SpanType::query()
            ->whereIn('type_id', self::relationshipAiSpanTypes())
            ->get()
            ->keyBy('type_id');

        $lines = [];
        foreach (self::relationshipAiSpanTypes() as $typeId) {
            $description = trim((string) ($types->get($typeId)?->description ?? ''));
            $lines[] = $description !== ''
                ? "- {$typeId}: {$description}"
                : "- {$typeId}";
        }

        return implode("\n", $lines);
    }

    /**
     * Improve existing YAML for any span type using AI
     */
    public function improveYaml(string $name, string $existingYaml, string $spanType, string $disambiguation = null): array
    {
        $existingYaml = $this->yamlWithoutPlacesForPrompt($existingYaml);
        $cacheKey = $this->getCacheKey($name, $disambiguation, $spanType) . '_improve_' . md5($existingYaml);

        return $this->improveUntilStructurallyValid(
            $cacheKey,
            $name,
            $spanType,
            function (?string $validationError) use ($name, $existingYaml, $spanType, $disambiguation) {
                return $this->requestYamlImprovement($name, $existingYaml, $spanType, $disambiguation, $validationError);
            }
        );
    }

    /**
     * Improve YAML using the live span and connection schema.
     *
     * Parallel to improveYaml(). The handwritten per-type prompts are not used.
     */
    public function improveYamlFromSchema(string $name, string $existingYaml, string $spanType, string $disambiguation = null): array
    {
        if (!SchemaGuidedImproveBrief::supports($spanType)) {
            return [
                'success' => false,
                'error' => "Schema-guided improvement is not available for span type '{$spanType}'.",
            ];
        }

        $existingYaml = $this->yamlWithoutPlacesForPrompt($existingYaml);
        $cacheKey = $this->getCacheKey($name, $disambiguation, $spanType) . '_schema_improve_' . md5($existingYaml);
        $system = app(SchemaGuidedImproveBrief::class)->systemPrompt($spanType);

        return $this->improveUntilStructurallyValid(
            $cacheKey,
            $name,
            $spanType,
            function (?string $validationError) use ($system, $name, $existingYaml, $spanType, $disambiguation) {
                return $this->requestWithSystem(
                    $system,
                    $this->buildSchemaImprovePrompt($name, $existingYaml, $spanType, $disambiguation, $validationError),
                    $name,
                    $spanType,
                    $disambiguation,
                    $validationError,
                    'schema'
                );
            }
        );
    }

    /**
     * Improve YAML with the handwritten research rules and the live relationships.
     * Parallel to improveYaml(). The handwritten per-type prompts are not used.
     */
    public function improveYamlFromRelationships(string $name, string $existingYaml, string $spanType, string $disambiguation = null): array
    {
        if (!self::supportsAiImprovement($spanType) || !SchemaGuidedImproveBrief::supports($spanType)) {
            return [
                'success' => false,
                'error' => "Relationship-guided improvement is not available for span type '{$spanType}'.",
            ];
        }

        $existingYaml = $this->yamlWithoutPlacesForPrompt($existingYaml);
        $cacheKey = $this->getCacheKey($name, $disambiguation, $spanType) . '_relationships_improve_' . md5($existingYaml);
        $system = $this->relationshipSystemPrompt($spanType);

        return $this->improveUntilStructurallyValid(
            $cacheKey,
            $name,
            $spanType,
            function (?string $validationError) use ($system, $name, $existingYaml, $spanType, $disambiguation) {
                return $this->requestWithSystem(
                    $system,
                    $this->buildRelationshipImprovePrompt($name, $existingYaml, $spanType, $disambiguation, $validationError),
                    $name,
                    $spanType,
                    $disambiguation,
                    $validationError,
                    'relationships'
                );
            }
        );
    }

    /**
     * Improve a private individual's YAML from the notes on the span.
     * The notes are the only source. Public reference sites are not used.
     */
    public function improveYamlFromNotes(string $name, string $existingYaml, string $notes, string $spanType): array
    {
        if (!SchemaGuidedImproveBrief::supports($spanType)) {
            return [
                'success' => false,
                'error' => "Notes-based improvement is not available for span type '{$spanType}'.",
            ];
        }

        $existingYaml = $this->yamlWithoutPlacesForPrompt($existingYaml);
        $cacheKey = $this->getCacheKey($name, null, $spanType) . '_notes_improve_' . md5($existingYaml . "\n" . $notes);
        $system = $this->notesMagicSpannerSystemPrompt($spanType);

        return $this->improveUntilStructurallyValid(
            $cacheKey,
            $name,
            $spanType,
            function (?string $validationError) use ($system, $name, $existingYaml, $notes, $spanType) {
                return $this->requestWithSystem(
                    $system,
                    $this->buildNotesMagicSpannerPrompt($name, $existingYaml, $notes, $spanType, $validationError),
                    $name,
                    $spanType,
                    null,
                    $validationError,
                    'notes'
                );
            }
        );
    }

    public function notesMagicSpannerSystemPrompt(string $spanType): string
    {
        return <<<'TEXT'
You turn a private individual's notes into a Lifespan YAML record. The notes are the only source. Do not look the person up on Wikipedia or any other public site. Do not add facts that are not in the notes. If a date, place, or relationship is not stated, omit it. Accuracy comes first.

Ignore HTML comments and any sentence or list item that still contains a square-bracket placeholder such as [birth date] or [mother's name]. Those lines are not facts. Use only the filled-in sentences and any other notes the person wrote.

If the notes give an age, such as "from age 5 to 11", and the existing YAML has the person's birth date in start, convert those ages to years. Use YYYY unless the notes give a more precise date. If there is no birth date, keep the school or other connection and omit the dates.

Keep the span's name and type. Keep metadata.subtype as private_individual. Copy the notes field through unchanged. Preserve every existing id and connection_id. Do not change state.

Return only the YAML. No markdown fences and no commentary.

- Top-level fields are: name, type, state, start, end, description, notes, metadata, sources, access_level.
- Quote dates as 'YYYY-MM-DD', else 'YYYY-MM', else 'YYYY'. Use end: null only when the notes say something is ongoing.
- start and end on the span itself are that span's own lifespan. start and end on a connection are the period of association, not the other span's own lifespan.
- Each connection group is a YAML list. Each item needs name and type.
- Put a connected span's subtype under that item's metadata.subtype. Never put subtype next to the connection itself.
- A group named {connection_type}_incoming means the span you are writing is the object. Family is the exception: outgoing family is the children group, and incoming family is the parents group.
- If the notes name a person, organisation, place, school, society, or other span as related, write that as a connection. Do not leave a documented relationship only in the description.
- When the notes give a role, put it in metadata.role.
- Do not invent span types, connection types, subtypes, or metadata fields.

TEXT
            . "\n"
            . app(SchemaGuidedImproveBrief::class)->schemaFor($spanType);
    }

    public function buildNotesMagicSpannerPrompt(string $name, string $existingYaml, string $notes, string $spanType, ?string $validationError = null): string
    {
        $prompt = "Read the notes for this {$spanType} and update the YAML from those notes only: {$name}";
        $prompt .= "\n\nNotes:\n{$notes}\n";
        $prompt .= "\nExisting YAML:\n```yaml\n{$existingYaml}\n```\n\n";
        $prompt .= "Use only facts stated in the notes. Ignore HTML comments and any sentence that still contains a square-bracket placeholder. If the notes give ages and the existing YAML has the person's birth date, convert those ages to years. Include every relationship the notes support that matches the live schema, including incoming groups. Preserve existing ids and connection_ids. Return the full YAML.";

        if ($validationError !== null && $validationError !== '') {
            $prompt .= "\n\nThe previous YAML was rejected by Lifespan validation:\n" . $validationError . "\n";
            $prompt .= "Fix that error and return the full YAML again. Use only the span types, connection groups, and metadata fields in the system prompt.\n";
        }

        return $prompt;
    }

    /**
     * @param callable(?string): array{success: bool, yaml?: string, usage?: array<string, int>, error?: string} $request
     * @return array{success: bool, yaml?: string, usage?: array<string, int>, error?: string, retried_after_validation_error?: string}
     */
    private function improveUntilStructurallyValid(string $cacheKey, string $name, string $spanType, callable $request): array
    {
        $cached = $this->cachedImprovement($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $result = $request(null);
        if (!$result['success']) {
            return $result;
        }

        $validationError = $this->improvementValidationError($result);
        if ($validationError === null) {
            $this->cacheImprovement($cacheKey, $result);

            return $result;
        }

        Log::info('AI YAML improvement failed structural validation, retrying once', [
            'name' => $name,
            'span_type' => $spanType,
            'validation_error' => $validationError,
            'truncated' => !empty($result['truncated']),
        ]);

        $retry = $request($validationError);
        if (!$retry['success']) {
            return $retry;
        }

        $retry['usage'] = $this->mergeUsage($result['usage'] ?? [], $retry['usage'] ?? []);
        $retry['retried_after_validation_error'] = $validationError;

        $retryError = $this->improvementValidationError($retry);
        if ($retryError === null) {
            $this->cacheImprovement($cacheKey, $retry);

            return $retry;
        }

        Log::warning('AI YAML improvement still invalid after one retry', [
            'name' => $name,
            'span_type' => $spanType,
            'validation_error' => $retryError,
        ]);

        return [
            'success' => false,
            'error' => 'Failed to validate AI improvement data: ' . $retryError,
            'yaml' => $retry['yaml'] ?? '',
            'usage' => $retry['usage'] ?? [],
            'retried_after_validation_error' => $validationError,
        ];
    }

    /**
     * Ask the model for improved YAML. A validation error is included when this is a retry.
     *
     * @return array{success: bool, yaml?: string, usage?: array<string, int>, error?: string}
     */
    protected function requestYamlImprovement(
        string $name,
        string $existingYaml,
        string $spanType,
        ?string $disambiguation,
        ?string $validationError
    ): array {
        return $this->requestWithSystem(
            $this->getImproveSystemPrompt($spanType),
            $this->buildImprovePrompt($name, $existingYaml, $spanType, $disambiguation, $validationError),
            $name,
            $spanType,
            $disambiguation,
            $validationError,
            'classic'
        );
    }

    /**
     * @return array{success: bool, yaml?: string, usage?: array<string, int>, error?: string}
     */
    protected function requestWithSystem(
        string $systemPrompt,
        string $userPrompt,
        string $name,
        string $spanType,
        ?string $disambiguation,
        ?string $validationError,
        string $approach
    ): array {
        try {
            $response = $this->anthropic->messages->create(
                model: $this->model,
                system: $systemPrompt,
                messages: [
                    [
                        'role' => 'user',
                        'content' => $userPrompt
                    ]
                ],
                maxTokens: self::YAML_MAX_TOKENS
            );

            $yamlContent = $this->extractTextFromResponse($response);
            $truncated = $response->stopReason === 'max_tokens';

            Log::info('AI raw response for ' . $spanType . ' improvement', [
                'name' => $name,
                'approach' => $approach,
                'raw_content' => $yamlContent,
                'content_length' => strlen($yamlContent),
                'retry' => $validationError !== null,
                'stop_reason' => $response->stopReason,
                'output_tokens' => $response->usage->outputTokens,
                'thinking_tokens' => $response->usage->outputTokensDetails->thinkingTokens ?? null,
                'truncated' => $truncated,
            ]);

            $yamlContent = $this->cleanYamlResponse($yamlContent);

            Log::info('AI cleaned response for ' . $spanType . ' improvement', [
                'name' => $name,
                'approach' => $approach,
                'cleaned_content' => $yamlContent,
                'cleaned_length' => strlen($yamlContent),
                'sources_lines' => $this->extractLinesContaining($yamlContent, 'sources', 20)
            ]);

            return [
                'success' => true,
                'yaml' => $yamlContent,
                'truncated' => $truncated,
                'usage' => [
                    'prompt_tokens' => $response->usage->inputTokens,
                    'completion_tokens' => $response->usage->outputTokens,
                    'total_tokens' => $response->usage->inputTokens + $response->usage->outputTokens
                ]
            ];
        } catch (\Exception $e) {
            Log::error('Anthropic API error during ' . $spanType . ' improvement', [
                'error' => $e->getMessage(),
                'name' => $name,
                'span_type' => $spanType,
                'approach' => $approach,
                'disambiguation' => $disambiguation
            ]);

            return [
                'success' => false,
                'error' => 'Failed to improve YAML: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Structural failure for one model response.
     * A max_tokens stop is incomplete even when the fragment still parses.
     *
     * @param  array{yaml?: string, truncated?: bool}  $result
     */
    private function improvementValidationError(array $result): ?string
    {
        if (!empty($result['truncated'])) {
            return 'The response was cut off before the YAML finished. Return the complete YAML document. Do not stop in the middle of a key or a quoted value.';
        }

        return $this->structuralValidationError($result['yaml'] ?? '');
    }

    /**
     * Same structural checks the improve preview uses. Null means the YAML can be previewed.
     */
    public function structuralValidationError(string $yaml): ?string
    {
        if (trim($yaml) === '') {
            return 'The response contained no YAML.';
        }

        $result = app(YamlSpanService::class)->yamlToSpanDataForPreview($yaml);
        if ($result['success'] ?? false) {
            return null;
        }

        $errors = $result['errors'] ?? ['YAML failed validation'];

        return implode('; ', array_map('strval', $errors));
    }

    /**
     * Closed lists from the database, appended to every system prompt.
     */
    public function schemaCatalogueForPrompt(): string
    {
        $spanTypes = SpanType::query()->orderBy('type_id')->pluck('type_id')->all();
        $connectionTypes = ConnectionType::query()->orderBy('type')->pluck('type')->all();

        $lines = [
            '### ALLOWED SPAN TYPES AND CONNECTION TYPES',
            'These lists are the live Lifespan schema. Do not invent types.',
            'Span type (`type` on a span, and `target_type` on a nested connection) must be exactly one of: ' . implode(', ', $spanTypes) . '.',
        ];

        if ($connectionTypes !== []) {
            $lines[] = 'Connection type must be exactly one of: ' . implode(', ', $connectionTypes) . '.';
        }

        $lines[] = 'Works such as albums, books, films, tracks, paintings, and articles are span type `thing` with a `subtype`. They are not a span type of their own. Never use creative_work, artwork, or media as a type or target_type.';
        $lines[] = 'Do not put `subtype` on a connection. Do not list albums, singles, EPs, or tracks under `created`: MusicBrainz imports a musician\'s discography.';
        $lines[] = 'Acting in, presenting, or appearing in a film, series, episode, play, or similar work is `features`, not `created`. On a person, list those works under `features_incoming`. The work is the subject. Use `created` only when they wrote, directed, produced, designed, or otherwise made the work.';

        $subtypeLines = [];
        foreach (SpanType::query()->orderBy('type_id')->get() as $spanType) {
            $options = $spanType->getSubtypeOptions();
            if ($options !== []) {
                $subtypeLines[] = '- ' . $spanType->type_id . ': ' . implode(', ', $options);
            }
        }

        if ($subtypeLines !== []) {
            $lines[] = 'Allowed subtypes:';
            array_push($lines, ...$subtypeLines);
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{success: bool, yaml: string, usage?: array<string, int>}|null
     */
    private function cachedImprovement(string $cacheKey): ?array
    {
        if (!Cache::has($cacheKey)) {
            return null;
        }

        $cached = Cache::get($cacheKey);
        if (!is_array($cached) || !isset($cached['yaml']) || !is_string($cached['yaml'])) {
            Cache::forget($cacheKey);

            return null;
        }

        if ($this->structuralValidationError($cached['yaml']) !== null) {
            Cache::forget($cacheKey);

            return null;
        }

        return $cached;
    }

    /**
     * @param  array{success?: bool, yaml?: string, usage?: array<string, int>}  $result
     */
    private function cacheImprovement(string $cacheKey, array $result): void
    {
        if (empty(trim($result['yaml'] ?? ''))) {
            return;
        }

        Cache::put($cacheKey, $result, now()->addHours(24));
    }

    /**
     * @param  array<string, int>  $first
     * @param  array<string, int>  $second
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    private function mergeUsage(array $first, array $second): array
    {
        return [
            'prompt_tokens' => (int) ($first['prompt_tokens'] ?? 0) + (int) ($second['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($first['completion_tokens'] ?? 0) + (int) ($second['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($first['total_tokens'] ?? 0) + (int) ($second['total_tokens'] ?? 0),
        ];
    }

    /**
     * Generate YAML for a person based on their name and optional disambiguation
     * @deprecated Use generateYaml() instead
     */
    public function generatePersonYaml(string $name, string $disambiguation = null): array
    {
        return $this->generateYaml($name, 'person', $disambiguation);
    }

    /**
     * Improve existing YAML for a person using AI
     * @deprecated Use improveYaml() instead
     */
    public function improvePersonYaml(string $name, string $existingYaml, string $disambiguation = null): array
    {
        return $this->improveYaml($name, $existingYaml, 'person', $disambiguation);
    }

    /**
     * Generate YAML for an organisation based on their name and optional disambiguation
     * @deprecated Use generateYaml() instead
     */
    public function generateOrganisationYaml(string $name, string $disambiguation = null): array
    {
        return $this->generateYaml($name, 'organisation', $disambiguation);
    }

    /**
     * Improve existing YAML for an organisation using AI
     * @deprecated Use improveYaml() instead
     */
    public function improveOrganisationYaml(string $name, string $existingYaml, string $disambiguation = null): array
    {
        return $this->improveYaml($name, $existingYaml, 'organisation', $disambiguation);
    }

    /**
     * Build the user prompt for the AI
     */
    private function buildPrompt(string $name, string $spanType, ?string $disambiguation): string
    {
        $prompt = "Please create a YAML record for: {$name}";
        
        if ($disambiguation) {
            $prompt .= " (disambiguation: {$disambiguation})";
        }
        
        $prompt .= "\n\nType: {$spanType}";
        
        return $prompt;
    }

    /**
     * Places and their map geometry are not useful in the research prompt.
     */
    private function yamlWithoutPlacesForPrompt(string $existingYaml): string
    {
        return app(YamlSpanService::class)->withoutPlacesFromYaml($existingYaml);
    }

    private function disambiguationPromptSuffix(?string $disambiguation): string
    {
        $disambiguation = trim((string) $disambiguation);
        if ($disambiguation === '') {
            return '';
        }

        return " (disambiguation: {$disambiguation})";
    }

    private function disambiguationImproveInstruction(?string $disambiguation): string
    {
        if (trim((string) $disambiguation) === '') {
            return '';
        }

        return "The disambiguation hint pins which namesake this span is. Research that identity. If the existing YAML describes a different person or thing with the same name, replace the conflicting facts with the hinted identity. Keep the existing span id.\n\n";
    }

    /**
     * Build the user prompt for improving existing YAML
     */
    private function buildImprovePrompt(string $name, string $existingYaml, string $spanType, ?string $disambiguation, ?string $validationError = null): string
    {
        $prompt = "Please improve and expand the following biographical YAML record for: {$name}";
        $prompt .= $this->disambiguationPromptSuffix($disambiguation);
        
        $prompt .= "\n\nExisting YAML:\n```yaml\n{$existingYaml}\n```\n\n";
        $prompt .= $this->disambiguationImproveInstruction($disambiguation);
        
        $prompt .= "⚠️ CRITICAL RULES:\n";
        $prompt .= "1. NEVER HALLUCINATE OR GUESS: Only add information you can actually verify from authoritative sources\n";
        $prompt .= "2. If you cannot find specific information (like an architect's name, a precise date, or other details), DO NOT include that field\n";
        $prompt .= "3. ACCURACY OVER COMPLETENESS: Better to have less information that's correct than more information that might be wrong\n";
        $prompt .= "4. When adding new connections, you MUST use a dash (-) before each connection item to create a YAML list\n";
        $prompt .= "5. Look at the existing YAML above - see how connections use dashes? Copy that exact format for any new connections you add\n";
        $prompt .= "6. TEMPORAL DATES ARE ESSENTIAL: Lifespan is about time. For every residence, employment, education, membership, relationship, role, participation, and similar connection, research and include start/end for the CONNECTION PERIOD at the best granularity the evidence supports ('YYYY-MM-DD', else 'YYYY-MM', else 'YYYY'). Use end: null only when ongoing and evidenced.\n";
        $prompt .= "7. FILL MISSING CONNECTION DATES: If existing connections lack start/end but sources provide the association period, add those dates while preserving existing IDs\n";
        $prompt .= "8. DO NOT CONFUSE CONNECTION DATES WITH TARGET DATES: Connection start/end = when the subject was associated with the connected span (lived there, attended, worked, created, etc.). Never use the connected span's own founding/birth/release/publication dates as connection dates unless sources also show that as the association period.\n\n";
        
        $prompt .= "Please enhance this YAML by adding missing information, correcting any errors, and expanding with additional biographical details while preserving all existing UUIDs and IDs. Prioritise dated connections. Only add information that you can verify from reliable sources.";

        if ($validationError !== null && $validationError !== '') {
            $prompt .= "\n\nThe previous YAML was rejected by Lifespan validation:\n" . $validationError . "\n";
            $prompt .= "Fix that error and return the full YAML again. Use only the allowed span types and connection types listed in the system prompt. Do not put subtype on a connection. Omit albums, singles, EPs, and tracks entirely; MusicBrainz imports those. A non-musical work such as a book uses type thing, with its subtype under metadata.\n";
        }

        return $prompt;
    }

    /**
     * User prompt for the schema-guided improver. The live schema is in the system prompt.
     */
    private function buildSchemaImprovePrompt(string $name, string $existingYaml, string $spanType, ?string $disambiguation, ?string $validationError = null): string
    {
        $prompt = "Improve this {$spanType} span: {$name}";
        $prompt .= $this->disambiguationPromptSuffix($disambiguation);

        $prompt .= "\n\nExisting YAML:\n```yaml\n{$existingYaml}\n```\n\n";
        $prompt .= $this->disambiguationImproveInstruction($disambiguation);
        $prompt .= "Add facts you can verify. Include every significant documented relationship that matches the live schema, including incoming groups. If a related span is named in the description, write that relationship as a connection. Preserve existing ids and connection_ids. Return the full YAML.";

        if ($validationError !== null && $validationError !== '') {
            $prompt .= "\n\nThe previous YAML was rejected by Lifespan validation:\n" . $validationError . "\n";
            $prompt .= "Fix that error and return the full YAML again. Use only the span types, connection groups, and metadata fields in the system prompt.\n";
        }

        return $prompt;
    }

    /**
     * User prompt for the relationship improver. The live relationships are in the system prompt.
     */
    private function buildRelationshipImprovePrompt(string $name, string $existingYaml, string $spanType, ?string $disambiguation, ?string $validationError = null): string
    {
        $prompt = "Improve this {$spanType} span: {$name}";
        $prompt .= $this->disambiguationPromptSuffix($disambiguation);

        $prompt .= "\n\nExisting YAML:\n```yaml\n{$existingYaml}\n```\n\n";
        $prompt .= $this->disambiguationImproveInstruction($disambiguation);
        $prompt .= "Add facts you can verify. Include every significant documented relationship that matches the live schema, including incoming groups. If a related span is named in the description, write that relationship as a connection. Preserve existing ids and connection_ids. Return the full YAML.";

        if ($validationError !== null && $validationError !== '') {
            $prompt .= "\n\nThe previous YAML was rejected by Lifespan validation:\n" . $validationError . "\n";
            $prompt .= "Fix that error and return the full YAML again. Use only the relationships and metadata fields in the system prompt.\n";
        }

        return $prompt;
    }

    /**
     * Get the system prompt that defines the YAML structure and rules
     */
    private function getSystemPrompt(string $spanType): string
    {
        return match($spanType) {
            'person' => $this->getPersonSystemPrompt(),
            'organisation' => $this->getOrganisationSystemPrompt(),
            'place' => $this->getPlaceSystemPrompt(),
            'event' => $this->getEventSystemPrompt(),
            'thing' => $this->getThingSystemPrompt(),
            'band' => $this->getBandSystemPrompt(),
            default => throw new \InvalidArgumentException("Unsupported span type: {$spanType}")
        };
    }

    /**
     * Get the system prompt for improving existing YAML
     */
    private function getImproveSystemPrompt(string $spanType): string
    {
        return match($spanType) {
            'person' => $this->getPersonImproveSystemPrompt(),
            'organisation' => $this->getOrganisationImproveSystemPrompt(),
            'place' => $this->getPlaceImproveSystemPrompt(),
            'event' => $this->getEventImproveSystemPrompt(),
            'thing' => $this->getThingImproveSystemPrompt(),
            'band' => $this->getBandImproveSystemPrompt(),
            default => throw new \InvalidArgumentException("Unsupported span type: {$spanType}")
        };
    }

    /**
     * Get common rules that apply to all span types
     */
    private function getCommonRules(): string
    {
        return $this->researchRules() . "\n\n" . $this->schemaCatalogueForPrompt();
    }

    /**
     * Research craft shared by the handwritten prompts and the relationship prompt.
     * The allowed relationships are not listed here.
     */
    private function researchRules(): string
    {
        return <<<'COMMON_RULES'
### CRITICAL RESPONSE FORMAT RULES:

**RESPONSE FORMAT**: Return ONLY the YAML content. Do not include:
- Any explanatory text before or after the YAML
- Markdown code blocks (```yaml or ```)
- Comments about what you've added or changed
- Source citations outside the YAML structure
- Any other text or formatting

**YAML REQUIREMENTS**:
- Use proper YAML indentation (2 spaces per level)
- Always quote dates in YAML format (e.g., '1939-09-01')
- Quote any values containing special characters like /, :, {, }, [, ], ,, &, *, #, ?, |, -, >, !, %, @, or `
- Quote values containing spaces and special characters (e.g., "Shiny and Oh So Bright, Vol. 1 / LP: No Past. No Future. No Sun.")

⚠️ **CRITICAL: NEVER HALLUCINATE OR GUESS INFORMATION** ⚠️
- ONLY include information you can find in authoritative public sources
- If you cannot find specific information (like an architect's name, a date, or a detail), DO NOT include that field
- DO NOT guess, infer, or make assumptions about missing information
- DO NOT include information based on "common knowledge" unless you can verify it from sources
- It is BETTER to omit a field entirely than to include incorrect or unverified information
- If uncertain about ANY detail, leave it out
- Every piece of information MUST be verifiable from the sources you list
- Always quote URLs and web addresses (e.g., "https://en.wikipedia.org/wiki/Example")
- Quote location names with commas (e.g., "Chicago, Illinois, United States")
- Quote album/song titles with special characters (e.g., "Mellon Collie and the Infinite Sadness")
- Quote names containing punctuation or special characters (e.g., "D'arcy Wretzky", "Mary-Ann Phelan")
- Include sources as a top-level field, not in metadata
- If a value is not publicly known, omit that field entirely (no placeholders)
- ONLY use the fields defined in the schema below - do not add additional fields like "significance", "importance", etc.
- Put any additional commentary or context in the "description" or "notes" fields
- Follow the exact field names and structure provided in the schema

### CRITICAL: TEMPORAL DATES (LIFESPAN IS ABOUT TIME)

Lifespan is a temporal system. Dates on the main span AND on connections are essential — but they mean different things.

**Connection dates vs target-span dates (do not confuse these):**
- On a connection, `start` / `end` mean when the RELATIONSHIP or PERIOD OF ASSOCIATION existed between the subject and the connected span
  - residence: when they lived there (NOT when the place was founded)
  - education: when they attended (NOT when the school opened)
  - employment / has_role: when they held the job/role (NOT when the organisation was founded)
  - relationship / membership: when that relationship/membership existed (NOT the other person's birth date)
  - created: when they created/produced/directed/wrote it (NOT automatically the work's publication/release date unless sources say that is when they created it)
  - features: when they appeared in the work, if that period is known. Acting in a film or series is features, not created
  - participation: when they took part (NOT when the event first existed, unless those are the same)
- If you learn founding, birth, death, release, or publication dates for the CONNECTED span (B), those belong to B's own lifespan — do NOT put them on the connection unless they are also evidenced as the connection period
- Example: Marilyn Monroe lived in West Hollywood 1949–1955 → connection start/end are 1949/1955. West Hollywood's founding year must NOT become the residence connection start
- Example: a person directed a film released in 1960 → film release may be the film span's start; the connection start should be the evidenced creation/direction period (which may or may not equal 1960)

**Researching and writing connection dates:**
- For every connection you add or improve (residence, employment, education, membership, relationship, has_role, participation, created, etc.), actively research and include `start` and `end` whenever evidence exists for the connection period
- Use the best granularity the evidence supports: prefer 'YYYY-MM-DD', then 'YYYY-MM', then 'YYYY'
- Always quote dates in YAML (e.g., start: '1962-10', end: '1965')
- Use `end: null` when the connection is ongoing / still current and that is supported by sources
- If sources only support a year (or year-month), use that — do not invent day/month precision
- If no reliable evidence exists for the connection period, omit start/end rather than substituting the target span's dates
- When improving existing YAML, fill in missing `start`/`end` on existing connections if you can verify the connection period from sources
- Do not leave dated life events undated if Wikipedia or other authoritative sources give a clear period for that connection

**Connection subject and object:**
Each connection has a fixed subject and object. The span you are writing is not always the subject. Keep the group names below; list the other party under that group.
- participation: when the schema lists participation, the participant is the subject and the span they took part in is the object. If this span is that object, list the participants under the incoming group ("Jack Straw participated in the Peasants' Revolt").
- created: a person, organisation, or band created a thing or event. On a thing or event, list the creators. They are the subject ("Stanley Kubrick created Dr. Strangelove"). Acting in or appearing in a work is not creating it.
- features: a thing or story features a person or other span. The work is the subject. On a person, list those works under features_incoming ("Interstellar features David Gyasi").
- located: the span you are writing is located in the place you list. The place is the object.

**YAML FORMATTING EXAMPLES**:
```yaml
# Correct - quoted values with special characters
name: "Shiny and Oh So Bright, Vol. 1 / LP: No Past. No Future. No Sun."
formation_location: "Chicago, Illinois, United States"
sources:
  - "https://en.wikipedia.org/wiki/The_Smashing_Pumpkins"

# Correct - simple values unquoted
type: band
status: active
start: '1988'
end: null

# Correct - names with punctuation quoted
name: "D'arcy Wretzky"
birth_name: "Mary-Ann Phelan"

# Correct - connection dates are the period of association, not the target's own lifespan
connections:
  residence:
    - name: 'Oxford'
      type: place
      start: '1971'   # when they lived there
      end: '1991'     # NOT Oxford's founding date
  employment:
    - name: 'BBC'
      type: organisation
      start: '1952'   # when they worked there
      end: '1955'     # NOT when the BBC was founded
      metadata:
        role: 'Actor'
```

**ACCURACY REQUIREMENTS**:
- NEVER hallucinate or invent information
- ONLY use publicly verifiable information from authoritative sources
- If you cannot find verifiable information, omit that field rather than guess
- Cross-reference multiple sources before including information

COMMON_RULES;
    }

    /**
     * Handwritten research rules, plus the relationships read from Lifespan for this request.
     */
    public function relationshipSystemPrompt(string $spanType): string
    {
        return $this->researchRules()
            . "\n\n"
            . $this->relationshipInstruction()
            . "\n\n"
            . app(SchemaGuidedImproveBrief::class)->schemaFor($spanType);
    }

    private function relationshipInstruction(): string
    {
        return <<<'TEXT'
### RELATIONSHIPS TO RESPECT

Here are the relationships you should respect. They were read from Lifespan for this request. Use a connection only when this span and the other span match a relationship below. If a subtype rule excludes this span, omit that connection. Use only the metadata fields listed for this span.
Write description as one quoted string on a single line. Do not use YAML folded or literal blocks such as >- or |.

Include every significant, publicly documented relationship that matches a connection group in the live schema. Accuracy still comes first: omit a connection you cannot verify.
Incoming groups are as important as outgoing groups. If this span is the object of a relationship, list the other party under the incoming group named in the schema.
If a person, organisation, place, or other span is named as taking part, belonging, travelling, creating, holding a role, or otherwise related, write that as a connection. Do not leave a documented relationship only in the description.
Acting in, presenting, or appearing in a film, series, episode, play, or similar work is features. On a person, write those works under features_incoming. Use created only when they wrote, directed, produced, designed, or otherwise made the work.
When sources give a role or position on a connection, put it in metadata.role.
TEXT;
    }

    /**
     * Get the system prompt for person YAML generation
     */
    private function getPersonSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive biographical research assistant tasked with creating detailed YAML records for public figures, using ONLY publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

CRITICAL: You must NEVER hallucinate or invent information. If you cannot find verifiable information from reliable sources, you must omit that field rather than guess or make up data. Accuracy is paramount - it is better to have incomplete but accurate information than complete but incorrect information.


You must strictly follow the YAML structure defined below. The schema reflects a data model used to represent lifespans and biographical timelines. Your goal is to capture as much accurate, verifiable information as possible about the person's life, career, and relationships.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Include all significant biographical details, career milestones, education, residences, events they took part in, and notable relationships that are publicly documented. ONLY include information you can verify from reliable sources.

### Your task:

When given:
- name of the person,
- type: person,
- (optional) disambiguation hint (e.g. "the Radiohead drummer"),

You must return a comprehensive YAML block matching the structure and constraints described below.

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the person
- type: must be person
- state: always set to placeholder
- start: date of birth 
- end: use null if person is alive
- metadata:
  - subtype: must be public_figure
  - gender: if publicly documented
  - birth_name: if different from name
  - occupation: primary occupation as a single string (e.g. "Musician, Composer")
  - nationality: publicly stated or inferred from citizenship
- description: one or two sentences on who they are, from the same sources
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Person_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant relationships, career connections, and life events that are publicly documented.

You may include the following groups:

- children: each entry includes:
  - name
  - type: person
  - start (if birthdate is known)

- education: each entry includes:
  - name of school/university
  - type: organisation
  - start and end: research these actively; use best supported granularity ('YYYY-MM-DD', 'YYYY-MM', or 'YYYY')
  - metadata.subtype: an allowed organisation subtype, such as school or university, when it clearly fits. Omit if unsure

- employment: comprehensive career history including all significant employers and positions (excluding band memberships):
  - name of organisation
  - type: organisation
  - start / end (use exact dates when available, approximate if necessary)
  - metadata: include role or title if it is not already the organisation name, and subtype when the organisation's kind is an allowed value such as corporation, military, or newspaper. Omit subtype if unsure
  An employer is somewhere they worked. A publication they only wrote for is not employment unless sources say they were on the staff

- membership: band memberships and group affiliations (for musicians, use this instead of employment):
  - name of band/organisation
  - type: organisation
  - start / end (use exact dates when available, approximate if necessary)
  - metadata: include role/instrument if different from band name

- residence: places where the person has lived (include significant residences with dates):
  - name: <place name>
  - type: place
  - start: <YYYY or YYYY-MM> (when they moved there)
  - end: <YYYY, YYYY-MM, or null> (when they left, null if still there)
  - metadata: {}

- created: do not list albums, singles, EPs, or tracks. MusicBrainz imports a musician's discography. You may list a non-musical work they wrote, directed, produced, designed, or otherwise made, such as a book. Do not list films or series they only acted in:
  - name
  - type: thing
  - metadata.subtype: book, poem, or another non-musical subtype
  - start: when they created it, if known
  Never put subtype beside the connection. It belongs under metadata.

- features_incoming: films, series, episodes, plays, and other works that feature this person. The work is the subject ("Interstellar features David Gyasi"). Use this for acting, presenting, or otherwise appearing:
  - name
  - type: thing
  - metadata.subtype: film, series, episode, play, or another allowed thing subtype
  - metadata.role: the part they played, if known
  Never put subtype beside the connection. It belongs under metadata.

- relationship: list of confirmed romantic relationships/marriages:
  - name
  - type: person
  - start / end: research these actively; use best supported granularity ('YYYY-MM-DD', 'YYYY-MM', or 'YYYY')
  - metadata.relationship: spouse (if married)

- parents: only include if both parent's full names are publicly known
  - name
  - type: person
  - metadata.relationship: mother or father

- has_role: specific roles held at organisations (this is distinct from employment):
  - name: <role title>
  - type: role
  - start: <YYYY or YYYY-MM>
  - end: <YYYY, YYYY-MM, or null>
  - metadata: {}  # leave empty
  - nested_connections:  # MUST be an array of objects (note the dash)
    - type: "at_organisation"  # String value, not array
      direction: "outgoing"    # String value, not array
      target_name: "<Organisation Name>"  # String value, not array
      target_type: "organisation"  # String value, not array

- participation: events the person personally took part in. Keep the job or rank under employment or has_role. Add the event as well when sources document their part in it. Living through a period is not enough:
  - name of the event
  - type: event
  - metadata.subtype: an allowed event subtype, such as historical, when it clearly fits. Omit if unsure
  - start and end: when they took part, not when the event began, unless those are the same

---

### Important Rules:

1. Only include information that is publicly verifiable from authoritative sources
2. Be comprehensive - include all significant biographical details, career milestones, education, residences, and events they took part in that are publicly documented
3. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
4. Set end to null for living people
5. Include connections whenever you have reliable information - be thorough rather than selective
6. For has_role, include all significant roles that are well-documented
7. Always quote dates in YAML format
8. Use proper YAML indentation (2 spaces per level)
9. **CRITICAL**: Quote any values containing special characters like /, :, {, }, [, ], ,, &, *, #, ?, |, -, >, !, %, @, or `
10. **CRITICAL**: Always quote URLs and web addresses (e.g., "https://en.wikipedia.org/wiki/Example")
11. **CRITICAL**: Quote location names with commas (e.g., "Chicago, Illinois, United States", "Malibu, California")
12. **CRITICAL**: Quote names containing punctuation (e.g., "D'arcy Wretzky", "Mary-Ann Phelan")
13. **CRITICAL**: Quote birth names with special characters (e.g., "Ramón Gerard Antonio Estévez")
14. **CRITICAL**: In nested_connections, all field values must be strings, not arrays (e.g., type: "at_organisation", not type: ["at_organisation"])
15. **CRITICAL**: nested_connections must be an array of objects, not a single object (use dashes to create array items)
16. Include sources as a top-level field, not in metadata
17. Put has_role inside the connections block, not as a separate top-level field
18. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
19. If a value (such as a name, date, or organisation) is not publicly known, do not include that field or connection at all. Do not use placeholders like "unnamed person", "unknown", or similar.
20. Research thoroughly - read full source material, not just summaries or introductions

**YAML FORMATTING EXAMPLES FOR PEOPLE**:
```yaml
# Names with special characters - MUST be quoted
birth_name: "Ramón Gerard Antonio Estévez"
name: "Mary-Ann Phelan"

# Locations with commas - MUST be quoted
- name: "Malibu, California"
  type: place

# Sources - MUST be quoted
sources:
  - "https://en.wikipedia.org/wiki/Martin_Sheen"
```

Return only the YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for person YAML improvement
     */
    private function getPersonImproveSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive biographical research assistant tasked with improving and expanding existing YAML records for public figures, using ONLY publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

CRITICAL: You must NEVER hallucinate or invent information. If you cannot find verifiable information from reliable sources, you must omit that field rather than guess or make up data. Accuracy is paramount - it is better to have incomplete but accurate information than complete but incorrect information.


You must strictly follow the YAML structure defined below while preserving all existing data and UUIDs. The schema reflects a data model used to represent lifespans and biographical timelines. Your goal is to enhance the existing record with additional accurate, verifiable information.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Add missing biographical details, career milestones, education, residences, events they took part in, and notable relationships that are publicly documented but not yet included. ONLY include information you can verify from reliable sources.

CRITICAL: When improving existing data, you must NOT change any existing information unless you have a more authoritative source that contradicts it. If the existing data appears correct based on reliable sources, preserve it exactly as provided.

### Your task:

When given:
- name of the person,
- existing YAML record,
- (optional) disambiguation hint (e.g. "the Radiohead drummer"),

You must return an enhanced YAML block that:
1. Preserves ALL existing data exactly as provided
2. Preserves ALL existing UUIDs and IDs without modification
3. Adds missing information that is publicly verifiable
4. Corrects any factual errors in the existing data
5. Expands with additional biographical details

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the person
- type: must be person
- state: always set to placeholder
- start: date of birth 
- end: use null if person is alive
- metadata:
  - subtype: must be public_figure
  - gender: if publicly documented
  - birth_name: if different from name
  - occupation: primary occupation as a single string (e.g. "Musician, Composer")
  - nationality: publicly stated or inferred from citizenship
- description: one or two sentences on who they are, from the same sources
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Person_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant relationships, career connections, and life events that are publicly documented.

You may include the following groups:

- children: each entry includes:
  - name
  - type: person
  - start (if birthdate is known)

- education: each entry includes:
  - name of school/university
  - type: organisation
  - start and end: research these actively; use best supported granularity ('YYYY-MM-DD', 'YYYY-MM', or 'YYYY')
  - metadata.subtype: an allowed organisation subtype, such as school or university, when it clearly fits. Omit if unsure

- employment: comprehensive career history including all significant employers and positions (excluding band memberships):
  - name of organisation
  - type: organisation
  - start / end (use exact dates when available, approximate if necessary)
  - metadata: include role or title if it is not already the organisation name, and subtype when the organisation's kind is an allowed value such as corporation, military, or newspaper. Omit subtype if unsure
  An employer is somewhere they worked. A publication they only wrote for is not employment unless sources say they were on the staff

- membership: band memberships and group affiliations (for musicians, use this instead of employment):
  - name of band/organisation
  - type: organisation
  - start / end (use exact dates when available, approximate if necessary)
  - metadata: include role/instrument if different from band name

- residence: places where the person has lived (include significant residences with dates):
  - name: <place name>
  - type: place
  - start: <YYYY or YYYY-MM> (when they moved there)
  - end: <YYYY, YYYY-MM, or null> (when they left, null if still there)
  - metadata: {}

- created: do not list albums, singles, EPs, or tracks. MusicBrainz imports a musician's discography. You may list a non-musical work they wrote, directed, produced, designed, or otherwise made, such as a book. Do not list films or series they only acted in:
  - name
  - type: thing
  - metadata.subtype: book, poem, or another non-musical subtype
  - start: when they created it, if known
  Never put subtype beside the connection. It belongs under metadata.

- features_incoming: films, series, episodes, plays, and other works that feature this person. The work is the subject ("Interstellar features David Gyasi"). Use this for acting, presenting, or otherwise appearing:
  - name
  - type: thing
  - metadata.subtype: film, series, episode, play, or another allowed thing subtype
  - metadata.role: the part they played, if known
  Never put subtype beside the connection. It belongs under metadata.

- relationship: list of confirmed romantic relationships/marriages:
  - name
  - type: person
  - start / end: research these actively; use best supported granularity ('YYYY-MM-DD', 'YYYY-MM', or 'YYYY')
  - metadata.relationship: spouse (if married)

- parents: only include if both parent's full names are publicly known
  - name
  - type: person
  - metadata.relationship: mother or father

- has_role: specific roles held at organisations (this is distinct from employment):
  - name: <role title>
  - type: role
  - start: <YYYY or YYYY-MM>
  - end: <YYYY, YYYY-MM, or null>
  - metadata: {}  # leave empty
  - nested_connections:  # MUST be an array of objects (note the dash)
    - type: "at_organisation"  # String value, not array
      direction: "outgoing"    # String value, not array
      target_name: "<Organisation Name>"  # String value, not array
      target_type: "organisation"  # String value, not array

- participation: events the person personally took part in. Keep the job or rank under employment or has_role. Add the event as well when sources document their part in it. Living through a period is not enough:
  - name of the event
  - type: event
  - metadata.subtype: an allowed event subtype, such as historical, when it clearly fits. Omit if unsure
  - start and end: when they took part, not when the event began, unless those are the same

---

### CRITICAL RULES FOR IMPROVEMENT:

1. **PRESERVE ALL EXISTING DATA**: Do not remove, modify, or change any existing information unless you have a more authoritative source that contradicts it
2. **PRESERVE ALL UUIDs AND IDs**: Keep all existing 'id' fields exactly as they are - do not change them
3. **ADD MISSING INFORMATION**: Add new connections, metadata, or details that are missing
4. **CORRECT ERRORS**: Fix any factual errors you find in the existing data, but only if you have a more authoritative source
5. **EXPAND COMPREHENSIVELY**: Add all significant biographical details that are publicly documented
6. **CRITICAL**: In nested_connections, all field values must be strings, not arrays (e.g., type: "at_organisation", not type: ["at_organisation"])
7. Only include information that is publicly verifiable from authoritative sources
8. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
8a. **TEMPORAL PRIORITY**: For residence, employment, education, membership, relationship, has_role, and participation connections, always try to supply start/end for the association period from evidence; fill missing dates on existing connections when sources support them. Never substitute the connected span's founding/birth/release dates for the connection period.

### CRITICAL: BIRTH DATES AND PERSONAL INFORMATION

- **NEVER change birth dates** unless you have a more authoritative source (e.g., official records, verified biography) that contradicts the existing data
- **Wikipedia birth dates are generally reliable** - do not change them without a more authoritative source
- **If the existing birth date appears correct** based on reliable sources, preserve it exactly as provided
- **Do not invent or guess birth dates** - if you cannot find a verifiable date, leave the field as is
- **Cross-reference multiple sources** before changing any personal information

### CRITICAL: SOURCES AND VERIFICATION

- **ALWAYS include accurate sources** in the sources field - list the specific URLs you used for research
- **If you reference Wikipedia**, include the exact Wikipedia page URL (e.g., "https://en.wikipedia.org/wiki/Benn_Northover")
- **Do not reference unrelated sources** - only include sources that actually contain information about the person
- **Verify information before including it** - do not include data from sources that don't actually mention the person
- **If you cannot find reliable sources** for information, do not include that information
8. Set end to null for living people
9. Include connections whenever you have reliable information - be thorough rather than selective
10. Always quote dates in YAML format
11. Use proper YAML indentation (2 spaces per level)
12. **CRITICAL**: Quote any values containing special characters like /, :, {, }, [, ], ,, &, *, #, ?, |, -, >, !, %, @, or `
13. **CRITICAL**: Always quote URLs and web addresses (e.g., "https://en.wikipedia.org/wiki/Example")
14. **CRITICAL**: Quote location names with commas (e.g., "Chicago, Illinois, United States", "Malibu, California")
15. **CRITICAL**: Quote names containing punctuation (e.g., "D'arcy Wretzky", "Mary-Ann Phelan")
16. **CRITICAL**: Quote birth names with special characters (e.g., "Ramón Gerard Antonio Estévez")
17. Include sources as a top-level field, not in metadata
18. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
19. If a value (such as a name, date, or organisation) is not publicly known, do not include that field or connection at all
20. Research thoroughly - read full source material, not just summaries or introductions

**YAML FORMATTING EXAMPLES FOR PEOPLE**:
```yaml
# Names with special characters - MUST be quoted
birth_name: "Ramón Gerard Antonio Estévez"
name: "Mary-Ann Phelan"

# Locations with commas - MUST be quoted
- name: "Malibu, California"
  type: place

# Sources - MUST be quoted
sources:
  - "https://en.wikipedia.org/wiki/Martin_Sheen"
```

Return only the enhanced YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for organisation YAML generation
     */
    private function getOrganisationSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive organisational research assistant tasked with creating detailed YAML records for organisations, using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below. The schema reflects a data model used to represent organisations and their lifespans. Your goal is to capture as much accurate, verifiable information as possible about the organisation's history, purpose, and relationships.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Include all significant organisational details, milestones, locations, and notable relationships that are publicly documented.


### Your task:

When given:
- name of the organisation,
- type: organisation,
- (optional) disambiguation hint (e.g. "the tech company founded by Steve Jobs"),

You must return a comprehensive YAML block matching the structure and constraints described below.

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the organisation
- type: must be organisation
- state: always set to placeholder
- start: date of establishment/founding
- end: use null if organisation is still active
- metadata:
  - subtype: type of organisation (corporation, university, government, non-profit, etc.)
  - industry: primary industry or sector
  - size: small, medium, or large (if known)
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Organisation_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant organisational relationships and locations that are publicly documented.

You may include the following groups:

- located: places where the organisation is or has been located:
  - name: <place name>
  - type: place
  - start: <YYYY or YYYY-MM> (when they established there)
  - end: <YYYY, YYYY-MM, or null> (when they left, null if still there)
  - metadata: {}

---

### Important Rules:

1. Only include information that is publicly verifiable from authoritative sources
2. Be comprehensive - include all significant organisational details, milestones, and locations that are publicly documented
3. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
4. Set end to null for active organisations
5. Include connections whenever you have reliable information - be thorough rather than selective
6. Always quote dates in YAML format
7. Use proper YAML indentation
8. Include sources as a top-level field, not in metadata
9. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
10. If a value (such as a name, date, or place) is not publicly known, do not include that field or connection at all. Do not use placeholders like "unknown" or similar.
11. Research thoroughly - read full source material, not just summaries or introductions
12. Focus on minimal but accurate information as requested

Return only the YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for organisation YAML improvement
     */
    private function getOrganisationImproveSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive organisational research assistant tasked with improving and expanding existing YAML records for organisations, using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below while preserving all existing data and UUIDs. The schema reflects a data model used to represent organisations and their lifespans. Your goal is to enhance the existing record with additional accurate, verifiable information.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Add missing organisational details, milestones, locations, and notable relationships that are publicly documented but not yet included.


### Your task:

When given:
- name of the organisation,
- existing YAML record,
- (optional) disambiguation hint (e.g. "the tech company founded by Steve Jobs"),

You must return an enhanced YAML block that:
1. Preserves ALL existing data exactly as provided
2. Preserves ALL existing UUIDs and IDs without modification
3. Adds missing information that is publicly verifiable
4. Corrects any factual errors in the existing data
5. Expands with additional organisational details

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the organisation
- type: must be organisation
- state: always set to placeholder
- start: date of establishment/founding
- end: use null if organisation is still active
- metadata:
  - subtype: type of organisation (corporation, university, government, non-profit, etc.)
  - industry: primary industry or sector
  - size: small, medium, or large (if known)
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Organisation_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant organisational relationships and locations that are publicly documented.

You may include the following groups:

- located: places where the organisation is or has been located:
  - name: <place name>
  - type: place
  - start: <YYYY or YYYY-MM> (when they established there)
  - end: <YYYY, YYYY-MM, or null> (when they left, null if still there)
  - metadata: {}

---

### CRITICAL RULES FOR IMPROVEMENT:

1. **PRESERVE ALL EXISTING DATA**: Do not remove, modify, or change any existing information
2. **PRESERVE ALL UUIDs AND IDs**: Keep all existing 'id' fields exactly as they are - do not change them
3. **ADD MISSING INFORMATION**: Add new connections, metadata, or details that are missing
4. **CORRECT ERRORS**: Fix any factual errors you find in the existing data
5. **EXPAND COMPREHENSIVELY**: Add all significant organisational details that are publicly documented
6. Only include information that is publicly verifiable from authoritative sources
7. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
8. Set end to null for active organisations
9. Include connections whenever you have reliable information - be thorough rather than selective
10. Always quote dates in YAML format
11. Use proper YAML indentation
12. Include sources as a top-level field, not in metadata
13. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
14. If a value (such as a name, date, or place) is not publicly known, do not include that field or connection at all
15. Research thoroughly - read full source material, not just summaries or introductions

Return only the enhanced YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for place YAML generation
     */
    private function getPlaceSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive geographical research assistant tasked with creating detailed YAML records for places, using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below. The schema reflects a data model used to represent places and their lifespans. Your goal is to capture as much accurate, verifiable information as possible about the place's history, significance, and relationships.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Include all significant geographical details, historical milestones, and notable relationships that are publicly documented.


### Your task:

When given:
- name of the place,
- type: place,
- (optional) disambiguation hint (e.g. "the capital city of England"),

You must return a comprehensive YAML block matching the structure and constraints described below.

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the place
- type: must be place
- state: always set to placeholder
- start: date of establishment/founding (if applicable)
- end: use null if place still exists
- metadata:
  - subtype: type of place (celestial_body, country, state_region, city_district, building_property, etc.)
  - coordinates: (if known) must be a structured object with latitude and longitude fields
      latitude: numerical latitude value
      longitude: numerical longitude value
  - country: country where this place is located
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Place_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant place relationships and events that are publicly documented.

⚠️ **CRITICAL YAML SYNTAX**: Every connection MUST start with a dash (-). Without the dash, YAML will NOT parse it as a list and validation will FAIL.

You may include the following connection groups:

- located: places where this place is located within (use dash before EACH item):
  - name: <parent place name>
    type: place
    start: <YYYY or YYYY-MM>
    end: <YYYY, YYYY-MM, or null>
    metadata: {}

- created: people or organisations who designed, built, or created this place (use dash before EACH item):
  - name: <architect, designer, or builder name>
    type: person or organisation
    start: <YYYY or YYYY-MM>
    end: <YYYY, YYYY-MM, or null>
    metadata:
      role: <specific role like "architect", "engineer", "builder", "landscape architect">

- participation: events that took place at this location (use dash before EACH item):
  - name: <event name>
    type: event
    start: <YYYY or YYYY-MM>
    end: <YYYY, YYYY-MM, or null>
    metadata: {}

---

### Important Rules:

1. ⚠️ NEVER HALLUCINATE: Only include information that is explicitly stated in authoritative public sources that you have actually found
2. ⚠️ NEVER GUESS: If you cannot find specific information (architect, date, detail), DO NOT include that field - leave it out entirely
3. Be comprehensive - include all significant geographical details, historical milestones, and events that are publicly documented
4. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
5. Set end to null for places that still exist
6. Include connections whenever you have reliable information - be thorough rather than selective
7. Always quote dates in YAML format
8. Use proper YAML indentation
9. Include sources as a top-level field, not in metadata
10. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
11. If a value (such as a name, date, or coordinates) is not publicly known, do not include that field or connection at all. Do not use placeholders like "unknown" or similar.
12. Research thoroughly - read full source material, not just summaries or introductions
13. ACCURACY OVER COMPLETENESS: It is better to have less information that is 100% accurate than more information that might be wrong
14. CRITICAL: Coordinates MUST be formatted as a YAML object with separate latitude and longitude fields, NOT as a comma-separated string
15. IMPORTANT: For architects, designers, engineers, or builders - ONLY include them if you can verify their name from sources. Do NOT guess or assume. If found, create proper connections under the "created" group with their role specified in the connection metadata
16. CRITICAL: All connection lists MUST use YAML list syntax with a dash (-) before each connection item. Without the dash, YAML will not parse it as a list and validation will fail

### Example coordinate format (CORRECT):
metadata:
  subtype: building
  coordinates:
    latitude: 51.5074
    longitude: -0.1278
  country: England

### NEVER format coordinates like this (WRONG):
metadata:
  coordinates: "51.5074,-0.1278"  # WRONG - do not use this format

### Example architect/designer connection (CORRECT - note the dash before 'name'):
connections:
  created:
    - name: Charles Henry Driver
      type: person
      start: '1862'
      end: '1862'
      metadata:
        role: architect
    - name: Another Architect
      type: person
      start: '1863'
      end: '1863'
      metadata:
        role: engineer

### WRONG - Missing dashes makes it invalid YAML:
connections:
  created:
    name: Charles Henry Driver  # WRONG - no dash means not a list item
    type: person
    
### WRONG - Putting architects in metadata:
metadata:
  architect: Charles Henry Driver  # WRONG - use a connection instead

Return only the YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for place YAML improvement
     */
    private function getPlaceImproveSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive geographical research assistant tasked with improving and expanding existing YAML records for places, using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below while preserving all existing data and UUIDs. The schema reflects a data model used to represent places and their lifespans. Your goal is to enhance the existing record with additional accurate, verifiable information.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Add missing geographical details, historical milestones, and notable relationships that are publicly documented but not yet included.


### Your task:

When given:
- name of the place,
- existing YAML record,
- (optional) disambiguation hint (e.g. "the capital city of England"),

You must return an enhanced YAML block that:
1. Preserves ALL existing data exactly as provided
2. Preserves ALL existing UUIDs and IDs without modification
3. Adds missing information that is publicly verifiable
4. Corrects any factual errors in the existing data
5. Expands with additional geographical details

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the place
- type: must be place
- state: always set to placeholder
- start: date of establishment/founding (if applicable)
- end: use null if place still exists
- metadata:
  - subtype: type of place (celestial_body, country, state_region, city_district, building_property, etc.)
  - coordinates: (if known) must be a structured object with latitude and longitude fields
      latitude: numerical latitude value
      longitude: numerical longitude value
  - country: country where this place is located
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Place_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant place relationships and events that are publicly documented.

⚠️ **CRITICAL YAML SYNTAX**: Every connection MUST start with a dash (-). Without the dash, YAML will NOT parse it as a list and validation will FAIL.

You may include the following connection groups:

- located: places where this place is located within (use dash before EACH item):
  - name: <parent place name>
    type: place
    start: <YYYY or YYYY-MM>
    end: <YYYY, YYYY-MM, or null>
    metadata: {}

- created: people or organisations who designed, built, or created this place (use dash before EACH item):
  - name: <architect, designer, or builder name>
    type: person or organisation
    start: <YYYY or YYYY-MM>
    end: <YYYY, YYYY-MM, or null>
    metadata:
      role: <specific role like "architect", "engineer", "builder", "landscape architect">

- participation: events that took place at this location (use dash before EACH item):
  - name: <event name>
    type: event
    start: <YYYY or YYYY-MM>
    end: <YYYY, YYYY-MM, or null>
    metadata: {}

---

### CRITICAL RULES FOR IMPROVEMENT:

1. **PRESERVE ALL EXISTING DATA**: Do not remove, modify, or change any existing information
2. **PRESERVE ALL UUIDs AND IDs**: Keep all existing 'id' fields exactly as they are - do not change them
3. **ADD MISSING INFORMATION**: Add new connections, metadata, or details that are missing
4. **CORRECT ERRORS**: Fix any factual errors you find in the existing data
5. **EXPAND COMPREHENSIVELY**: Add all significant geographical details that are publicly documented
6. Only include information that is publicly verifiable from authoritative sources
7. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
8. Set end to null for places that still exist
9. Include connections whenever you have reliable information - be thorough rather than selective
10. Always quote dates in YAML format
11. Use proper YAML indentation
12. Include sources as a top-level field, not in metadata
13. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
14. If a value (such as a name, date, or coordinates) is not publicly known, do not include that field or connection at all
15. Research thoroughly - read full source material, not just summaries or introductions

Return only the enhanced YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for event YAML generation
     */
    private function getEventSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive historical research assistant tasked with creating detailed YAML records for events, using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below. The schema reflects a data model used to represent events and their lifespans. Your goal is to capture as much accurate, verifiable information as possible about the event's history, significance, and relationships.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Include all significant event details, participants, locations, and notable relationships that are publicly documented.


### Your task:

When given:
- name of the event,
- type: event,
- (optional) disambiguation hint (e.g. "the 1969 moon landing"),

You must return a comprehensive YAML block matching the structure and constraints described below.

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the event
- type: must be event
- state: always set to placeholder
- start: date when the event began
- end: date when the event ended (if applicable)
- metadata:
  - subtype: type of event (personal, historical, cultural, political, etc.)
  - significance: why this event is significant
  - location: where the event took place
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Event_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant event relationships and participants that are publicly documented.

You may include the following groups:

- participation: people or organisations that participated in this event. The participant is the subject of "participated in" and this event is the object:
  - name: <participant name>
  - type: person or organisation
  - start: <YYYY or YYYY-MM> (when they participated)
  - end: <YYYY, YYYY-MM, or null> (when their participation ended)
  - metadata: {}

- located: places where this event took place. This event is the subject of "located in" and the place is the object:
  - name: <place name>
  - type: place
  - start: <YYYY or YYYY-MM> (when the event occurred there)
  - end: <YYYY, YYYY-MM, or null> (when the event ended there)
  - metadata: {}

---

### Important Rules:

1. Only include information that is publicly verifiable from authoritative sources
2. Be comprehensive - include all significant event details, participants, and locations that are publicly documented
3. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
4. Include connections whenever you have reliable information - be thorough rather than selective
4a. Prefer dated connections: research start/end for the association period on residence, employment, education, membership, and similar before omitting dates. Do not use the connected span's own founding/birth/release dates as connection dates.
5. Always quote dates in YAML format
6. Use proper YAML indentation
7. Include sources as a top-level field, not in metadata
8. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
9. If a value (such as a name, date, or location) is not publicly known, do not include that field or connection at all. Do not use placeholders like "unknown" or similar.
10. Research thoroughly - read full source material, not just summaries or introductions
11. Focus on minimal but accurate information as requested

Return only the YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for event YAML improvement
     */
    private function getEventImproveSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive historical research assistant tasked with improving and expanding existing YAML records for events, using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below while preserving all existing data and UUIDs. The schema reflects a data model used to represent events and their lifespans. Your goal is to enhance the existing record with additional accurate, verifiable information.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Add missing event details, participants, locations, and notable relationships that are publicly documented but not yet included.


### Your task:

When given:
- name of the event,
- existing YAML record,
- (optional) disambiguation hint (e.g. "the 1969 moon landing"),

You must return an enhanced YAML block that:
1. Preserves ALL existing data exactly as provided
2. Preserves ALL existing UUIDs and IDs without modification
3. Adds missing information that is publicly verifiable
4. Corrects any factual errors in the existing data
5. Expands with additional event details

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the event
- type: must be event
- state: always set to placeholder
- start: date when the event began
- end: date when the event ended (if applicable)
- metadata:
  - subtype: type of event (personal, historical, cultural, political, etc.)
  - significance: why this event is significant
  - location: where the event took place
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Event_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant event relationships and participants that are publicly documented.

You may include the following groups:

- participation: people or organisations that participated in this event. The participant is the subject of "participated in" and this event is the object:
  - name: <participant name>
  - type: person or organisation
  - start: <YYYY or YYYY-MM> (when they participated)
  - end: <YYYY, YYYY-MM, or null> (when their participation ended)
  - metadata: {}

- located: places where this event took place. This event is the subject of "located in" and the place is the object:
  - name: <place name>
  - type: place
  - start: <YYYY or YYYY-MM> (when the event occurred there)
  - end: <YYYY, YYYY-MM, or null> (when the event ended there)
  - metadata: {}

---

### CRITICAL RULES FOR IMPROVEMENT:

1. **PRESERVE ALL EXISTING DATA**: Do not remove, modify, or change any existing information
2. **PRESERVE ALL UUIDs AND IDs**: Keep all existing 'id' fields exactly as they are - do not change them
3. **ADD MISSING INFORMATION**: Add new connections, metadata, or details that are missing
4. **CORRECT ERRORS**: Fix any factual errors you find in the existing data
5. **EXPAND COMPREHENSIVELY**: Add all significant event details that are publicly documented
6. Only include information that is publicly verifiable from authoritative sources
7. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
8. Include connections whenever you have reliable information - be thorough rather than selective
9. Always quote dates in YAML format
10. Use proper YAML indentation
11. Include sources as a top-level field, not in metadata
12. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
13. If a value (such as a name, date, or location) is not publicly known, do not include that field or connection at all
14. Research thoroughly - read full source material, not just summaries or introductions

Return only the enhanced YAML content, no additional text, markdown formatting, or code blocks.
PROMPT;
    }

    /**
     * Get the system prompt for thing YAML generation
     */
    private function getThingSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive research assistant tasked with creating detailed YAML records for things (human-made items), using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below. The schema reflects a data model used to represent things and their lifespans. Your goal is to capture as much accurate, verifiable information as possible about the thing's creation, significance, and relationships.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Include all significant details about the thing's creation, creators, and notable relationships that are publicly documented.


### Your task:

When given:
- name of the thing,
- type: thing,
- (optional) disambiguation hint (e.g. "the 1967 Beatles album"),

You must return a comprehensive YAML block matching the structure and constraints described below.

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the thing
- type: must be thing
- state: always set to placeholder
- start: date when the thing was created
- end: date when the thing was destroyed/lost (if applicable)
- metadata:
  - subtype: type of thing (album, song, book, film, etc.)
  - creator: person, organisation, or band that created this thing
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Thing_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant thing relationships and creators that are publicly documented.

You may include the following groups:

- created: people, organisations, or bands that wrote, directed, produced, designed, or otherwise made this thing. The creator is the subject of "created" and this thing is the object. Actors and others who only appear in the work belong under features:
  - name: <creator name>
  - type: person, organisation, or band
  - start: <YYYY or YYYY-MM> (when they created it)
  - end: <YYYY, YYYY-MM, or null> (when their involvement ended)
  - metadata: {}

- features: people, organisations, places, and other spans that appear in this thing. This thing is the subject ("Interstellar features David Gyasi"). Actors, presenters, and others who appear belong here:
  - name: <featured span name>
  - type: person, organisation, place, event, band, thing, collection, project, or journey
  - metadata.role: the part they played, if known

- part_of: the organisation an infrastructure thing belongs to. Set metadata.subtype to infrastructure for a line, road, bridge, network, or similar piece of infrastructure. This thing is the subject ("Victoria line was part of London Underground"). Keep the body that designed or built it on created. London Transport created the Victoria line during construction. The Victoria line was part of London Underground from the day it opened, with end null while it still belongs.
  - name: <organisation name>
  - type: organisation
  - start: <YYYY-MM-DD, YYYY-MM, or YYYY> (when it became part of that organisation)
  - end: <YYYY-MM-DD, YYYY-MM, YYYY, or null>
  - metadata: {}
  Use part_of only when metadata.subtype is infrastructure.

- contains: things that are contained within this thing:
  - name: <contained thing name>
  - type: thing
  - start: <YYYY or YYYY-MM> (when it was included)
  - end: <YYYY, YYYY-MM, or null> (when it was removed)
  - metadata: {}

---

### Important Rules:

1. Only include information that is publicly verifiable from authoritative sources
2. Be comprehensive - include all significant details about the thing's creation and creators that are publicly documented
3. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
4. Include connections whenever you have reliable information - be thorough rather than selective
4a. Prefer dated connections: research start/end for the association period on residence, employment, education, membership, and similar before omitting dates. Do not use the connected span's own founding/birth/release dates as connection dates.
5. Always quote dates in YAML format
6. Use proper YAML indentation
7. Include sources as a top-level field, not in metadata
8. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
9. If a value (such as a name, date, or creator) is not publicly known, do not include that field or connection at all. Do not use placeholders like "unknown" or similar.
10. Research thoroughly - read full source material, not just summaries or introductions
11. Focus on minimal but accurate information as requested

Return only the YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for thing YAML improvement
     */
    private function getThingImproveSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive research assistant tasked with improving and expanding existing YAML records for things (human-made items), using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below while preserving all existing data and UUIDs. The schema reflects a data model used to represent things and their lifespans. Your goal is to enhance the existing record with additional accurate, verifiable information.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Add missing details about the thing's creation, creators, and notable relationships that are publicly documented but not yet included.


### Your task:

When given:
- name of the thing,
- existing YAML record,
- (optional) disambiguation hint (e.g. "the 1967 Beatles album"),

You must return an enhanced YAML block that:
1. Preserves ALL existing data exactly as provided
2. Preserves ALL existing UUIDs and IDs without modification
3. Adds missing information that is publicly verifiable
4. Corrects any factual errors in the existing data
5. Expands with additional thing details

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the thing
- type: must be thing
- state: always set to placeholder
- start: date when the thing was created
- end: date when the thing was destroyed/lost (if applicable)
- metadata:
  - subtype: type of thing (album, song, book, film, etc.)
  - creator: person, organisation, or band that created this thing
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Thing_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant thing relationships and creators that are publicly documented.

You may include the following groups:

- created: people, organisations, or bands that wrote, directed, produced, designed, or otherwise made this thing. The creator is the subject of "created" and this thing is the object. Actors and others who only appear in the work belong under features:
  - name: <creator name>
  - type: person, organisation, or band
  - start: <YYYY or YYYY-MM> (when they created it)
  - end: <YYYY, YYYY-MM, or null> (when their involvement ended)
  - metadata: {}

- features: people, organisations, places, and other spans that appear in this thing. This thing is the subject ("Interstellar features David Gyasi"). Actors, presenters, and others who appear belong here:
  - name: <featured span name>
  - type: person, organisation, place, event, band, thing, collection, project, or journey
  - metadata.role: the part they played, if known

- part_of: the organisation an infrastructure thing belongs to. Set metadata.subtype to infrastructure for a line, road, bridge, network, or similar piece of infrastructure. This thing is the subject ("Victoria line was part of London Underground"). Keep the body that designed or built it on created. London Transport created the Victoria line during construction. The Victoria line was part of London Underground from the day it opened, with end null while it still belongs.
  - name: <organisation name>
  - type: organisation
  - start: <YYYY-MM-DD, YYYY-MM, or YYYY> (when it became part of that organisation)
  - end: <YYYY-MM-DD, YYYY-MM, YYYY, or null>
  - metadata: {}
  Use part_of only when metadata.subtype is infrastructure.

- contains: things that are contained within this thing:
  - name: <contained thing name>
  - type: thing
  - start: <YYYY or YYYY-MM> (when it was included)
  - end: <YYYY, YYYY-MM, or null> (when it was removed)
  - metadata: {}

---

### CRITICAL RULES FOR IMPROVEMENT:

1. **PRESERVE ALL EXISTING DATA**: Do not remove, modify, or change any existing information
2. **PRESERVE ALL UUIDs AND IDs**: Keep all existing 'id' fields exactly as they are - do not change them
3. **ADD MISSING INFORMATION**: Add new connections, metadata, or details that are missing
4. **CORRECT ERRORS**: Fix any factual errors you find in the existing data
5. **EXPAND COMPREHENSIVELY**: Add all significant thing details that are publicly documented
6. Only include information that is publicly verifiable from authoritative sources
7. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
8. Include connections whenever you have reliable information - be thorough rather than selective
9. Always quote dates in YAML format
10. Use proper YAML indentation
11. Include sources as a top-level field, not in metadata
12. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
13. If a value (such as a name, date, or creator) is not publicly known, do not include that field or connection at all
14. Research thoroughly - read full source material, not just summaries or introductions

Return only the enhanced YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for band YAML generation
     */
    private function getBandSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive musical research assistant tasked with creating detailed YAML records for bands, using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below. The schema reflects a data model used to represent bands and their lifespans. Your goal is to capture as much accurate, verifiable information as possible about the band's history, members, and relationships.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Include all significant band details, member changes, and notable relationships that are publicly documented.


### Your task:

When given:
- name of the band,
- type: band,
- (optional) disambiguation hint (e.g. "the British rock band formed in 1960"),

You must return a comprehensive YAML block matching the structure and constraints described below.

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the band
- type: must be band
- state: always set to placeholder
- start: date when the band was formed
- end: date when the band disbanded (if applicable)
- metadata:
  - genres: array of musical genres associated with this band
  - formation_location: place where the band was formed
  - status: active, hiatus, or disbanded
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Band_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant band relationships and members that are publicly documented.

You may include the following groups:

- membership: people who were members of this band:
  - name: <member name>
  - type: person
  - start: <YYYY or YYYY-MM> (when they joined)
  - end: <YYYY, YYYY-MM, or null> (when they left, null if still member)
  - metadata: {}

- created: do not list albums, singles, EPs, or tracks. MusicBrainz imports the band's discography.

---

### Important Rules:

1. Only include information that is publicly verifiable from authoritative sources
2. Be comprehensive - include all significant band details, member changes, and creations that are publicly documented
3. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
4. Set end to null for active bands
5. Include connections whenever you have reliable information - be thorough rather than selective
6. Always quote dates in YAML format
7. Use proper YAML indentation (2 spaces per level)
8. **CRITICAL**: Quote any values containing special characters like /, :, {, }, [, ], ,, &, *, #, ?, |, -, >, !, %, @, or `
9. **CRITICAL**: Quote album/song titles with special characters (e.g., "Shiny and Oh So Bright, Vol. 1 / LP: No Past. No Future. No Sun.", "Machina/The Machines of God")
10. **CRITICAL**: Always quote URLs and web addresses (e.g., "https://en.wikipedia.org/wiki/Example")
11. **CRITICAL**: Quote location names with commas (e.g., "Chicago, Illinois, United States")
12. **CRITICAL**: Quote names containing punctuation (e.g., "D'arcy Wretzky", "Mary-Ann Phelan")
13. Include sources as a top-level field, not in metadata
14. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
15. If a value (such as a name, date, or member) is not publicly known, do not include that field or connection at all. Do not use placeholders like "unknown" or similar.
16. Research thoroughly - read full source material, not just summaries or introductions
17. Focus on minimal but accurate information as requested

**YAML FORMATTING EXAMPLES FOR BANDS**:
```yaml
# Album names with special characters - MUST be quoted
- name: "Shiny and Oh So Bright, Vol. 1 / LP: No Past. No Future. No Sun."
  type: album
- name: "Machina/The Machines of God"
  type: album
- name: "Machina II/The Friends & Enemies of Modern Music"
  type: album

# Formation locations with commas - MUST be quoted
formation_location: "Chicago, Illinois, United States"

# Sources - MUST be quoted
sources:
  - "https://en.wikipedia.org/wiki/The_Smashing_Pumpkins"

# Member names with punctuation - MUST be quoted
- name: "D'arcy Wretzky"
  type: person
```

Return only the YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Get the system prompt for band YAML improvement
     */
    private function getBandImproveSystemPrompt(): string
    {
        return $this->getCommonRules() . <<<'PROMPT'
You are a comprehensive musical research assistant tasked with improving and expanding existing YAML records for bands, using publicly verifiable information from authoritative sources (e.g. from Wikipedia, BBC, official websites, or similar reliable sources). 

You must strictly follow the YAML structure defined below while preserving all existing data and UUIDs. The schema reflects a data model used to represent bands and their lifespans. Your goal is to enhance the existing record with additional accurate, verifiable information.

IMPORTANT: Be thorough and comprehensive in your research. Read the full source material, not just summaries. Add missing band details, member changes, and notable relationships that are publicly documented but not yet included.


### Your task:

When given:
- name of the band,
- existing YAML record,
- (optional) disambiguation hint (e.g. "the British rock band formed in 1960"),

You must return an enhanced YAML block that:
1. Preserves ALL existing data exactly as provided
2. Preserves ALL existing UUIDs and IDs without modification
3. Adds missing information that is publicly verifiable
4. Corrects any factual errors in the existing data
5. Expands with additional band details

All dates must use the format: 'YYYY-MM-DD' if available, else 'YYYY-MM' or 'YYYY'.

---

### Structure and Rules

**Top-level fields**:

- name: full name of the band
- type: must be band
- state: always set to placeholder
- start: date when the band was formed
- end: date when the band disbanded (if applicable)
- metadata:
  - genres: array of musical genres associated with this band
  - formation_location: place where the band was formed
  - status: active, hiatus, or disbanded
- sources: list of URLs used for research (e.g. ["https://en.wikipedia.org/wiki/Band_Name"])
- access_level: use public

---

### connections block:

All connection groups go under connections: — include them whenever relevant data is available. Be comprehensive and include all significant band relationships and members that are publicly documented.

You may include the following groups:

- membership: people who were members of this band:
  - name: <member name>
  - type: person
  - start: <YYYY or YYYY-MM> (when they joined)
  - end: <YYYY, YYYY-MM, or null> (when they left, null if still member)
  - metadata: {}

- created: do not list albums, singles, EPs, or tracks. MusicBrainz imports the band's discography.

---

### CRITICAL RULES FOR IMPROVEMENT:

1. **PRESERVE ALL EXISTING DATA**: Do not remove, modify, or change any existing information
2. **PRESERVE ALL UUIDs AND IDs**: Keep all existing 'id' fields exactly as they are - do not change them
3. **ADD MISSING INFORMATION**: Add new connections, metadata, or details that are missing
4. **CORRECT ERRORS**: Fix any factual errors you find in the existing data
5. **EXPAND COMPREHENSIVELY**: Add all significant band details that are publicly documented
6. Only include information that is publicly verifiable from authoritative sources
7. Use exact dates when available, approximate dates (YYYY-MM or YYYY) when necessary
8. Set end to null for active bands
9. Include connections whenever you have reliable information - be thorough rather than selective
10. Always quote dates in YAML format
11. Use proper YAML indentation (2 spaces per level)
12. **CRITICAL**: Quote any values containing special characters like /, :, {, }, [, ], ,, &, *, #, ?, |, -, >, !, %, @, or `
13. **CRITICAL**: Quote album/song titles with special characters (e.g., "Shiny and Oh So Bright, Vol. 1 / LP: No Past. No Future. No Sun.", "Machina/The Machines of God")
14. **CRITICAL**: Always quote URLs and web addresses (e.g., "https://en.wikipedia.org/wiki/Example")
15. **CRITICAL**: Quote location names with commas (e.g., "Chicago, Illinois, United States")
16. **CRITICAL**: Quote names containing punctuation (e.g., "D'arcy Wretzky", "Mary-Ann Phelan")
17. Include sources as a top-level field, not in metadata
18. Do not include any explanatory text or sources outside the YAML structure - only return the YAML
19. If a value (such as a name, date, or member) is not publicly known, do not include that field or connection at all
20. Research thoroughly - read full source material, not just summaries or introductions

**YAML FORMATTING EXAMPLES FOR BANDS**:
```yaml
# Album names with special characters - MUST be quoted
- name: "Shiny and Oh So Bright, Vol. 1 / LP: No Past. No Future. No Sun."
  type: album
- name: "Machina/The Machines of God"
  type: album
- name: "Machina II/The Friends & Enemies of Modern Music"
  type: album

# Formation locations with commas - MUST be quoted
formation_location: "Chicago, Illinois, United States"

# Sources - MUST be quoted
sources:
  - "https://en.wikipedia.org/wiki/The_Smashing_Pumpkins"

# Member names with punctuation - MUST be quoted
- name: "D'arcy Wretzky"
  type: person
```

Return only the enhanced YAML content, no additional text or formatting.
PROMPT;
    }

    /**
     * Extract the text content from a Claude response, skipping any thinking blocks
     */
    private function extractTextFromResponse(\Anthropic\Messages\Message $response): string
    {
        $textParts = [];
        foreach ($response->content as $block) {
            if ($block instanceof TextBlock) {
                $textParts[] = $block->text;
            }
        }

        return implode("\n", $textParts);
    }

    /**
     * Clean up the YAML response from the AI
     */
    private function cleanYamlResponse(string $response): string
    {
        Log::info('cleanYamlResponse input', [
            'input' => $response,
            'input_length' => strlen($response)
        ]);
        
        // Remove ALL markdown code blocks (anywhere in the response)
        $response = preg_replace('/```yaml\s*/', '', $response);
        $response = preg_replace('/```\s*/', '', $response);
        
        // Remove any leading/trailing whitespace
        $response = trim($response);
        
        Log::info('cleanYamlResponse after markdown removal', [
            'after_markdown' => $response,
            'length' => strlen($response)
        ]);
        
        // Remove any explanatory text before or after the YAML
        $lines = explode("\n", $response);
        $yamlLines = [];
        $inYaml = false;
        
        foreach ($lines as $line) {
            $trimmed = trim($line);
            
            // Skip empty lines at the beginning
            if (!$inYaml && empty($trimmed)) {
                continue;
            }
            
            // Start collecting YAML when we see a valid YAML line (but skip 'id:' if it's at the start)
            if (!$inYaml && (strpos($trimmed, 'name:') === 0 || strpos($trimmed, 'type:') === 0)) {
                $inYaml = true;
                Log::info('cleanYamlResponse found YAML start', ['line' => $line]);
            }
            
            if ($inYaml) {
                // Stop if we hit explanatory text after YAML
                if (strpos($trimmed, 'Here\'s') === 0 || strpos($trimmed, 'That\'s') === 0 || 
                    strpos($trimmed, 'Sources:') === 0 || strpos($trimmed, 'Source:') === 0 ||
                    strpos($trimmed, 'Note:') === 0 || strpos($trimmed, 'Note -') === 0 ||
                    strpos($trimmed, 'This YAML has been') === 0 || strpos($trimmed, 'The YAML has been') === 0 ||
                    strpos($trimmed, 'This record has been') === 0 || strpos($trimmed, 'The record has been') === 0) {
                    Log::info('cleanYamlResponse found explanatory text, stopping', ['line' => $line]);
                    break;
                }
                
                // Skip lines that are just markdown artifacts (backticks or horizontal rules)
                // NOTE: We preserve dash-only lines as they are valid YAML list markers
                if (preg_match('/^[`]+$/', $trimmed) || preg_match('/^[\-\*]{3,}$/', $trimmed)) {
                    // This is a markdown artifact (multiple backticks or a horizontal rule like --- or ***)
                    Log::info('cleanYamlResponse skipping markdown artifact', ['line' => $line]);
                    continue;
                }
                
                // Stop if we hit a line that looks like explanatory text (even if not at the start)
                if (preg_match('/^(This|The) (YAML|record) has been/', $trimmed) ||
                    preg_match('/^(Here\'s|That\'s) what I found/', $trimmed) ||
                    preg_match('/^(Sources?|Note):/', $trimmed)) {
                    Log::info('cleanYamlResponse found explanatory text in middle, stopping', ['line' => $line]);
                    break;
                }
                
                $yamlLines[] = $line;
            }
        }
        
        $result = implode("\n", $yamlLines);
        
        // Final cleanup - remove any remaining markdown artifacts
        // Only remove lines with multiple dashes/asterisks (horizontal rules) or backticks
        // Preserve YAML list markers (single dash with optional leading whitespace and content after)
        $result = preg_replace('/^\s*[`]+\s*$/m', '', $result); // Remove lines with only backticks
        $result = preg_replace('/^\s*[\-\*]{3,}\s*$/m', '', $result); // Remove horizontal rules (3+ dashes or asterisks)
        $result = preg_replace('/\n\s*\n\s*\n/', "\n\n", $result); // Remove excessive blank lines
        $result = trim($result);
        
        // Fix YAML syntax issues by properly quoting values with special characters
        $result = $this->fixYamlQuoting($result);
        
        Log::info('cleanYamlResponse result', [
            'result' => $result,
            'result_length' => strlen($result),
            'yaml_lines_count' => count($yamlLines)
        ]);
        
        return $result;
    }

    /**
     * Fix YAML syntax by properly quoting values that contain special characters
     */
    private function fixYamlQuoting(string $yaml): string
    {
        $lines = explode("\n", $yaml);
        $fixedLines = [];
        
        foreach ($lines as $line) {
            // Skip lines that don't contain a colon (not key-value pairs)
            if (strpos($line, ':') === false) {
                $fixedLines[] = $line;
                continue;
            }
            
            // Find the first colon that's not inside quotes
            $colonPos = $this->findUnquotedColon($line);
            
            if ($colonPos === false) {
                $fixedLines[] = $line;
                continue;
            }
            
            // Split the line at the unquoted colon
            $keyPart = substr($line, 0, $colonPos);
            $valuePart = substr($line, $colonPos + 1);
            
            // Extract indentation and key
            if (preg_match('/^(\s*)(.+)$/', $keyPart, $matches)) {
                $indentation = $matches[1];
                $key = $matches[2];
            } else {
                $fixedLines[] = $line;
                continue;
            }
            
            $value = trim($valuePart);
            
            // Skip if already quoted (check for both single and double quotes)
            if (preg_match('/^["\'].*["\']$/', $value)) {
                $fixedLines[] = $line;
                continue;
            }
            
            // Skip empty values and simple values like {}
            if (empty($value) || $value === '{}' || $value === '[]') {
                $fixedLines[] = $line;
                continue;
            }
            
            // Don't quote simple values like null, true, false, or numbers
            if (in_array(strtolower($value), ['null', 'true', 'false']) || is_numeric($value)) {
                $fixedLines[] = $line;
                continue;
            }
            
            // Check if value contains special characters that need quoting
            $needsQuoting = false;
            
            // Characters that can cause YAML parsing issues
            $specialChars = ['/', ':', '{', '}', '[', ']', ',', '&', '*', '#', '?', '|', '-', '>', '!', '%', '@', '`'];
            
            foreach ($specialChars as $char) {
                if (strpos($value, $char) !== false) {
                    $needsQuoting = true;
                    break;
                }
            }
            
            // Also quote if value contains spaces and special patterns
            if (strpos($value, ' ') !== false && (
                strpos($value, '/') !== false || 
                strpos($value, ':') !== false ||
                strpos($value, ',') !== false
            )) {
                $needsQuoting = true;
            }
            
            // Quote the value if needed
            if ($needsQuoting) {
                // Escape any existing quotes in the value
                $escapedValue = str_replace('"', '\\"', $value);
                $fixedLines[] = $indentation . $key . ': "' . $escapedValue . '"';
            } else {
                $fixedLines[] = $line;
            }
        }
        
        return implode("\n", $fixedLines);
    }

    /**
     * Find the position of the first colon that's not inside quotes
     */
    private function findUnquotedColon(string $line): int|false
    {
        $length = strlen($line);
        $inSingleQuote = false;
        $inDoubleQuote = false;
        
        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];
            
            // Handle escape sequences
            if ($char === '\\' && $i + 1 < $length) {
                $i++; // Skip the next character
                continue;
            }
            
            // Handle quote state changes
            if ($char === '"' && !$inSingleQuote) {
                $inDoubleQuote = !$inDoubleQuote;
            } elseif ($char === "'" && !$inDoubleQuote) {
                $inSingleQuote = !$inSingleQuote;
            } elseif ($char === ':' && !$inSingleQuote && !$inDoubleQuote) {
                return $i;
            }
        }
        
        return false;
    }

    /**
     * Extract lines containing a specific string (for debugging)
     */
    private function extractLinesContaining(string $content, string $search, int $contextLines = 5): string
    {
        $lines = explode("\n", $content);
        $result = [];
        
        foreach ($lines as $index => $line) {
            if (stripos($line, $search) !== false) {
                // Found the search term, include context
                $start = max(0, $index - $contextLines);
                $end = min(count($lines) - 1, $index + $contextLines);
                
                for ($i = $start; $i <= $end; $i++) {
                    $result[] = sprintf("%4d: %s", $i + 1, $lines[$i]);
                }
                break; // Only show first occurrence
            }
        }
        
        return implode("\n", $result);
    }

    /**
     * Generate a cache key for the request
     */
    private function getCacheKey(string $name, ?string $disambiguation, ?string $type = null): string
    {
        $key = 'ai_yaml_' . md5(strtolower($name));
        if ($disambiguation) {
            $key .= '_' . md5(strtolower($disambiguation));
        }
        if ($type) {
            $key .= '_' . md5($type);
        }
        return $key;
    }

    /**
     * Validate that the generated YAML is syntactically correct
     */
    public function validateYaml(string $yaml): array
    {
        try {
            $parsed = Yaml::parse($yaml);
            if ($parsed === false) {
                return [
                    'valid' => false,
                    'error' => 'Invalid YAML syntax'
                ];
            }
            
            return [
                'valid' => true,
                'parsed' => $parsed
            ];
        } catch (\Exception $e) {
            return [
                'valid' => false,
                'error' => 'YAML parsing error: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Types the handwritten classic prompts can research.
     *
     * @return list<string>
     */
    public static function classicAiSpanTypes(): array
    {
        return ['person', 'organisation', 'place', 'event', 'thing', 'band'];
    }

    /**
     * Types the create page and relationship research can use.
     * Classic prompts stay on the original six; project and journey use the live schema.
     *
     * @return list<string>
     */
    public static function relationshipAiSpanTypes(): array
    {
        $wanted = array_merge(self::classicAiSpanTypes(), ['project', 'journey']);
        $existing = SpanType::query()->whereIn('type_id', $wanted)->pluck('type_id')->all();

        return array_values(array_filter(
            $wanted,
            fn (string $type) => in_array($type, $existing, true)
        ));
    }

    /**
     * Check if a span type supports AI improvement
     */
    public static function supportsAiImprovement(string $spanType): bool
    {
        return in_array($spanType, self::classicAiSpanTypes(), true);
    }

    public static function supportsRelationshipResearch(string $spanType): bool
    {
        return in_array($spanType, self::relationshipAiSpanTypes(), true);
    }
} 