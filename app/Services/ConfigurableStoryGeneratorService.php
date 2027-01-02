<?php

namespace App\Services;

use App\Models\Span;
use App\Models\Connection;
use App\Support\PrecomputedSpanConnections;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class ConfigurableStoryGeneratorService
{
    protected $templates;
    protected $currentUser;
    protected $contextDate;

    /** Request-level cache for getResidences so we don't run the same query 3+ times per span. */
    private array $residencesCache = [];

    /** Request-level cache for getTracks so hasTracks and getTrackCount share one load. */
    private array $tracksCache = [];

    /** When set, story uses this instead of querying; avoids duplicate connection loads when controller already has them. */
    private ?PrecomputedSpanConnections $precomputedForStory = null;

    /** Family tree for the story subject, reused when the family card already walked it. */
    private ?array $familyDataForStory = null;

    /** Span id the current generateStory() call is about; familyData only applies to this person. */
    private ?string $storySubjectId = null;

    /** During (education phase) connections grouped by education connection-span id, for this story run. */
    private ?Collection $educationDuringByConnSpan = null;

    /** Nearest-city lookups for this story run, keyed by place span id. */
    private array $nearestCityNameCache = [];

    /** @var array<string, Span|null> */
    private array $nearestCitySpanCache = [];

    /** Siblings for this story run, keyed by person span id. */
    private array $siblingsCache = [];

    /** Place spans keyed by normalised city name, loaded once for this story. */
    private array $storyCitySpansByNormalisedName = [];

    public function __construct()
    {
        $this->templates = config('story_templates');
        $this->currentUser = auth()->user();
    }

    /**
     * Generate a story for a connection span (e.g., 'during' phase connection span)
     */
    private function generateConnectionSpanStory(Span $connectionSpan): ?array
    {
        // Find the connection that uses this span as its connection_span_id
        $connection = Connection::where('connection_span_id', $connectionSpan->id)->first();
        if (!$connection) {
            return null;
        }

        // Build connection story sentence exclusively here (no microstory)
        $sentence = '';
        if ($connection->type_id === 'during') {
            // Determine which end is the phase span (non-connection) and which end is the education connection span (type=connection)
            $phaseSpan = null;
            $educationConnSpan = null;
            if ($connection->parent && $connection->parent->type_id === 'connection') {
                $educationConnSpan = $connection->parent;
                $phaseSpan = $connection->child && $connection->child->type_id !== 'connection' ? $connection->child : $phaseSpan;
            }
            if ($connection->child && $connection->child->type_id === 'connection') {
                $educationConnSpan = $connection->child;
                $phaseSpan = $connection->parent && $connection->parent->type_id !== 'connection' ? $connection->parent : $phaseSpan;
            }

            // Resolve the person and organisation via the education connection that uses the education connection span
            $educationConn = $educationConnSpan
                ? Connection::where('type_id', 'education')
                    ->where('connection_span_id', $educationConnSpan->id)
                    ->with(['parent','child'])
                    ->first()
                : null;

            $person = $educationConn?->parent;       // subject
            $organisation = $educationConn?->child;  // object

            // Prefer dates from the current connection span; fallback to phase span dates
            $startHtml = $this->formatDateLink($connectionSpan->start_year, $connectionSpan->start_month, $connectionSpan->start_day);
            $endHtml = $this->formatDateLink($connectionSpan->end_year, $connectionSpan->end_month, $connectionSpan->end_day);
            if (!$startHtml && $phaseSpan) {
                $startHtml = $this->formatDateLink($phaseSpan->start_year, $phaseSpan->start_month, $phaseSpan->start_day);
            }
            if (!$endHtml && $phaseSpan) {
                $endHtml = $this->formatDateLink($phaseSpan->end_year, $phaseSpan->end_month, $phaseSpan->end_day);
            }

            $subjectHtml = $person
                ? \App\Support\SpanLink::html($person, $person->name, 'text-decoration-none', null, ['title' => $person->name])
                : 'They';
            $phaseHtml = $phaseSpan
                ? \App\Support\SpanLink::html($phaseSpan, $phaseSpan->name, 'text-decoration-none', null, ['title' => $phaseSpan->name])
                : 'a phase';
            $orgHtml = $organisation
                ? \App\Support\SpanLink::html($organisation, $organisation->name, 'text-decoration-none', null, ['title' => $organisation->name])
                : 'an organisation';

            $sentence = "$subjectHtml was in $phaseHtml at $orgHtml";
            if ($startHtml && $endHtml) {
                $sentence .= " between $startHtml and $endHtml.";
            } elseif ($startHtml) {
                $sentence .= " from $startHtml.";
            } else {
                $sentence .= ".";
            }
        } else {
            // Generic connection sentence for other connection types
            $subjectHtml = $connection->parent
                ? \App\Support\SpanLink::html($connection->parent, $connection->parent->name, 'text-decoration-none', null, ['title' => $connection->parent->name])
                : 'Subject';
            $objectHtml = $connection->child
                ? \App\Support\SpanLink::html($connection->child, $connection->child->name, 'text-decoration-none', null, ['title' => $connection->child->name])
                : 'object';
            
            $predicate = $connection->type?->forward_predicate ?? 'is connected to';
            if ($connection->type_id === 'has_role' && $connection->parent) {
                $predicate = $connection->getDatedPredicateFrom($connection->parent);
            }

            $sentence = "$subjectHtml $predicate $objectHtml";

            if ($connection->type_id === 'has_role') {
                $organisation = Connection::where('type_id', 'at_organisation')
                    ->where('parent_id', $connectionSpan->id)
                    ->with('child')
                    ->first()
                    ?->child;
                if ($organisation) {
                    $orgHtml = \App\Support\SpanLink::html($organisation, $organisation->name, 'text-decoration-none', null, ['title' => $organisation->name]);
                    $sentence .= " at $orgHtml";
                }
            }

            // Add date information if available
            if ($connectionSpan->start_year) {
                $startHtml = $this->formatDateLink($connectionSpan->start_year, $connectionSpan->start_month, $connectionSpan->start_day);
                if ($connectionSpan->end_year) {
                    if ($connectionSpan->hasIdenticalStartAndEndDates()) {
                        $preposition = $this->getGenericDatePreposition(
                            $connectionSpan->start_year,
                            $connectionSpan->start_month,
                            $connectionSpan->start_day
                        );
                        $sentence .= " $preposition $startHtml";
                    } else {
                        $endHtml = $this->formatDateLink($connectionSpan->end_year, $connectionSpan->end_month, $connectionSpan->end_day);
                        $sentence .= " from $startHtml until $endHtml";
                    }
                } else {
                    // No end date - ongoing, show "since X"
                    $sentence .= " since $startHtml";
                }
            }
            
            $sentence .= ".";
        }

        return [
            'title' => $connectionSpan->name,
            'paragraphs' => [$sentence],
            'metadata' => [],
        ];
    }

    /**
     * Condition: hasEducationPhases
     */
    public function hasEducationPhases(Span $span): bool
    {
        if ($span->type_id !== 'person') {
            return false;
        }
        $educationConnections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('education')
            : $span->connectionsAsSubject()
                ->where('type_id', 'education')
                ->with('connectionSpan')
                ->get();
        return $this->getEducationDuringByConnectionSpan($educationConnections)->isNotEmpty();
    }

    // person_at_date support: hasEducationPhaseAtDate
    public function hasEducationPhaseAtDate(Span $span): bool
    {
        return (bool) $this->getEducationPhaseAtDate($span);
    }

    // person_at_date support: getEducationPhaseAtDate -> returns linked phase name (neutral) or null
    public function getEducationPhaseAtDate(Span $span): ?string
    {
        if (!$this->contextDate) return null;
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) return null;

        // Find active education connection (most recent) as in getEducationAtDate
        $educationConnection = $span->connectionsAsSubject()
            ->where('connections.type_id', 'education')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();

        // If not found as subject, try as object (some data may be inverse)
        if (!$educationConnection) {
            $educationConnection = $span->connectionsAsObject()
                ->where('connections.type_id', 'education')
                ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                    $query->where(function ($q) use ($contextDate) {
                        $q->whereNull('start_year')
                          ->orWhere(function ($q2) use ($contextDate) {
                              $q2->where('start_year', '<=', $contextDate->format('Y'))
                                 ->where(function ($q3) use ($contextDate) {
                                     $q3->whereNull('end_year')
                                        ->orWhere('end_year', '>=', $contextDate->format('Y'));
                                 });
                          });
                    });
                })
                ->with(['parent', 'connectionSpan'])
                ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
                ->orderBy('connection_spans.start_year', 'desc')
                ->orderBy('connection_spans.start_month', 'desc')
                ->orderBy('connection_spans.start_day', 'desc')
                ->select('connections.*')
                ->first();
        }

        $educationSpan = $educationConnection?->connectionSpan;
        if (!$educationSpan) return null;

        // Find a phase 'during' connection active on the context date linking to this education-connection span
        $phaseDuring = Connection::where('type_id', 'during')
            ->where(function($q) use ($educationSpan){
                $q->where('child_id', $educationSpan->id)->orWhere('parent_id', $educationSpan->id);
            })
            ->with(['parent','child','connectionSpan'])
            ->get()
            ->first(function($c) use ($contextDate) {
                // The 'during' connection has its own connection span with the date range
                $span = $c->connectionSpan;
                if (!$span) return false;
                
                // Compare by full date if available, falling back to year
                $y = (int)$contextDate->format('Y');
                $m = (int)$contextDate->format('m');
                $d = (int)$contextDate->format('d');
                $startOk = true; $endOk = true;
                if ($span->start_year) {
                    if ($span->start_month && $span->start_day) {
                        $startOk = [$y,$m,$d] >= [$span->start_year, $span->start_month, $span->start_day];
                    } else {
                        $startOk = $y >= $span->start_year;
                    }
                }
                if ($span->end_year) {
                    if ($span->end_month && $span->end_day) {
                        $endOk = [$y,$m,$d] <= [$span->end_year, $span->end_month, $span->end_day];
                    } else {
                        $endOk = $y <= $span->end_year;
                    }
                }
                return $startOk && $endOk;
            });

        if (!$phaseDuring) return null;
        $phaseSpan = ($phaseDuring->parent && $phaseDuring->parent->type_id !== 'connection') ? $phaseDuring->parent : $phaseDuring->child;
        return $phaseSpan ? $this->makeSpanLink($phaseSpan->name, $phaseSpan) : null;
    }

    /**
     * Data: getEducationPhasesSentence
     * Example: "Richard was in Class 7 at St Saviours between September 1980 and July 1981."
     */
    public function getEducationPhasesSentence(Span $span): string
    {
        if ($span->type_id !== 'person') {
            return '';
        }
        $educationConnections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('education')
            : $span->connectionsAsSubject()
                ->where('type_id', 'education')
                ->with(['connectionSpan', 'child'])
                ->get();

        $duringByConnSpan = $this->getEducationDuringByConnectionSpan($educationConnections);

        $sentences = [];
        foreach ($educationConnections as $edu) {
            $connSpan = $edu->connectionSpan;
            $org = $edu->child;
            if (!$connSpan || !$org) {
                continue;
            }

            $phases = ($duringByConnSpan->get($connSpan->id) ?? collect())
                ->sortBy(function ($c) {
                    $p = $c->getEffectiveSortDate();
                    return sprintf('%08d-%02d-%02d', $p[0] ?? 99999999, $p[1] ?? 99, $p[2] ?? 99);
                })
                ->values();

            foreach ($phases as $i => $link) {
                // Phase span is the non-connection end
                $phaseSpan = ($link->parent && $link->parent->type_id !== 'connection') ? $link->parent : $link->child;
                if (!$phaseSpan) continue;
                $phaseName = $phaseSpan->name;

                // Build dates using helper methods from story generator if available
                $startDate = $this->formatDate($phaseSpan->start_year, $phaseSpan->start_month, $phaseSpan->start_day);
                $endDate = $this->formatDate($phaseSpan->end_year, $phaseSpan->end_month, $phaseSpan->end_day, true);

                $subject = e($span->name);
                $organisationLink = \App\Support\SpanLink::html($org, $org->name, 'text-decoration-none', null, ['title' => $org->name]);
                $sentence = "$subject was in " . e($phaseName) . " at $organisationLink";
                if ($startDate && $endDate) {
                    $sentence .= " between $startDate and $endDate.";
                } elseif ($startDate) {
                    $sentence .= " from $startDate.";
                } else {
                    $sentence .= ".";
                }
                $sentences[] = $sentence;
            }
        }

        return implode(' ', $sentences);
    }

    private function formatDate($y, $m, $d, bool $end = false): ?string
    {
        if (!$y) return null;
        // Month/day optional; fall back to month names if present
        if ($m && $d) {
            return Carbon::createFromDate($y, $m, $d)->format('F j, Y');
        }
        if ($m) {
            return Carbon::createFromDate($y, $m, 1)->format('F Y');
        }
        return (string)$y;
    }

    private function formatDateLink($y, $m, $d): ?string
    {
        if (!$y) return null;
        $display = $this->formatDate($y, $m, $d);
        // Build date route like /date/YYYY[-MM[-DD]] if available
        $parts = [$y];
        if ($m) $parts[] = str_pad((string)$m, 2, '0', STR_PAD_LEFT);
        if ($d) $parts[] = str_pad((string)$d, 2, '0', STR_PAD_LEFT);
        $dateStr = implode('-', $parts);
        return '<a href="' . route('date.explore', ['date' => $dateStr]) . '" class="text-decoration-none">' . e($display) . '</a>';
    }

    /**
     * Generate a story for a span using configuration templates.
     *
     * @param  PrecomputedSpanConnections|null  $precomputed  When provided (e.g. from span show controller), story uses this instead of querying connections again — same sentence output, fewer queries. When omitted, connections are loaded once here so every sentence shares them.
     * @param  array<string, mixed>|null  $familyData  When provided (e.g. from the family card), parents/children/siblings are taken from this instead of walking the family tree again.
     */
    public function generateStory(Span $span, ?PrecomputedSpanConnections $precomputed = null, ?array $familyData = null): array
    {
        $this->residencesCache = [];
        $this->tracksCache = [];
        $this->educationDuringByConnSpan = null;
        $this->nearestCityNameCache = [];
        $this->nearestCitySpanCache = [];
        $this->siblingsCache = [];
        $this->storyCitySpansByNormalisedName = [];
        $this->familyDataForStory = $familyData;
        $this->storySubjectId = $span->id;
        $this->precomputedForStory = $precomputed ?? $this->loadPrecomputedConnectionsForStory($span);
        $this->preloadStoryCitySpans();

        try {
            // Handle connection spans explicitly (e.g., during phase connections)
            if ($span->type_id === 'connection') {
                $connectionStory = $this->generateConnectionSpanStory($span);
                if ($connectionStory) {
                    return $connectionStory;
                }
            }

            $spanType = $span->type_id;
        $spanSubtype = $span->metadata['subtype'] ?? null;
        $debug = [];
        
        // First try to find templates for the specific subtype
        $templateKey = $spanSubtype ? $spanType . '_' . $spanSubtype : $spanType;
        $template = $this->templates[$templateKey] ?? null;
        
        // If no subtype-specific template found, fall back to type-based template
        if (!$template) {
            $template = $this->templates[$spanType] ?? null;
        }
        
        if (!$template) {
            $debug['error'] = "No templates found for span type: {$spanType}" . ($spanSubtype ? " subtype: {$spanSubtype}" : "");
            $debug['used_fallback'] = true;
            $fallbackSentence = $this->generateFallbackSentence($span);
            return [
                'title' => "The Story of {$span->name}",
                'paragraphs' => $this->groupIntoSentences([$fallbackSentence]),
                'metadata' => $this->generateMetadata($span),
                'debug' => $debug,
            ];
        }

        $debug['templates_found'] = count($template['sentences']);
        $debug['template_key'] = $templateKey;
        
        // Check if we have a story template
        if (!isset($template['story_template'])) {
            $debug['error'] = "No story template found for span type: {$spanType}" . ($spanSubtype ? " subtype: {$spanSubtype}" : "");
            $debug['used_fallback'] = true;
            $fallbackSentence = $this->generateFallbackSentence($span);
            return [
                'title' => "The Story of {$span->name}",
                'paragraphs' => $this->groupIntoSentences([$fallbackSentence]),
                'metadata' => $this->generateMetadata($span),
                'debug' => $debug,
            ];
        }

        $storyTemplate = $template['story_template'];
        $debug['story_template'] = $storyTemplate;
        
        // Extract sentence keys from the story template
        preg_match_all('/\{([^}]+)\}/', $storyTemplate, $matches);
        $sentenceKeys = $matches[1] ?? [];
        $debug['sentence_keys'] = $sentenceKeys;
        
        $generatedSentences = [];
        $storyText = $storyTemplate;
        
        foreach ($sentenceKeys as $sentenceKey) {
            if (!isset($template['sentences'][$sentenceKey])) {
                $debug['sentences'][$sentenceKey] = [
                    'included' => false,
                    'reason' => 'Sentence key not found in template'
                ];
                // Remove the placeholder from the story text
                $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
                continue;
            }
            
            $sentenceConfig = $template['sentences'][$sentenceKey];
            $sentenceDebug = [
                'key' => $sentenceKey,
                'template' => $sentenceConfig['template'] ?? 'No template',
                'condition' => $sentenceConfig['condition'] ?? 'No condition',
            ];
            
            // Check condition
            $conditionPassed = $this->shouldIncludeSentence($span, $sentenceConfig);
            $sentenceDebug['condition_passed'] = $conditionPassed;
            
            if ($conditionPassed) {
                // Get data for sentence
                $data = $this->getSentenceData($span, $sentenceConfig['data_methods']);
                $sentenceDebug['data'] = $data;
                
                // Check if we have required data
                $hasRequiredData = $this->hasRequiredData($data, $sentenceConfig);
                $sentenceDebug['has_required_data'] = $hasRequiredData;
                
                if ($hasRequiredData) {
                    $selectedTemplate = $this->selectTemplate($sentenceConfig, $data, $span);
                    $sentenceDebug['selected_template'] = $selectedTemplate;
                    
                    $sentence = $this->replacePlaceholders($selectedTemplate, $data);
                    // Capitalize the first letter of the sentence while preserving HTML tags
                    $sentence = $this->capitalizeFirstLetter($sentence);
                    $sentenceDebug['final_sentence'] = $sentence;
                    
                    if ($sentence) {
                        $generatedSentences[$sentenceKey] = $sentence;
                        $sentenceDebug['included'] = true;
                    } else {
                        $sentenceDebug['included'] = false;
                        $sentenceDebug['reason'] = 'Sentence generation failed';
                        // Remove the placeholder if sentence generation failed
                        $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
                    }
                } else {
                    $sentenceDebug['included'] = false;
                    $sentenceDebug['reason'] = 'Missing required data';
                    $sentenceDebug['missing_data'] = array_filter($data, function($value) {
                        return $value === null || $value === '';
                    });
                    // Remove the placeholder if we don't have required data
                    $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
                }
            } else {
                $sentenceDebug['included'] = false;
                $sentenceDebug['reason'] = 'Condition failed';
                // Remove the placeholder if condition failed
                $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
            }
            
            $debug['sentences'][$sentenceKey] = $sentenceDebug;
        }
        
        // Replace placeholders in the story template with generated sentences
        foreach ($generatedSentences as $key => $sentence) {
            $storyText = str_replace("{{$key}}", $sentence, $storyText);
        }
        
        // Use the generated sentences array directly instead of splitting by period
        // This preserves URLs and avoids the capitalization bug that occurs when
        // explode('.') splits URLs like https://beta.lifespan.dev into fragments
        // Each sentence template already ends with a period and is properly formatted
        $sentences = array_values(array_filter($generatedSentences));
        
        $debug['total_sentences_generated'] = count($sentences);

        // If no sentences were generated, use the fallback message
        if (empty($sentences)) {
            $fallbackSentence = $this->generateFallbackSentence($span);
            $sentences = [$fallbackSentence];
            $debug['used_fallback'] = true;
        }

        $paragraphs = $this->groupIntoSentences($sentences);
        if ($span->type_id === 'thing' && ($span->metadata['subtype'] ?? null) === 'photo') {
            $paragraphs = $this->photoStoryParagraphs($generatedSentences, $sentences);
        }

        return [
            'title' => "The Story of {$span->name}",
            'paragraphs' => $paragraphs,
            'metadata' => $this->generateMetadata($span),
            'debug' => $debug,
        ];
        } finally {
            $this->precomputedForStory = null;
            $this->educationDuringByConnSpan = null;
            $this->familyDataForStory = null;
            $this->storySubjectId = null;
        }
    }

    /**
     * Load subject and object connections once for this story, with the same access
     * rules as the per-sentence queries this replaces.
     */
    private function loadPrecomputedConnectionsForStory(Span $span): PrecomputedSpanConnections
    {
        $with = [
            'child.type',
            'parent.type',
            'connectionSpan.type',
            'type',
        ];

        return new PrecomputedSpanConnections(
            $span->connectionsAsSubjectWithAccess($this->currentUser)->with($with)->get(),
            $span->connectionsAsObjectWithAccess($this->currentUser)->with($with)->get(),
        );
    }

    /**
     * Resolve city names from OSM hierarchy on residence places, then load matching
     * place spans in one query. Avoids PlaceLocationService spatial scans per address.
     */
    private function preloadStoryCitySpans(): void
    {
        if (! $this->precomputedForStory) {
            return;
        }

        $candidateNames = [];
        foreach ($this->precomputedForStory->getParentByType('residence') as $connection) {
            $place = $connection->child;
            if (! $place || $place->type_id !== 'place') {
                continue;
            }

            $cityName = $place->getNearestCityNameFromHierarchy() ?? $place->name;
            $this->nearestCityNameCache[$place->id] = $cityName;

            $fromHierarchy = $place->getNearestCitySpanFromHierarchy();
            if ($fromHierarchy) {
                $this->nearestCitySpanCache[$place->id] = $fromHierarchy;
                continue;
            }

            $candidateNames[] = $cityName;
            $candidateNames[] = $place->name;
            $normalised = $this->normalizeCityName($cityName);
            if ($normalised !== '' && $normalised !== $cityName) {
                $candidateNames[] = $normalised;
                $candidateNames[] = 'Greater '.$normalised;
                $candidateNames[] = 'City of '.$normalised;
            }
        }

        $candidateNames = array_values(array_unique(array_filter($candidateNames)));
        if ($candidateNames === []) {
            return;
        }

        $matches = Span::query()
            ->where('type_id', 'place')
            ->whereIn('name', $candidateNames)
            ->get();

        foreach ($matches as $match) {
            $this->storyCitySpansByNormalisedName[strtolower($this->normalizeCityName($match->name))] = $match;
            $this->storyCitySpansByNormalisedName[strtolower(trim($match->name))] = $match;
        }
    }

    /**
     * Education "during" (phase) connections, grouped by education connection-span id.
     */
    private function getEducationDuringByConnectionSpan(Collection $educationConnections): Collection
    {
        if ($this->educationDuringByConnSpan !== null) {
            return $this->educationDuringByConnSpan;
        }

        $connectionSpanIds = $educationConnections
            ->map(fn ($c) => $c->connectionSpan?->id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $allDuring = $connectionSpanIds === []
            ? collect()
            : Connection::where('type_id', 'during')
                ->where(function ($q) use ($connectionSpanIds) {
                    $q->whereIn('child_id', $connectionSpanIds)->orWhereIn('parent_id', $connectionSpanIds);
                })
                ->with(['parent', 'child'])
                ->get();

        $this->educationDuringByConnSpan = $allDuring->groupBy(function ($c) use ($connectionSpanIds) {
            return in_array($c->parent_id, $connectionSpanIds, true) ? $c->parent_id : $c->child_id;
        });

        return $this->educationDuringByConnSpan;
    }

    /**
     * Convert a generated story into plain text for notes.
     */
    public function plainTextFromStory(array $story): string
    {
        $parts = [];

        foreach ($story['paragraphs'] ?? [] as $paragraph) {
            $text = trim(html_entity_decode(strip_tags((string) $paragraph), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * Generate a story for a span at a specific date
     */
    public function generateStoryAtDate(Span $span, string $date): array
    {
        // Set the context date for this story generation
        $this->contextDate = $date;
        
        $spanType = $span->type_id;
        $debug = [];
        
        // For at-date stories, use a special template key
        $templateKey = $spanType . '_at_date';
        $template = $this->templates[$templateKey] ?? null;
        
        // If no at-date template found, fall back to regular story generation
        if (!$template) {
            $this->contextDate = null; // Reset context
            return $this->generateStory($span);
        }

        $debug['templates_found'] = count($template['sentences']);
        $debug['template_key'] = $templateKey;
        $debug['context_date'] = $date;
        
        // Check if we have a story template
        if (!isset($template['story_template'])) {
            $debug['error'] = "No story template found for at-date span type: {$spanType}";
            $debug['used_fallback'] = true;
            $this->contextDate = null; // Reset context
            return $this->generateStory($span);
        }

        $storyTemplate = $template['story_template'];
        $debug['story_template'] = $storyTemplate;
        
        // Extract sentence keys from the story template
        preg_match_all('/\{([^}]+)\}/', $storyTemplate, $matches);
        $sentenceKeys = $matches[1] ?? [];
        $debug['sentence_keys'] = $sentenceKeys;
        
        $generatedSentences = [];
        $storyText = $storyTemplate;
        
        foreach ($sentenceKeys as $sentenceKey) {
            if (!isset($template['sentences'][$sentenceKey])) {
                $debug['sentences'][$sentenceKey] = [
                    'included' => false,
                    'reason' => 'Sentence key not found in template'
                ];
                // Remove the placeholder from the story text
                $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
                continue;
            }
            
            $sentenceConfig = $template['sentences'][$sentenceKey];
            $sentenceDebug = [
                'key' => $sentenceKey,
                'template' => $sentenceConfig['template'] ?? 'No template',
                'condition' => $sentenceConfig['condition'] ?? 'No condition',
            ];
            
            // Check condition
            $conditionPassed = $this->shouldIncludeSentence($span, $sentenceConfig);
            $sentenceDebug['condition_passed'] = $conditionPassed;
            
            if ($conditionPassed) {
                // Get data for sentence
                $data = $this->getSentenceData($span, $sentenceConfig['data_methods']);
                $sentenceDebug['data'] = $data;
                
                // Check if we have required data
                $hasRequiredData = $this->hasRequiredData($data, $sentenceConfig);
                $sentenceDebug['has_required_data'] = $hasRequiredData;
                
                if ($hasRequiredData) {
                    $selectedTemplate = $this->selectTemplate($sentenceConfig, $data, $span);
                    $sentenceDebug['selected_template'] = $selectedTemplate;
                    
                    $sentence = $this->replacePlaceholders($selectedTemplate, $data);
                    // Capitalize the first letter of the sentence while preserving HTML tags
                    $sentence = $this->capitalizeFirstLetter($sentence);
                    $sentenceDebug['final_sentence'] = $sentence;
                    
                    if ($sentence) {
                        $generatedSentences[$sentenceKey] = $sentence;
                        $storyText = str_replace("{{$sentenceKey}}", $sentence, $storyText);
                    } else {
                        // Remove the placeholder if sentence generation failed
                        $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
                    }
                } else {
                    // Try fallback template if main template doesn't have required data
                    if (isset($sentenceConfig['fallback_template'])) {
                        $selectedTemplate = $this->selectTemplate($sentenceConfig, $data, $span);
                        $sentenceDebug['selected_template'] = $selectedTemplate;
                        
                        $sentence = $this->replacePlaceholders($selectedTemplate, $data);
                        // Capitalize the first letter of the sentence while preserving HTML tags
                        $sentence = $this->capitalizeFirstLetter($sentence);
                        $sentenceDebug['final_sentence'] = $sentence;
                        
                        if ($sentence) {
                            $generatedSentences[$sentenceKey] = $sentence;
                            $storyText = str_replace("{{$sentenceKey}}", $sentence, $storyText);
                        } else {
                            // Remove the placeholder if fallback sentence generation failed
                            $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
                        }
                    } else {
                        // Remove the placeholder if we don't have required data and no fallback
                        $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
                    }
                }
            } else {
                // Remove the placeholder if condition failed
                $storyText = str_replace("{{$sentenceKey}}", '', $storyText);
            }
            
            $debug['sentences'][$sentenceKey] = $sentenceDebug;
        }
        
        // Use the generated sentences array directly instead of splitting by period
        // This preserves URLs and avoids the capitalization bug
        // Each sentence template already ends with a period and is properly formatted
        $sentences = array_values(array_filter($generatedSentences));
        
        $debug['total_sentences_generated'] = count($sentences);

        // If no sentences were generated, use the fallback message
        if (empty($sentences)) {
            $fallbackSentence = $this->generateFallbackSentence($span);
            $sentences = [$fallbackSentence];
            $debug['used_fallback'] = true;
        }

        // Reset context
        $this->contextDate = null;

        return [
            'title' => "The Story of {$span->name} on {$date}",
            'paragraphs' => $this->groupIntoSentences($sentences),
            'metadata' => $this->generateMetadata($span),
            'debug' => $debug,
        ];
    }

    /**
     * Check if a sentence should be included based on its condition
     */
    protected function shouldIncludeSentence(Span $span, array $sentenceConfig): bool
    {
        $condition = $sentenceConfig['condition'] ?? null;
        
        if (!$condition) {
            return true;
        }

        return $this->callConditionMethod($span, $condition);
    }

    /**
     * Generate a single sentence from template
     */
    protected function generateSentence(Span $span, array $sentenceConfig): ?string
    {
        $data = $this->getSentenceData($span, $sentenceConfig['data_methods']);
        
        // Check if we have all required data
        if (!$this->hasRequiredData($data, $sentenceConfig)) {
            return null;
        }

        $template = $this->selectTemplate($sentenceConfig, $data, $span);
        
        $sentence = $this->replacePlaceholders($template, $data);
        
        // Capitalize the first letter of the sentence while preserving HTML tags
        return $this->capitalizeFirstLetter($sentence);
    }

    /**
     * Get data for sentence generation
     */
    protected function getSentenceData(Span $span, array $dataMethods): array
    {
        $data = [];
        
        foreach ($dataMethods as $key => $method) {
            $data[$key] = $this->callDataMethod($span, $method);
        }
        
        return $data;
    }

    /**
     * Check if we have required data for the sentence
     */
    protected function hasRequiredData(array $data, array $sentenceConfig): bool
    {
        // If empty_template exists and data is empty (e.g., current_holders is empty), allow it
        if (isset($sentenceConfig['empty_template'])) {
            // Check if we should use the empty template (no current holders or total count is 0)
            if ((isset($data['current_holders']) && empty($data['current_holders'])) ||
                (isset($data['current_holder']) && empty($data['current_holder'])) ||
                (isset($data['total_count']) && $data['total_count'] === 0)) {
                // Empty template has no placeholders, so this is valid
                return true;
            }
        }
        
        // Get the template to understand what placeholders are expected
        $template = $sentenceConfig['template'] ?? '';
        
        if (empty($template)) {
            return false;
        }
        
        // Extract placeholders from the template
        preg_match_all('/\{([^}]+)\}/', $template, $matches);
        $requiredPlaceholders = isset($matches[1]) && is_array($matches[1]) ? $matches[1] : [];
        
        // Check if we have the essential data for this sentence
        $hasEssentialData = true;
        
        foreach ($requiredPlaceholders as $placeholder) {
            $value = $data[$placeholder] ?? null;
            
            // Handle debug arrays (extract the actual value)
            if (is_array($value) && isset($value['value'])) {
                $value = $value['value'];
            }
            
            // Some placeholders are optional (like birth_location, formation_location)
            $optionalPlaceholders = ['birth_location', 'formation_location', 'duration', 'count', 'total_count'];
            
            if (!in_array($placeholder, $optionalPlaceholders) && ($value === null || $value === '')) {
                $hasEssentialData = false;
                break;
            }
        }
        
        return $hasEssentialData;
    }

    /**
     * Select the appropriate template based on data
     */
    protected function selectTemplate(array $sentenceConfig, array $data, Span $span): string
    {
        // Check for single/empty templates first
        // Check for empty_template - can be triggered by isEmptyData or empty current_holders
        if (isset($sentenceConfig['empty_template'])) {
            if ($this->isEmptyData($data) || 
                (isset($data['current_holders']) && empty($data['current_holders'])) ||
                (isset($data['current_holder']) && empty($data['current_holder']))) {
                return $sentenceConfig['empty_template'];
            }
        }
        
        // Check for single template
        if (isset($sentenceConfig['single_template'])) {
            if ($this->isSingleData($data)) {
                if (isset($sentenceConfig['deceased_single_template']) && $this->shouldUseDeceasedTemplate($data, $span)) {
                    return $sentenceConfig['deceased_single_template'];
                }

                return $sentenceConfig['single_template'];
            }
            // For roles: count the number of <a> tags to determine single vs multiple
            // formatList creates one <a> tag per person
            if (isset($data['current_holders']) && !empty($data['current_holders']) && $span->type_id === 'role') {
                $holders = $data['current_holders'];
                // Count the number of <a> tags (each represents one person)
                $linkCount = substr_count($holders, '<a ');
                if ($linkCount === 1) {
                    return $sentenceConfig['single_template'];
                }
            }
        }
        
        // Check for deceased template (for age sentences when person is dead)
        if (isset($sentenceConfig['deceased_template']) && $this->shouldUseDeceasedTemplate($data, $span)) {
            return $sentenceConfig['deceased_template'];
        }
        
        // Check for fallback template
        if (isset($sentenceConfig['fallback_template']) && $this->shouldUseFallback($data)) {
            return $sentenceConfig['fallback_template'];
        }
        
        // Check if we have missing data and try to find a template that works
        $missingData = $this->getMissingData($data);
        if (!empty($missingData) && isset($sentenceConfig['fallback_template'])) {
            return $sentenceConfig['fallback_template'];
        }
        
        return $sentenceConfig['template'];
    }

    /**
     * Replace placeholders in template with actual data
     */
    protected function replacePlaceholders(string $template, array $data): string
    {
        foreach ($data as $key => $value) {
            // Handle debug arrays (extract the actual value)
            if (is_array($value) && isset($value['value'])) {
                $value = $value['value'];
            }
            // Convert value to string, handling null and other types
            $stringValue = match (true) {
                is_null($value) => '',
                is_string($value) => trim($value), // Trim to prevent spaces from being inserted
                is_int($value) => (string) $value,
                is_float($value) => (string) $value,
                is_bool($value) => $value ? 'true' : 'false',
                is_array($value) => json_encode($value), // Handle arrays by converting to JSON
                default => (string) $value,
            };
            $template = str_replace("{{$key}}", $stringValue, $template);
        }
        // Clean up any awkward text that might result from missing data
        $template = $this->cleanupTemplateText($template);
        return $template;
    }

    /**
     * Clean up awkward text patterns that result from missing data
     *
     * Temporarily disabled for debugging: returns text unchanged.
     */
    protected function cleanupTemplateText(string $text): string
    {
        // Remove all whitespace (spaces, tabs, newlines) from within href attribute values
        $text = preg_replace_callback('/href="([^"]*)"/', function ($matches) {
            $cleanUrl = preg_replace('/\s+/', '', $matches[1]);
            return 'href="' . $cleanUrl . '"';
        }, $text);
        return $text;
    }

    /**
     * Capitalize the first letter of a sentence while preserving HTML tags
     * This safely capitalizes the first actual text character, not HTML tags
     */
    protected function capitalizeFirstLetter(string $sentence): string
    {
        // If the sentence is empty, return as is
        if (empty($sentence)) {
            return $sentence;
        }

        // Find the first actual text character (not inside an HTML tag)
        // We'll look for the first character that's not part of an HTML tag
        $position = -1;
        $inTag = false;
        
        for ($i = 0; $i < strlen($sentence); $i++) {
            if ($sentence[$i] === '<') {
                $inTag = true;
            } elseif ($sentence[$i] === '>') {
                $inTag = false;
            } elseif (!$inTag && ctype_alpha($sentence[$i])) {
                // Found the first letter outside of HTML tags
                $position = $i;
                break;
            }
        }

        // If we found a position and it's lowercase, capitalize it
        if ($position >= 0 && ctype_lower($sentence[$position])) {
            return substr($sentence, 0, $position) . 
                   strtoupper($sentence[$position]) . 
                   substr($sentence, $position + 1);
        }

        // If no lowercase letter found or already capitalized, return as is
        return $sentence;
    }

    /**
     * Get pronoun for a span based on gender and type
     */
    protected function getPronoun(Span $span, string $type): string
    {
        $gender = $span->getMeta('gender');
        
        return match ($gender) {
            'male' => match ($type) {
                'subject' => 'he',
                'object' => 'him',
                'possessive' => 'his',
                'reflexive' => 'himself',
                default => 'he',
            },
            'female' => match ($type) {
                'subject' => 'she',
                'object' => 'her',
                'possessive' => 'her',
                'reflexive' => 'herself',
                default => 'she',
            },
            default => match ($type) {
                'subject' => 'they',
                'object' => 'them',
                'possessive' => 'their',
                'reflexive' => 'themselves',
                default => 'they',
            },
        };
    }

    /**
     * Call a condition method on the span
     */
    protected function callConditionMethod(Span $span, string $condition): bool
    {
        return match ($condition) {
            'hasStartYear' => $span->start_year !== null,
            'hasEndYear' => $span->type_id === 'person' && $span->end_year !== null && !$span->is_ongoing,
            'hasResidences' => $this->getResidences($span)->isNotEmpty(),
            'hasEducation' => $this->getEducation($span)->isNotEmpty(),
            'hasWork' => $this->getWork($span)->isNotEmpty(),
            'hasRelationships' => $this->getRelationships($span)->isNotEmpty(),
            'hasRelationshipsBesidesCurrent' => $this->hasRelationshipsBesidesCurrent($span),
            'hasCurrentRelationship' => $this->getCurrentRelationshipData($span, 'person') !== null,
            'hasParents' => $this->getParentSpans($span)->isNotEmpty(),
            'hasChildren' => $this->getChildSpans($span)->isNotEmpty(),
            'hasSiblings' => $this->getSiblingSpans($span)->isNotEmpty(),
            'hasBandMemberships' => $this->getBandMemberships($span)->isNotEmpty(),
            'hasMembers' => $this->getBandMembers($span)->isNotEmpty(),
            'hasDiscography' => $this->getDiscography($span)->isNotEmpty(),
            'hasRoles' => $this->getPastRoles($span)->isNotEmpty(),
            'hasCurrentRole' => $this->getCurrentRole($span) !== null,
            'hasCreator' => $this->getCreator($span) !== null,
            'hasTracks' => $this->getTracks($span)->isNotEmpty(),
            'hasAlbum' => $this->getAlbum($span) !== null,
            'hasArtists' => ($span->type_id === 'thing' && ($span->metadata['subtype'] ?? null) === 'track')
                ? ($this->getArtists($span)->isNotEmpty() || ($this->getAlbum($span) !== null && $this->getArtists($span)->isNotEmpty()))
                : $this->getArtists($span)->isNotEmpty(),
            'hasDuration' => $this->getDuration($span) !== null,
            'hasTrackArtist' => $this->hasTrackArtist($span),
            'hasTrackReleaseDate' => $this->hasTrackReleaseDate($span),
            'hasTrackAlbum' => $this->hasTrackAlbum($span),
            'hasFeaturedSpan' => $this->hasFeaturedSpan($span),
            'hasPhotoDate' => $this->hasPhotoDate($span),
            'hasFeaturedSpanAgeAtPhotoDate' => $this->hasFeaturedSpanAgeAtPhotoDate($span),
            'hasRoleAtPhotoDate' => $this->hasRoleAtPhotoDate($span),
            'hasMembershipAtPhotoDate' => $this->hasMembershipAtPhotoDate($span),
            'hasResidenceAtPhotoDate' => $this->hasResidenceAtPhotoDate($span),
            'hasEducationAtPhotoDate' => $this->hasEducationAtPhotoDate($span),
            'hasEmploymentAtPhotoDate' => $this->hasEmploymentAtPhotoDate($span),
            'hasPlaqueFeatures' => $this->hasPlaqueFeatures($span),
            'hasPlaqueLocation' => $this->hasPlaqueLocation($span),
            'wasDeadAtDate' => $this->wasDeadAtDate($span),
            'notYetBornAtDate' => $this->notYetBornAtDate($span),
            'hasAgeAtDate' => $this->hasAgeAtDate($span),
            'hasCurrentActivitiesAtDate' => $this->hasCurrentActivitiesAtDate($span),
            'hasRecentEventsAtDate' => $this->hasRecentEventsAtDate($span),
            'hasUpcomingEventsAtDate' => $this->hasUpcomingEventsAtDate($span),
            'hasResidenceAtDate' => $this->hasResidenceAtDate($span),
            'hasEmploymentAtDate' => $this->hasEmploymentAtDate($span),
            'hasEducationAtDate' => $this->hasEducationAtDate($span),
            'hasEducationPhaseAtDate' => $this->hasEducationPhaseAtDate($span),
            'hasRelationshipAtDate' => $this->hasRelationshipAtDate($span),
            'hasCurrentRoleHolders' => $span->type_id === 'role', // Always true for roles so we can show vacant message
            'isRole' => $span->type_id === 'role',
            'hasTotalRoleHolders' => $span->type_id === 'role', // Always true for roles so we can show "hasn't been held" message
            'isProgramme' => $this->isProgramme($span),
            'isSeries' => $this->isSeries($span),
            'isEpisode' => $this->isEpisode($span),
            default => false,
        };
    }

    /**
     * Call a data method on the span
     */
    protected function callDataMethod(Span $span, string $method)
    {
        $result = match ($method) {
            'getName' => $this->makeSpanLink(
                $this->contextDate 
                    ? $span->getTimeAwareName(Carbon::parse($this->contextDate))
                    : $span->name, 
                $span
            ),
            'getFormattedStartDate' => $span->formatted_start_date,
            'getFormattedEndDate' => $span->formatted_end_date,
            'getHumanReadableBirthDate' => $this->getHumanReadableBirthDate($span),
            'getBirthPreposition' => $this->getBirthPreposition($span),
            'getHumanReadableDeathDate' => $this->getHumanReadableDeathDate($span),
            'getHumanReadableFormationDate' => $this->getHumanReadableFormationDate($span),
            'getPronoun' => $this->getPronoun($span, 'subject'),
            'getPronounCapitalized' => ucfirst($this->getPronoun($span, 'subject')),
            'getPossessivePronoun' => $this->getPronoun($span, 'possessive'),
            'getPossessivePronounCapitalized' => ucfirst($this->getPronoun($span, 'possessive')),
            'getObjectPronoun' => $this->getPronoun($span, 'object'),
            'getReflexivePronoun' => $this->getPronoun($span, 'reflexive'),
            'getBirthLocation' => $this->getBirthLocation($span),
            'getFormationLocation' => $this->getFormationLocation($span),
            'getResidencePlaces' => $this->getResidencePlaces($span),
            'getLongestResidencePlace' => $this->getLongestResidenceData($span, 'place'),
            'getLongestResidenceDuration' => $this->getLongestResidenceData($span, 'duration'),
            'getEducationInstitutions' => $this->getEducationInstitutions($span),
            'getWorkOrganisations' => $this->getWorkOrganisations($span),
            'getMostRecentJobOrganisation' => $this->getMostRecentJobOrganisation($span),
            'getRelationshipCount' => $this->getRelationships($span)->count(),
            'getPastRelationshipCount' => $this->getPastRelationships($span)->count(),
            'getFirstRelationshipPartner' => ($firstRel = $this->getRelationships($span)->first()) ? $this->makeSpanLink($firstRel['person'], $firstRel['person_span'] ?? null) : null,
            'getFirstPastRelationshipPartner' => ($firstPastRel = $this->getPastRelationships($span)->first()) ? $this->makeSpanLink($firstPastRel['person'], $firstPastRel['person_span'] ?? null) : null,
            'getPastRelationshipPartnerNames' => $this->getPastRelationshipPartnerNames($span),
            'getCurrentRelationshipPartner' => ($currentRel = $this->getCurrentRelationshipData($span, 'person')) ? $this->makeSpanLink($currentRel['name'] ?? $currentRel, $currentRel['span'] ?? null) : null,
            'getLongestRelationshipPartner' => ($longestRel = $this->getLongestRelationshipData($span, 'person')) ? $this->makeSpanLink($longestRel['name'] ?? $longestRel, $longestRel['span'] ?? null) : null,
            'getLongestRelationshipDuration' => ($longestRel = $this->getLongestRelationshipData($span, 'person')) ? ($longestRel['duration'] ?? null) : null,
            'getParentNames' => $this->getParentNames($span),
            'getChildCount' => $this->getChildSpans($span)->count(),
            'getFirstChildName' => ($child = $this->getChildSpans($span)->first()) ? $this->makeSpanLink($child->name, $child) : null,
            'getChildNames' => $this->getChildNames($span),
            'getSiblingCount' => $this->getSiblingSpans($span)->count(),
            'getFirstSiblingName' => ($sibling = $this->getSiblingSpans($span)->first()) ? $this->makeSpanLink($sibling->name, $sibling) : null,
            'getSiblingNames' => $this->getSiblingNames($span),
            'getBandMembershipNames' => $this->getBandMembershipNames($span),
            'getFirstBandMembershipName' => ($firstBand = $this->getBandMemberships($span)->first()) ? $this->makeSpanLink($firstBand['band'], $firstBand['band_span']) : null,
            'getObjectIsVerb' => $this->getObjectIsVerb($span),
            'getMemberCount' => $this->getBandMembers($span)->count(),
            'getBandMemberNames' => $this->getBandMemberNames($span),
            'getRoleNames' => $this->getRoleNames($span),
            'getFirstRoleName' => ($firstRole = $this->getPastRoles($span)->first()) ? $this->makeSpanLink($firstRole['role'], $firstRole['role_span']) : null,
            'getCurrentRole' => $this->getCurrentRole($span),
            'getTenseVerb' => $this->getTenseVerb($span),
            'getIsVerb' => $this->getIsVerb($span),
            'getHasVerb' => $this->getHasVerb($span),
            'getHaveVerb' => $this->getHaveVerb($span),
            'getWasVerb' => $this->getWasVerb($span),
            'getHadVerb' => $this->getHadVerb($span),
            'getAlbumCount' => $this->getDiscography($span)->count(),
            'getLatestAlbum' => ($latestAlbum = $this->getDiscography($span)->sortByDesc('date')->first()) ? $this->makeSpanLink($latestAlbum['thing'], $latestAlbum['thing_span'] ?? null) : null,
            'getFirstAlbum' => ($firstAlbum = $this->getDiscography($span)->first()) ? $this->makeSpanLink($firstAlbum['thing'], $firstAlbum['thing_span'] ?? null) : null,
            'getHumanReadableReleaseDate' => $this->getHumanReadableReleaseDate($span),
            'getCreator' => $this->getCreator($span),
            'getTrackCount' => $this->getTracks($span)->count(),
            'getAlbum' => $this->getAlbum($span),
            'getArtistNames' => $this->getArtistNames($span),
            'getFirstArtistName' => $this->getFirstArtistName($span),
            'getDuration' => $this->getDuration($span),
            'getProgrammeEpisodeCount' => $this->getProgrammeEpisodeCount($span),
            'getAge' => $this->getAge($span),
            'getTrackArtist' => $this->getTrackArtist($span),
            'getTrackReleaseDate' => $this->getTrackReleaseDate($span),
            'getTrackAlbum' => $this->getTrackAlbum($span),
            'getEpisodeProgrammeName' => $this->getEpisodeProgrammeName($span),
            'getEpisodeBroadcastDate' => $this->getEpisodeBroadcastDate($span),
            'getFeaturedSpanName' => $this->getFeaturedSpanName($span),
            'getPhotoDate' => $this->getPhotoDate($span),
            'getPhotoDatePreposition' => $this->getPhotoDatePreposition($span),
            'getFeaturedSpanAgeAtPhotoDate' => $this->getFeaturedSpanAgeAtPhotoDate($span),
            'getPhotoPeopleAtPhotoDate' => $this->getPhotoPeopleAtPhotoDate($span),
            'getFeaturedPersonPronoun' => $this->getFeaturedPersonPronoun($span),
            'getRoleAtPhotoDate' => $this->getRoleAtPhotoDate($span),
            'getRoleOrganisationAtPhotoDate' => $this->getRoleOrganisationAtPhotoDate($span),
            'getMembershipAtPhotoDate' => $this->getMembershipAtPhotoDate($span),
            'getResidenceAtPhotoDate' => $this->getResidenceAtPhotoDate($span),
            'getEducationAtPhotoDate' => $this->getEducationAtPhotoDate($span),
            'getEmploymentRoleAtPhotoDate' => $this->getEmploymentRoleAtPhotoDate($span),
            'getEmploymentOrganisationAtPhotoDate' => $this->getEmploymentOrganisationAtPhotoDate($span),
            'getPlaqueFeatures' => $this->getPlaqueFeatures($span),
            'getPlaqueLocation' => $this->getPlaqueLocation($span),
            'getAtDateDisplay' => $this->getAtDateDisplay($span),
            'getYearsDeadAtDate' => $this->getYearsDeadAtDate($span),
            'getYearsUntilBirthAtDate' => $this->getYearsUntilBirthAtDate($span),
            'getAgeAtDate' => $this->getAgeAtDate($span),
            'getCurrentActivitiesAtDate' => $this->getCurrentActivitiesAtDate($span),
            'getRecentEventsAtDate' => $this->getRecentEventsAtDate($span),
            'getUpcomingEventsAtDate' => $this->getUpcomingEventsAtDate($span),
            'getResidenceAtDate' => $this->getResidenceAtDate($span),
            'getEmploymentRoleAtDate' => $this->getEmploymentRoleAtDate($span),
            'getEmploymentOrganisationAtDate' => $this->getEmploymentOrganisationAtDate($span),
            'getEducationAtDate' => $this->getEducationAtDate($span),
            'getEducationPhaseAtDate' => $this->getEducationPhaseAtDate($span),
            'getRelationshipAtDate' => $this->getRelationshipAtDate($span),
            'getCurrentRoleHolders' => $span->type_id === 'role' ? $this->getCurrentRoleHolders($span) : null,
            'getFirstCurrentRoleHolder' => $span->type_id === 'role' ? $this->getFirstCurrentRoleHolder($span) : null,
            'getTotalRoleHoldersCount' => $span->type_id === 'role' ? $this->getTotalRoleHoldersCount($span) : null,
            default => null,
        };

        // Add debug info for birth_location method (only in development)
        // Temporarily disabled to prevent memory issues with people who have many connections
        // if ($method === 'getBirthLocation' && app()->environment('local', 'development')) {
        //     $debug = $this->getBirthLocationDebug($span);
        //     if ($debug && $result !== null) {
        //         // Only add debug info if we have a non-null result
        //         $result = [
        //             'value' => $result,
        //             'debug' => $debug
        //         ];
        //     }
        // }

        return $result;
    }

    protected function makeSpanLink($name, $span = null, $date = null)
    {
        if ($span && $span instanceof \App\Models\Span) {
            // Use time-travel route if date is provided
            if ($date) {
                $link = route('spans.at-date', ['span' => $span, 'date' => $date]);
            } else {
                $link = route('spans.show', $span);
            }
            
            return \App\Support\SpanLink::html($span, $name, 'text-decoration-none', $link);
        }
        return e($name);
    }

    /**
     * Get human-readable birth date
     */
    protected function getHumanReadableBirthDate(Span $span): string
    {
        return $this->formatHumanReadableDate($span->start_year, $span->start_month, $span->start_day);
    }

    /**
     * Get human-readable death date
     */
    protected function getHumanReadableDeathDate(Span $span): string
    {
        return $this->formatHumanReadableDate($span->end_year, $span->end_month, $span->end_day);
    }

    /**
     * Get birth preposition (on vs in)
     */
    protected function getBirthPreposition(Span $span): string
    {
        return $this->getDatePreposition($span->start_year, $span->start_month, $span->start_day);
    }

    /**
     * Get human-readable formation date
     */
    protected function getHumanReadableFormationDate(Span $span): string
    {
        return $this->formatHumanReadableDate($span->start_year, $span->start_month, $span->start_day);
    }

    /**
     * Format a date in human-readable format
     */
    protected function formatHumanReadableDate(?int $year, ?int $month, ?int $day): string
    {
        if (!$year) {
            return '';
        }

        // If we have day, month, and year, format as "13 February, 1976"
        if ($day && $month) {
            $monthName = date('F', mktime(0, 0, 0, $month, 1));
            $dateText = $day . ' ' . $monthName . ', ' . $year;
            return $this->makeDateLink($dateText, $year, $month, $day);
        }

        // If we have month and year, format as "February 1976"
        if ($month) {
            $monthName = date('F', mktime(0, 0, 0, $month, 1));
            $dateText = $monthName . ' ' . $year;
            return $this->makeDateLink($dateText, $year, $month, null);
        }

        // If we only have year, return just the year
        $dateText = (string) $year;
        return $this->makeDateLink($dateText, $year, null, null);
    }

    /**
     * Create a link to a date page
     */
    protected function makeDateLink(string $dateText, ?int $year, ?int $month, ?int $day): string
    {
        if (!$year) {
            return $dateText;
        }

        // Generate the date URL based on precision
        if ($day && $month) {
            // Full date: YYYY-MM-DD
            $dateUrl = sprintf('%04d-%02d-%02d', $year, $month, $day);
        } elseif ($month) {
            // Month and year: YYYY-MM
            $dateUrl = sprintf('%04d-%02d', $year, $month);
        } else {
            // Year only: YYYY
            $dateUrl = (string) $year;
        }

        $url = route('date.explore', ['date' => $dateUrl]);
        
        // Debug: Log the generated URL
        if (app()->environment('local', 'development')) {
            \Log::info('Generated date URL', ['url' => $url, 'dateUrl' => $dateUrl]);
        }
        
        return '<a href="' . $url . '" class="text-decoration-none">' . e($dateText) . '</a>';
    }

    /**
     * Get the appropriate preposition for a date
     */
    protected function getDatePreposition(?int $year, ?int $month, ?int $day): string
    {
        if (!$year) {
            return 'born in';
        }

        // If we have day, month, and year, use "born on"
        if ($day && $month) {
            return 'born on';
        }

        // If we have month and year, or just year, use "born in"
        return 'born in';
    }

    /**
     * Get the appropriate preposition for a date based on precision
     * Returns "on" for full dates (day + month + year) and "in" for partial dates (year only or month + year)
     */
    protected function getGenericDatePreposition(?int $year, ?int $month, ?int $day): string
    {
        if (!$year) {
            return 'in';
        }

        // Only use "on" if we have day, month, AND year (full date)
        if ($day && $month) {
            return 'on';
        }

        // Use "in" for year only, month+year, or any other partial date
        return 'in';
    }

    /**
     * Get birth location for a person
     */
    protected function getBirthLocation(Span $person): ?string
    {
        if (!$person->start_year) {
            return null;
        }

        $bestMatch = null;
        $bestScore = 0;

        foreach ($this->getResidences($person) as $residence) {
            $placeSpan = $residence['place_span'] ?? null;
            $connectionSpan = $residence['connection_span'] ?? null;
            if (!$placeSpan || $placeSpan->type_id !== 'place' || !$connectionSpan) {
                continue;
            }

            $score = $this->calculateBirthLocationScore(
                $person->start_year, $person->start_month, $person->start_day,
                $connectionSpan->start_year, $connectionSpan->start_month, $connectionSpan->start_day,
                $connectionSpan->end_year, $connectionSpan->end_month, $connectionSpan->end_day
            );

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestMatch = $residence;
            }
        }

        if ($bestScore >= 1 && $bestMatch && ($bestMatch['place_span']->type_id ?? null) === 'place') {
            $placeSpan = $bestMatch['place_span'];
            $displayName = $this->getDisplayPlaceName($placeSpan);
            $linkSpan = $this->nearestCitySpanForStory($placeSpan) ?? $placeSpan;
            return $this->makeSpanLink($displayName, $linkSpan);
        }

        return null;
    }

    /**
     * Normalise city names for comparison/deduplication (strip "City of", "Greater " prefixes).
     */
    protected function normalizeCityName(?string $name): string
    {
        $name = trim($name ?? '');
        if (stripos($name, 'City of ') === 0) {
            $name = substr($name, 8);
        }
        if (stripos($name, 'Greater ') === 0) {
            $name = substr($name, 8);
        }
        return trim($name);
    }

    /**
     * City-level display name from OSM hierarchy already on the place (no spatial scan).
     */
    protected function getDisplayPlaceName(Span $placeSpan): string
    {
        $id = $placeSpan->id;
        if (! array_key_exists($id, $this->nearestCityNameCache)) {
            $this->nearestCityNameCache[$id] = $placeSpan->getNearestCityNameFromHierarchy() ?? $placeSpan->name;
        }

        return $this->nearestCityNameCache[$id];
    }

    /**
     * Place to link for a city name: hierarchy (if this place is a city), else a
     * preloaded span with that name, else the original place.
     */
    private function nearestCitySpanForStory(Span $placeSpan): ?Span
    {
        $id = $placeSpan->id;
        if (! array_key_exists($id, $this->nearestCitySpanCache)) {
            $fromHierarchy = $placeSpan->getNearestCitySpanFromHierarchy();
            if ($fromHierarchy) {
                $this->nearestCitySpanCache[$id] = $fromHierarchy;
            } else {
                $name = $this->getDisplayPlaceName($placeSpan);
                $normalised = strtolower($this->normalizeCityName($name));
                $this->nearestCitySpanCache[$id] = $this->storyCitySpansByNormalisedName[$normalised]
                    ?? $this->storyCitySpansByNormalisedName[strtolower($name)]
                    ?? $placeSpan;
            }
        }

        return $this->nearestCitySpanCache[$id];
    }

    /**
     * Get debug information for birth location (separate method to avoid recursion)
     */
    protected function getBirthLocationDebug(Span $person): ?array
    {
        if (!$person->start_year) {
            return ['error' => 'No birth year'];
        }

        $residenceConnections = $this->getResidences($person)->take(20);

        $debug = [
            'birth_year' => $person->start_year,
            'birth_month' => $person->start_month,
            'birth_day' => $person->start_day,
            'residence_connections_count' => $residenceConnections->count(),
            'residence_details' => []
        ];

        // Find the best matching residence for birth location
        $bestMatch = null;
        $bestScore = 0;

        foreach ($residenceConnections as $residence) {
            $placeSpan = $residence['place_span'] ?? null;
            $connectionSpan = $residence['connection_span'] ?? null;
            if (!$placeSpan || $placeSpan->type_id !== 'place') {
                continue;
            }
            if (!$connectionSpan) {
                $debug['residence_details'][] = [
                    'place' => $placeSpan->name,
                    'no_connection_span' => true
                ];
                continue;
            }

            $score = $this->calculateBirthLocationScore(
                $person->start_year, $person->start_month, $person->start_day,
                $connectionSpan->start_year, $connectionSpan->start_month, $connectionSpan->start_day,
                $connectionSpan->end_year, $connectionSpan->end_month, $connectionSpan->end_day
            );

            $debug['residence_details'][] = [
                'place' => $placeSpan->name,
                'start_year' => $connectionSpan->start_year,
                'start_month' => $connectionSpan->start_month,
                'start_day' => $connectionSpan->start_day,
                'end_year' => $connectionSpan->end_year,
                'end_month' => $connectionSpan->end_month,
                'end_day' => $connectionSpan->end_day,
                'score' => $score
            ];

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestMatch = $residence;
            }
        }

        $debug['best_score'] = $bestScore;
        $bestPlace = $bestMatch['place_span'] ?? null;
        $debug['best_match_place'] = ($bestPlace && $bestPlace->type_id === 'place')
            ? $bestPlace->name
            : null;

        // Store debug info in a way we can access it
        if (app()->environment('local', 'development')) {
            \Log::info('Birth location debug', $debug);
        }

        // Return the debug array, not the actual birth location
        return $debug;
    }

    /**
     * Calculate a score for how well a residence connection matches the birth date
     * Higher scores indicate better matches
     */
    protected function calculateBirthLocationScore(
        ?int $birthYear, ?int $birthMonth, ?int $birthDay,
        ?int $residenceStartYear, ?int $residenceStartMonth, ?int $residenceStartDay,
        ?int $residenceEndYear, ?int $residenceEndMonth, ?int $residenceEndDay
    ): int {
        $score = 0;

        // Year match is most important
        if ($birthYear && $residenceStartYear && $birthYear == $residenceStartYear) {
            $score += 10;
        }

        // Check if birth date falls within residence period
        if ($birthYear && $residenceStartYear && $residenceEndYear) {
            if ($birthYear >= $residenceStartYear && $birthYear <= $residenceEndYear) {
                $score += 5;
            }
        }

        // Month match (if we have both)
        if ($birthMonth && $residenceStartMonth && $birthMonth == $residenceStartMonth) {
            $score += 3;
        }

        // Day match (if we have both)
        if ($birthDay && $residenceStartDay && $birthDay == $residenceStartDay) {
            $score += 2;
        }

        // Bonus for exact date match
        if ($birthYear == $residenceStartYear && 
            $birthMonth == $residenceStartMonth && 
            $birthDay == $residenceStartDay) {
            $score += 5;
        }

        // Bonus for ongoing residence that started before birth
        if ($birthYear && $residenceStartYear && $birthYear >= $residenceStartYear && !$residenceEndYear) {
            $score += 3;
        }

        return $score;
    }

    protected function getResidences(Span $person): Collection
    {
        $cacheKey = $person->id;
        if (isset($this->residencesCache[$cacheKey])) {
            return $this->residencesCache[$cacheKey];
        }

        $connections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('residence')
                ->filter(fn ($c) => $c->child && $c->child->type_id === 'place')
                ->take(100)
            : $person->connectionsAsSubjectWithAccess($this->currentUser)
                ->where('type_id', 'residence')
                ->whereHas('child', function ($query) {
                    $query->where('type_id', 'place');
                })
                ->with(['child', 'connectionSpan'])
                ->limit(100)
                ->get();

        $residences = $connections->map(function ($connection) {
                $connectionSpan = $connection->connectionSpan;
                return [
                    'place' => $connection->child->name,
                    'place_span' => $connection->child,
                    'connection' => $connection,
                    'connection_span' => $connectionSpan,
                    'start_year' => $connectionSpan?->start_year,
                    'start_month' => $connectionSpan?->start_month,
                    'start_day' => $connectionSpan?->start_day,
                    'start_precision' => $connectionSpan?->start_precision ?? 'year',
                    'end_year' => $connectionSpan?->end_year,
                    'end_month' => $connectionSpan?->end_month,
                    'end_day' => $connectionSpan?->end_day,
                    'end_precision' => $connectionSpan?->end_precision ?? 'year',
                    // Keep formatted dates for backwards compatibility
                    'start_date' => $connectionSpan?->formatted_start_date,
                    'end_date' => $connectionSpan?->formatted_end_date,
                ];
            })
            ->sortBy(function ($residence) {
                $year = $residence['start_year'] ?? $residence['end_year'] ?? PHP_INT_MAX;
                $month = $residence['start_month'] ?? $residence['end_month'] ?? 12;
                $day = $residence['start_day'] ?? $residence['end_day'] ?? 31;

                return sprintf('%08d-%02d-%02d', $year, $month, $day);
            })
            ->values();

        $this->residencesCache[$cacheKey] = $residences;

        return $residences;
    }

    protected function getResidencePlaces(Span $person): string
    {
        $residences = $this->getResidences($person);
        $seenKeys = [];
        $uniqueCities = [];

        foreach ($residences as $residence) {
            $placeSpan = $residence['place_span'];

            if ($placeSpan) {
                $displayName = $this->getDisplayPlaceName($placeSpan);
                $linkSpan = $this->nearestCitySpanForStory($placeSpan) ?? $placeSpan;
                $linkOrText = $this->makeSpanLink($displayName, $linkSpan);
            } else {
                $displayName = $residence['place'];
                $linkOrText = e($displayName);
            }

            $key = strtolower($this->normalizeCityName($displayName ?: $residence['place']));
            if ($key === '') {
                $key = strtolower(trim($residence['place'] ?? ''));
            }
            if ($key !== '' && !isset($seenKeys[$key])) {
                $seenKeys[$key] = true;
                $uniqueCities[] = $linkOrText;
            }
        }

        return $this->formatList($uniqueCities);
    }

    protected function getLongestResidenceData(Span $person, string $field): ?string
    {
        $residences = $this->getResidences($person);
        $longest = null;
        $maxYears = 0.0;
        
        foreach ($residences as $res) {
            // Only consider residences with both start and end dates from the connection span
            // Do NOT use fallback dates (person's death date or today's date)
            if ($res['start_year'] && $res['end_year']) {
                // Validate that the end_year is reasonable and not a fallback
                // If end_year is in the future or more than 150 years after start_year, skip it
                $currentYear = (int)date('Y');
                $yearsDifference = $res['end_year'] - $res['start_year'];
                
                // Skip if end_year is unreasonably far in the future (likely a fallback to today)
                // Allow end_year up to current year (for ongoing residences), but skip if it's clearly wrong
                // Check if end_year is after the person's death date (if they're deceased)
                $personDeathYear = $person->end_year;
                if ($personDeathYear && $res['end_year'] > $personDeathYear) {
                    // End year is after person's death - this is definitely wrong
                    Log::warning('Skipping residence with end_year after person death (invalid data)', [
                        'person_id' => $person->id,
                        'person_name' => $person->name,
                        'person_death_year' => $personDeathYear,
                        'place' => $res['place'],
                        'start_year' => $res['start_year'],
                        'end_year' => $res['end_year'],
                    ]);
                    continue;
                }
                
                // Skip if the duration is unreasonably long (more than 150 years)
                // This catches cases where end_year might be set to today's date incorrectly
                if ($yearsDifference > 150) {
                    Log::warning('Skipping residence with unreasonably long duration (likely data error)', [
                        'person_id' => $person->id,
                        'person_name' => $person->name,
                        'place' => $res['place'],
                        'start_year' => $res['start_year'],
                        'end_year' => $res['end_year'],
                        'years_difference' => $yearsDifference,
                        'connection_span_id' => $res['connection_span']?->id
                    ]);
                    continue;
                }
                
                // Use the actual connection span dates with proper precision handling
                $duration = $this->calculateDurationInYears(
                    $res['start_year'],
                    $res['start_month'],
                    $res['start_day'],
                    $res['start_precision'],
                    $res['end_year'],
                    $res['end_month'],
                    $res['end_day'],
                    $res['end_precision']
                );
                
                // Validate the calculated duration is reasonable
                if ($duration > 0 && $duration <= 150) {
                    if ($duration > $maxYears) {
                        $maxYears = $duration;
                        $longest = $res;
                    }
                } else {
                    Log::warning('Skipping residence with invalid calculated duration', [
                        'person_id' => $person->id,
                        'person_name' => $person->name,
                        'place' => $res['place'],
                        'start_year' => $res['start_year'],
                        'end_year' => $res['end_year'],
                        'calculated_duration' => $duration,
                        'connection_span_id' => $res['connection_span']?->id
                    ]);
                }
            }
        }
        
        if (!$longest) {
            return null;
        }
        
        return match ($field) {
            'place' => $this->makeSpanLink(
                $this->getDisplayPlaceName($longest['place_span']),
                $this->nearestCitySpanForStory($longest['place_span']) ?? $longest['place_span']
            ),
            'duration' => $this->formatDuration($maxYears),
            default => null,
        };
    }

    protected function getEducation(Span $person): Collection
    {
        $connections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('education')
                ->filter(fn ($c) => $c->child && $c->child->type_id === 'organisation')
            : $person->connectionsAsSubjectWithAccess($this->currentUser)
                ->where('type_id', 'education')
                ->whereHas('child', function ($query) {
                    $query->where('type_id', 'organisation');
                })
                ->with(['child', 'connectionSpan'])
                ->get();

        return $connections->map(function ($connection) {
            return [
                'organisation' => $connection->child->name,
                'organisation_span' => $connection->child,
                'start_date' => $connection->connectionSpan?->formatted_start_date,
                'end_date' => $connection->connectionSpan?->formatted_end_date,
            ];
        });
    }

    protected function getEducationInstitutions(Span $person): string
    {
        $institutions = $this->getEducation($person);
        $links = $institutions->map(function ($edu) {
            $org = $edu['organisation_span'] ?? null;
            if ($org) {
                return $this->makeSpanLink($edu['organisation'], $org);
            }
            return e($edu['organisation']);
        })->toArray();
        return $this->formatList($links);
    }

    protected function getWork(Span $person): Collection
    {
        $connections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('employment')
                ->filter(fn ($c) => $c->child && $c->child->type_id === 'organisation')
            : $person->connectionsAsSubjectWithAccess($this->currentUser)
                ->where('type_id', 'employment')
                ->whereHas('child', function ($query) {
                    $query->where('type_id', 'organisation');
                })
                ->with(['child', 'connectionSpan'])
                ->get();

        return $connections->map(function ($connection) {
            return [
                'organisation' => $connection->child->name,
                'organisation_span' => $connection->child,
                'start_date' => $connection->connectionSpan?->formatted_start_date,
                'end_date' => $connection->connectionSpan?->formatted_end_date,
            ];
        });
    }

    protected function getWorkOrganisations(Span $person): string
    {
        $organisations = $this->getWork($person);
        $links = $organisations->map(function ($work) {
            $org = $work['organisation_span'] ?? null;
            if ($org) {
                return $this->makeSpanLink($work['organisation'], $org);
            }
            return e($work['organisation']);
        })->toArray();
        return $this->formatList($links);
    }

    protected function getMostRecentJobData(Span $person, string $field): ?string
    {
        $work = $this->getWork($person);
        $mostRecent = null;
        $latest = null;
        
        foreach ($work as $job) {
            // Prioritize ongoing jobs (no end_date) over past jobs
            if (!$job['end_date']) {
                // This is an ongoing job - it's automatically the most recent
                $mostRecent = $job;
                break;
            } else {
                // This is a past job - check if it's the latest past job
                $end = Carbon::parse($job['end_date']);
                if (!$latest || $end->gt($latest)) {
                    $latest = $end;
                    $mostRecent = $job;
                }
            }
        }
        
        return $mostRecent[$field] ?? null;
    }

    protected function getMostRecentJobOrganisation(Span $person): ?string
    {
        $work = $this->getWork($person);
        $mostRecent = null;
        $latest = null;
        
        foreach ($work as $job) {
            // Prioritize ongoing jobs (no end_date) over past jobs
            if (!$job['end_date']) {
                // This is an ongoing job - it's automatically the most recent
                $mostRecent = $job;
                break;
            } else {
                // This is a past job - check if it's the latest past job
                $end = Carbon::parse($job['end_date']);
                if (!$latest || $end->gt($latest)) {
                    $latest = $end;
                    $mostRecent = $job;
                }
            }
        }
        
        if (!$mostRecent) {
            return null;
        }

        $org = $mostRecent['organisation_span'] ?? null;

        if ($org) {
            return $this->makeSpanLink($mostRecent['organisation'], $org);
        }

        return e($mostRecent['organisation']);
    }

    protected function getRelationships(Span $person): Collection
    {
        return $this->relationshipConnections($person)
            ->map(function ($connection) use ($person) {
                $partner = $this->relationshipPartner($connection, $person);
                if (! $partner) {
                    return null;
                }

                $connectionSpan = $connection->connectionSpan;

                return [
                    'person' => $partner->name,
                    'person_span' => $partner,
                    'start_date' => $connectionSpan?->formatted_start_date,
                    'end_date' => $connectionSpan?->formatted_end_date,
                    'start_year' => $connectionSpan?->start_year,
                    'start_month' => $connectionSpan?->start_month,
                    'start_day' => $connectionSpan?->start_day,
                    'start_precision' => $connectionSpan?->start_precision,
                    'end_year' => $connectionSpan?->end_year,
                    'end_month' => $connectionSpan?->end_month,
                    'end_day' => $connectionSpan?->end_day,
                    'end_precision' => $connectionSpan?->end_precision,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Past relationships for the story sentence, excluding the current partner
     * so that person is not named twice. Ordered by start date.
     */
    protected function getPastRelationships(Span $person): Collection
    {
        $relationships = $this->getRelationships($person);
        $current = $this->getCurrentRelationshipData($person, 'person');
        $currentId = $current['span']->id ?? null;

        $past = $currentId
            ? $relationships->filter(fn ($rel) => ($rel['person_span']->id ?? null) !== $currentId)
            : $relationships;

        return $past->sortBy(function ($rel) {
            return sprintf(
                '%08d-%02d-%02d',
                $rel['start_year'] ?? PHP_INT_MAX,
                $rel['start_month'] ?? 0,
                $rel['start_day'] ?? 0
            );
        })->values();
    }

    protected function getPastRelationshipPartnerNames(Span $person): string
    {
        $links = $this->getPastRelationships($person)->map(function ($rel) {
            return $this->makeSpanLink($rel['person'], $rel['person_span'] ?? null);
        })->toArray();

        return $this->formatList($links);
    }

    /**
     * Relationship connections are symmetrical: this person may be stored as
     * either the subject or the object. Count both directions as the same.
     */
    protected function relationshipConnections(Span $person): Collection
    {
        if ($this->precomputedForStory) {
            $asSubject = $this->precomputedForStory->getParentByType('relationship')
                ->filter(fn ($connection) => $connection->child && $connection->child->type_id === 'person');
            $asObject = $this->precomputedForStory->getChildByType('relationship')
                ->filter(fn ($connection) => $connection->parent && $connection->parent->type_id === 'person');
        } else {
            $asSubject = $person->connectionsAsSubjectWithAccess($this->currentUser)
                ->where('type_id', 'relationship')
                ->whereHas('child', function ($query) {
                    $query->where('type_id', 'person');
                })
                ->with(['child', 'parent', 'connectionSpan'])
                ->get();
            $asObject = $person->connectionsAsObjectWithAccess($this->currentUser)
                ->where('type_id', 'relationship')
                ->whereHas('parent', function ($query) {
                    $query->where('type_id', 'person');
                })
                ->with(['child', 'parent', 'connectionSpan'])
                ->get();
        }

        return $asSubject->concat($asObject)
            ->unique(function ($connection) {
                $ids = [$connection->parent_id, $connection->child_id];
                sort($ids);

                return implode(':', $ids);
            })
            ->values();
    }

    protected function relationshipPartner(Connection $connection, Span $person): ?Span
    {
        $partner = $connection->parent_id === $person->id
            ? $connection->child
            : $connection->parent;

        if (! $partner || $partner->type_id !== 'person' || $partner->id === $person->id) {
            return null;
        }

        return $partner;
    }

    protected function getCurrentRelationshipData(Span $person, string $field): ?array
    {
        $relationships = $this->getRelationships($person);
        foreach ($relationships as $rel) {
            if (!$rel['end_date']) {
                return [
                    'name' => $rel['person'],
                    'span' => $rel['person_span'],
                ];
            }
        }
        return null;
    }

    /**
     * True when there is a relationship with someone other than the current partner.
     * A sole current relationship should not also produce "has had a relationship with".
     */
    protected function hasRelationshipsBesidesCurrent(Span $person): bool
    {
        $relationships = $this->getRelationships($person);
        if ($relationships->isEmpty()) {
            return false;
        }

        $current = $this->getCurrentRelationshipData($person, 'person');
        if ($current === null) {
            return true;
        }

        $currentId = $current['span']->id ?? null;

        return $relationships->contains(function ($rel) use ($currentId) {
            $partnerId = $rel['person_span']->id ?? null;

            return $partnerId !== $currentId;
        });
    }

    protected function getLongestRelationshipData(Span $person, string $field): ?array
    {
        $relationships = $this->getRelationships($person);
        $longest = null;
        $maxDuration = 0;
        foreach ($relationships as $rel) {
            if ($rel['start_year'] && $rel['end_year']) {
                $duration = $this->calculateDurationInYears(
                    $rel['start_year'], $rel['start_month'], $rel['start_day'], $rel['start_precision'],
                    $rel['end_year'], $rel['end_month'], $rel['end_day'], $rel['end_precision']
                );
                if ($duration > $maxDuration) {
                    $maxDuration = $duration;
                    $longest = $rel;
                }
            }
        }
        if (!$longest) {
            return null;
        }
        return [
            'name' => $longest['person'],
            'span' => $longest['person_span'],
            'duration' => $this->formatDuration($maxDuration),
        ];
    }

    /**
     * Calculate duration in years between two dates, accounting for precision
     */
    protected function calculateDurationInYears(
        int $startYear, ?int $startMonth, ?int $startDay, string $startPrecision,
        int $endYear, ?int $endMonth, ?int $endDay, string $endPrecision
    ): float {
        // Validate that end year is not less than start year
        if ($endYear < $startYear) {
            Log::warning('Invalid date range in calculateDurationInYears', [
                'start_year' => $startYear,
                'end_year' => $endYear,
                'start_precision' => $startPrecision,
                'end_precision' => $endPrecision
            ]);
            return 0.0;
        }
        
        // For year precision, use the year difference
        if ($startPrecision === 'year' && $endPrecision === 'year') {
            return (float)($endYear - $startYear);
        }
        
        // For month precision, calculate based on months
        if ($startPrecision === 'month' && $endPrecision === 'month') {
            $startMonth = $startMonth ?? 1;
            $endMonth = $endMonth ?? 1;
            $monthsDiff = ($endYear - $startYear) * 12 + ($endMonth - $startMonth);
            return $monthsDiff / 12.0;
        }
        
        // For day precision, calculate exact days and convert to years
        if ($startPrecision === 'day' && $endPrecision === 'day') {
            $startDate = Carbon::createFromDate($startYear, $startMonth ?? 1, $startDay ?? 1);
            $endDate = Carbon::createFromDate($endYear, $endMonth ?? 1, $endDay ?? 1);
            // Use diffInDays then convert to years for more accurate calculation
            $days = $startDate->diffInDays($endDate);
            return $days / 365.25; // Account for leap years
        }
        
        // Mixed precision: use the least precise method
        if ($startPrecision === 'year' || $endPrecision === 'year') {
            return $endYear - $startYear;
        }
        
        // Default to year difference for safety
        return $endYear - $startYear;
    }

    /**
     * Format duration in a human-readable way
     */
    protected function formatDuration(float $years): string
    {
        if ($years < 1) {
            $months = round($years * 12);
            return $months . ' month' . ($months !== 1 ? 's' : '');
        } elseif ($years < 2) {
            return round($years, 1) . ' year';
        } else {
            return round($years) . ' years';
        }
    }

    /**
     * Immediate family already walked for the family card, when this person is the story subject.
     *
     * @return Collection<int, Span>|null
     */
    protected function familyDataSpansForSubject(Span $person, string $key, ?int $generation = null): ?Collection
    {
        if ($this->familyDataForStory === null || $this->storySubjectId === null || $person->id !== $this->storySubjectId) {
            return null;
        }

        $items = collect($this->familyDataForStory[$key] ?? []);

        if ($generation !== null) {
            return $items
                ->filter(fn ($item) => ($item['generation'] ?? null) === $generation)
                ->pluck('span')
                ->filter()
                ->values();
        }

        return $items->filter()->values();
    }

    protected function getParentSpans(Span $person): Collection
    {
        $fromFamily = $this->familyDataSpansForSubject($person, 'ancestors', 1);
        if ($fromFamily !== null) {
            return $fromFamily;
        }

        if ($this->precomputedForStory) {
            return $this->precomputedForStory->getChildByType('family')
                ->map(fn ($connection) => $connection->parent)
                ->filter(fn ($parent) => $parent && $parent->type_id === 'person')
                ->unique('id')
                ->values();
        }

        return $person->parents;
    }

    protected function getChildSpans(Span $person): Collection
    {
        $fromFamily = $this->familyDataSpansForSubject($person, 'descendants', 1);
        if ($fromFamily !== null) {
            return $fromFamily;
        }

        if ($this->precomputedForStory) {
            return $this->precomputedForStory->getParentByType('family')
                ->map(fn ($connection) => $connection->child)
                ->filter(fn ($child) => $child && $child->type_id === 'person')
                ->unique('id')
                ->values();
        }

        return $person->children;
    }

    protected function getParentNames(Span $person): string
    {
        $parentLinks = $this->getParentSpans($person)->map(function ($parent) {
            return $this->makeSpanLink($parent->name, $parent);
        })->toArray();
        return $this->formatList($parentLinks);
    }

    protected function getChildNames(Span $person): string
    {
        $childLinks = $this->getChildSpans($person)->map(function ($child) {
            return $this->makeSpanLink($child->name, $child);
        })->toArray();
        return $this->formatList($childLinks);
    }

    protected function getSiblingSpans(Span $person): Collection
    {
        $id = $person->id;
        if (! array_key_exists($id, $this->siblingsCache)) {
            $fromFamily = $this->familyDataSpansForSubject($person, 'siblings');
            $this->siblingsCache[$id] = $fromFamily ?? $person->siblings();
        }

        return $this->siblingsCache[$id];
    }

    protected function getSiblingNames(Span $person): string
    {
        $siblingLinks = $this->getSiblingSpans($person)->map(function ($sibling) {
            return $this->makeSpanLink($sibling->name, $sibling);
        })->toArray();
        return $this->formatList($siblingLinks);
    }

    protected function getBandMembers(Span $band): Collection
    {
        $connections = $this->precomputedForStory
            ? $this->precomputedForStory->getChildByType('membership')
                ->filter(fn ($c) => $c->parent && $c->parent->type_id === 'person')
            : $band->connectionsAsObjectWithAccess($this->currentUser)
                ->where('type_id', 'membership')
                ->whereHas('parent', function ($query) {
                    $query->where('type_id', 'person');
                })
                ->with(['parent', 'connectionSpan'])
                ->get();

        return $connections->map(function ($connection) {
            return [
                'person' => $connection->parent->name,
                'person_span' => $connection->parent,
                'start_date' => $connection->connectionSpan?->formatted_start_date,
                'end_date' => $connection->connectionSpan?->formatted_end_date,
            ];
        });
    }

    protected function getBandMemberNames(Span $band): string
    {
        $members = $this->getBandMembers($band);
        $memberLinks = $members->pluck('person_span')->map(function ($span) {
            return $this->makeSpanLink($span->name, $span);
        })->toArray();
        return $this->formatList($memberLinks);
    }

    protected function getBandMemberships(Span $person): Collection
    {
        $connections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('membership')
                ->filter(fn ($c) => $c->child && $c->child->type_id === 'band')
            : $person->connectionsAsSubjectWithAccess($this->currentUser)
                ->where('type_id', 'membership')
                ->whereHas('child', function ($query) {
                    $query->where('type_id', 'band');
                })
                ->with(['child', 'connectionSpan'])
                ->get();

        return $connections->map(function ($connection) {
            return [
                'band' => $connection->child->name,
                'band_span' => $connection->child,
                'start_date' => $connection->connectionSpan?->formatted_start_date,
                'end_date' => $connection->connectionSpan?->formatted_end_date,
            ];
        });
    }

    protected function getBandMembershipNames(Span $person): string
    {
        $bands = $this->getBandMemberships($person);
        $bandLinks = $bands->pluck('band_span')->map(function ($span) {
            return $this->makeSpanLink($span->name, $span);
        })->toArray();
        return $this->formatList($bandLinks);
    }

    protected function getTenseVerb(Span $span): string
    {
        return $span->is_ongoing ? 'are' : 'were';
    }

    protected function getIsVerb(Span $span): string
    {
        $pronoun = $this->getPronoun($span, 'subject');
        $tense = $span->is_ongoing ? 'present' : 'past';
        
        // Handle plural "they" case
        if ($pronoun === 'they') {
            return $tense === 'present' ? 'are' : 'were';
        }
        
        // Handle singular cases
        return $tense === 'present' ? 'is' : 'was';
    }

    protected function getHasVerb(Span $span): string
    {
        return $span->is_ongoing ? 'has' : 'had';
    }

    protected function getHaveVerb(Span $span): string
    {
        return $span->is_ongoing ? 'have' : 'had';
    }

    protected function getWasVerb(Span $span): string
    {
        return $span->is_ongoing ? 'is' : 'was';
    }

    protected function getHadVerb(Span $span): string
    {
        return $span->is_ongoing ? 'has' : 'had';
    }

    protected function getObjectIsVerb(Span $person): string
    {
        // Get the first band membership to determine the verb tense
        $firstBand = $this->getBandMemberships($person)->first();
        if ($firstBand && $firstBand['band_span']) {
            // Use the band's ongoing status to determine tense
            return $firstBand['band_span']->is_ongoing ? 'is' : 'was';
        }
        
        // Fallback to person's status if no band found
        return $person->is_ongoing ? 'is' : 'was';
    }

    protected function getDiscography(Span $band): Collection
    {
        return $band->connectionsAsSubjectWithAccess($this->currentUser)
            ->where('type_id', 'created')
            ->whereHas('child', function ($query) {
                $query->where('type_id', 'thing');
            })
            ->with(['child', 'connectionSpan'])
            ->get()
            ->map(function ($connection) {
                return [
                    'thing' => $connection->child->name,
                    'thing_span' => $connection->child,
                    'date' => $connection->connectionSpan?->formatted_start_date,
                ];
            });
    }

    /**
     * Helper methods for template selection
     */
    protected function isEmptyData(array $data): bool
    {
        // Check for empty album count
        if (isset($data['album_count']) && $data['album_count'] === 0) {
            return true;
        }
        // Check for empty total role holders count
        if (isset($data['total_count']) && $data['total_count'] === 0) {
            return true;
        }
        if (isset($data['episode_count']) && (int) $data['episode_count'] === 0) {
            return true;
        }
        return false;
    }

    protected function isSingleData(array $data): bool
    {
        // Check for single count
        if (isset($data['count']) && $data['count'] === 1) {
            return true;
        }
        // Check for single total role holders count
        if (isset($data['total_count']) && $data['total_count'] === 1) {
            return true;
        }
        if (isset($data['episode_count']) && (int) $data['episode_count'] === 1) {
            return true;
        }
        return false;
    }

    protected function getMissingData(array $data): array
    {
        $missing = [];
        
        foreach ($data as $key => $value) {
            // Handle debug arrays (extract the actual value)
            if (is_array($value) && isset($value['value'])) {
                $value = $value['value'];
            }
            
            // Check if the value is null, empty string, empty array, or contains debug info
            if ($value === null || $value === '' || 
                (is_array($value) && empty($value)) ||
                (is_array($value) && isset($value['debug']))) {
                $missing[] = $key;
            }
        }
        
        return $missing;
    }

    protected function shouldUseFallback(array $data): bool
    {
        // Check for specific known cases
        if (isset($data['birth_location'])) {
            $birthLocation = $data['birth_location'];
            
            // Handle debug arrays (extract the actual value)
            if (is_array($birthLocation) && isset($birthLocation['value'])) {
                $birthLocation = $birthLocation['value'];
            }
            
            // If birth location is null, empty, or contains debug info, use fallback
            if ($birthLocation === null || $birthLocation === '' || 
                (is_array($birthLocation) && isset($birthLocation['debug']))) {
                return true;
            }
        }
        
        // Check for any missing data that would make the template awkward
        $missingData = $this->getMissingData($data);
        return !empty($missingData);
    }

    /**
     * Check if we should use the deceased template for age sentences
     */
    protected function shouldUseDeceasedTemplate(array $data, Span $span): bool
    {
        // For age sentences, we should use the deceased template if the person is dead
        // We can determine this by checking if the span has an end date and is not ongoing
        return $span->type_id === 'person' && 
               $span->end_year !== null && 
               !$span->is_ongoing;
    }

    /**
     * Format a list of items with proper grammar
     */
    protected function formatList(array $items): string
    {
        // Remove any null or empty values and re-index the array
        $items = array_values(array_filter($items, function ($item) {
            return $item !== null && $item !== '';
        }));
        
        if (empty($items)) {
            return '';
        }
        
        if (count($items) === 1) {
            return $items[0];
        } elseif (count($items) === 2) {
            return $items[0] . ' and ' . $items[1];
        } else {
            $last = array_pop($items);
            return implode(', ', $items) . ', and ' . $last;
        }
    }

    /**
     * Group sentences into paragraphs
     */
    protected function groupIntoSentences(array $sentences): array
    {
        if (empty($sentences)) {
            return [];
        }

        return [implode(' ', $sentences)];
    }

    /**
     * @param  array<string, string>  $generatedSentences
     * @param  list<string>  $sentences
     * @return list<string>
     */
    protected function photoStoryParagraphs(array $generatedSentences, array $sentences): array
    {
        $people = $generatedSentences['photo_people'] ?? null;
        unset($generatedSentences['photo_people']);

        $intro = array_values(array_filter($generatedSentences));
        if ($intro === [] && $people === null) {
            return $this->groupIntoSentences($sentences);
        }

        $paragraphs = [];
        if ($intro !== []) {
            $paragraphs[] = implode(' ', $intro);
        }
        if (is_string($people) && $people !== '') {
            $paragraphs[] = $people;
        }

        return $paragraphs;
    }

    /**
     * Generate metadata for the story
     */
    protected function generateMetadata(Span $span): array
    {
        $gender = $span->getMeta('gender');
        $isAlive = $span->is_ongoing;
        $tense = $isAlive ? 'present' : 'past';

        return [
            'gender' => $gender,
            'is_alive' => $isAlive,
            'tense' => $tense,
        ];
    }

    /**
     * Generate a generic story for unsupported span types
     */
    protected function generateGenericStory(Span $span): array
    {
        $story = [];
        $isOngoing = $span->is_ongoing;
        $tense = $isOngoing ? 'present' : 'past';

        if ($span->start_year) {
            $action = match ($span->type_id) {
                'person' => 'was born',
                'organisation' => 'was founded',
                'event' => 'began',
                'band' => 'was formed',
                default => 'started',
            };
            $story[] = "{$span->name} {$action} in {$span->formatted_start_date}.";
        }

        if ($span->description) {
            $story[] = $span->description;
        }

        return [
            'title' => "The Story of {$span->name}",
            'paragraphs' => $this->groupIntoSentences($story),
            'metadata' => [
                'is_ongoing' => $isOngoing,
                'tense' => $tense,
            ]
        ];
    }

    protected function getFormationLocation(Span $span): ?string
    {
        $locationName = $span->getMeta('formation_location');
        if (!$locationName) {
            return null;
        }
        
        // Try to find a place span with this name
        $placeSpan = \App\Models\Span::where('name', $locationName)
            ->where('type_id', 'place')
            ->first();
            
        if ($placeSpan) {
            return $this->makeSpanLink($locationName, $placeSpan);
        }
        
        return e($locationName);
    }

    /**
     * Generate a fallback sentence when no other information is available
     */
    protected function generateFallbackSentence(Span $span): string
    {
        // Photo (thing with subtype photo): custom fallback
        if ($span->type_id === 'thing' && ($span->metadata['subtype'] ?? null) === 'photo') {
            return $this->generatePhotoFallbackSentence($span);
        }

        $name = $this->makeSpanLink($span->name, $span);
        $spanType = $this->getHumanReadableSpanType($span->type_id);
        $tense = $span->is_ongoing ? 'is' : 'was';
        $article = $this->getArticleForSpanType($span->type_id);
        
        // Include subtype if available
        $subtype = $span->subtype;
        $subtypeText = $subtype ? "{$subtype} " : "";
        
        // Use the correct article based on subtype if available, otherwise use span type article
        $article = $subtype ? $this->getArticleForSubtype($subtype) : $article;
        
        // Check for start and end dates
        $hasStartDate = $span->start_year !== null;
        $hasEndDate = $span->end_year !== null;
        
        $closing = "That's all for now.";
        if ($span->type_id === 'place') {
            $nearestCity = $this->getDisplayPlaceName($span);
            $normalizedCity = strtolower($this->normalizeCityName($nearestCity));
            $normalizedPlaceName = strtolower($this->normalizeCityName($span->name));
            if ($normalizedCity !== '' && $normalizedCity !== $normalizedPlaceName) {
                $citySpan = $this->nearestCitySpanForStory($span);
                $closing = "It's in " . ($citySpan
                    ? $this->makeSpanLink($nearestCity, $citySpan)
                    : e($nearestCity)) . ".";
            }
        }

        if ($hasStartDate && $hasEndDate) {
            // Both start and end dates
            $startDate = $this->formatHumanReadableDate($span->start_year, $span->start_month, $span->start_day);
            $endDate = $this->formatHumanReadableDate($span->end_year, $span->end_month, $span->end_day);
            $startPreposition = $this->getGenericDatePreposition($span->start_year, $span->start_month, $span->start_day);
            $endPreposition = $this->getGenericDatePreposition($span->end_year, $span->end_month, $span->end_day);
            return "{$name} {$tense} {$article} {$subtypeText}{$spanType}. It started {$startPreposition} {$startDate} and ended {$endPreposition} {$endDate}. {$closing}";
        } elseif ($hasStartDate) {
            // Only start date
            $startDate = $this->formatHumanReadableDate($span->start_year, $span->start_month, $span->start_day);
            $startPreposition = $this->getGenericDatePreposition($span->start_year, $span->start_month, $span->start_day);
            return "{$name} {$tense} {$article} {$subtypeText}{$spanType}. It started {$startPreposition} {$startDate}. {$closing}";
        } elseif ($hasEndDate) {
            // Only end date
            $endDate = $this->formatHumanReadableDate($span->end_year, $span->end_month, $span->end_day);
            $endPreposition = $this->getGenericDatePreposition($span->end_year, $span->end_month, $span->end_day);
            return "{$name} {$tense} {$article} {$subtypeText}{$spanType}. It ended {$endPreposition} {$endDate}. {$closing}";
        } else {
            // No dates
            return "{$name} {$tense} {$article} {$subtypeText}{$spanType}. {$closing}";
        }
    }

    /**
     * Generate fallback sentence for a photo span (thing with subtype photo).
     * With featured: "This is a photo of {featured}. It was taken on {date}. It was taken in {location}."
     * Without featured: "This is a photo called {name}."
     */
    protected function generatePhotoFallbackSentence(Span $span): string
    {
        $featured = $span->connectionsAsSubject()
            ->where('type_id', 'features')
            ->with('child')
            ->get()
            ->map(fn ($conn) => $conn->child ? $this->makeSpanLink($conn->child->name, $conn->child) : null)
            ->filter()
            ->values();

        if ($featured->isEmpty()) {
            $name = $this->makeSpanLink($span->name, $span);
            return "This is a photo called {$name}.";
        }

        $featuredText = $featured->count() === 1
            ? $featured->first()
            : $featured->slice(0, -1)->join(', ') . ' and ' . $featured->last();

        $parts = ["This is a photo of {$featuredText}."];

        if ($span->start_year !== null) {
            $date = $this->formatHumanReadableDate($span->start_year, $span->start_month, $span->start_day);
            $parts[] = "It was taken on {$date}.";
        }

        $locationConn = $span->connectionsAsSubject()
            ->where('type_id', 'located')
            ->with('child')
            ->first();
        if ($locationConn && $locationConn->child) {
            $location = $this->makeSpanLink($locationConn->child->name, $locationConn->child);
            $parts[] = "It was taken in {$location}.";
        }

        return implode(' ', $parts);
    }

    /**
     * Check if span is a programme (thing with subtype programme).
     */
    protected function isProgramme(Span $span): bool
    {
        if ($span->type_id !== 'thing') {
            return false;
        }

        $subtype = $span->subtype ?? ($span->metadata['subtype'] ?? null);

        return $subtype === 'programme';
    }

    /**
     * Check if span is a series (thing with subtype series).
     */
    protected function isSeries(Span $span): bool
    {
        if ($span->type_id !== 'thing') {
            return false;
        }

        $subtype = $span->subtype ?? ($span->metadata['subtype'] ?? null);

        return $subtype === 'series';
    }

    /**
     * Count episodes contained by this programme or series.
     */
    protected function getProgrammeEpisodeCount(Span $span): int
    {
        if (!$this->isProgramme($span) && !$this->isSeries($span)) {
            return 0;
        }

        if ($this->precomputedForStory) {
            return $this->precomputedForStory->getParentByType('contains')
                ->filter(function ($connection) {
                    $child = $connection->child;

                    return $child
                        && $child->type_id === 'thing'
                        && ($child->metadata['subtype'] ?? $child->subtype) === 'episode';
                })
                ->count();
        }

        return $span->connectionsAsSubject()
            ->where('type_id', 'contains')
            ->whereHas('child', function ($q) {
                $q->where('type_id', 'thing')
                  ->whereRaw("metadata->>'subtype' = ?", ['episode']);
            })
            ->count();
    }

    /**
     * Check if span is an episode (thing with subtype episode).
     */
    protected function isEpisode(Span $span): bool
    {
        if ($span->type_id !== 'thing') {
            return false;
        }

        $subtype = $span->subtype ?? ($span->metadata['subtype'] ?? null);

        return $subtype === 'episode';
    }

    /**
     * Get the programme name (as a link) for an episode via contains connection.
     */
    protected function getEpisodeProgrammeName(Span $span): ?string
    {
        if (!$this->isEpisode($span)) {
            return null;
        }

        $programmeConnection = $span->connectionsAsObjectWithAccess($this->currentUser)
            ->where('type_id', 'contains')
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'thing');
            })
            ->with('parent')
            ->first();

        if ($programmeConnection && $programmeConnection->parent) {
            return $this->makeSpanLink($programmeConnection->parent->name, $programmeConnection->parent);
        }

        return null;
    }

    /**
     * Get human-readable broadcast date for an episode.
     */
    protected function getEpisodeBroadcastDate(Span $span): ?string
    {
        if (!$this->isEpisode($span)) {
            return null;
        }

        if ($span->start_year) {
            return $this->formatHumanReadableDate($span->start_year, $span->start_month, $span->start_day);
        }

        $published = $span->metadata['published'] ?? null;
        if (!$published) {
            return null;
        }

        try {
            $date = Carbon::parse($published);

            return $date->format('j F, Y');
        } catch (\Throwable $e) {
            return $published;
        }
    }

    /**
     * Get the correct article (a/an) for a span type
     */
    protected function getArticleForSpanType(string $typeId): string
    {
        return match ($typeId) {
            'organisation', 'event' => 'an',
            default => 'a',
        };
    }

    /**
     * Get the correct article (a/an) for a subtype
     */
    protected function getArticleForSubtype(string $subtype): string
    {
        // Check if the subtype begins with a vowel sound
        $firstChar = strtolower(substr($subtype, 0, 1));
        return in_array($firstChar, ['a', 'e', 'i', 'o', 'u']) ? 'an' : 'a';
    }

    /**
     * Get human-readable span type name
     */
    protected function getHumanReadableSpanType(string $typeId): string
    {
        return match ($typeId) {
            'person' => 'person',
            'place' => 'place',
            'organisation' => 'organisation',
            'event' => 'event',
            'band' => 'band',
            'thing' => 'thing',
            'role' => 'role',
            'set' => 'set',
            default => $typeId,
        };
    }

    protected function getRoles(Span $person): Collection
    {
        $connections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('has_role')
                ->filter(fn ($c) => $c->child && $c->child->type_id === 'role')
            : $person->connectionsAsSubjectWithAccess($this->currentUser)
                ->where('type_id', 'has_role')
                ->whereHas('child', function ($query) {
                    $query->where('type_id', 'role');
                })
                ->with(['child', 'connectionSpan'])
                ->get();

        $organisationIds = $connections
            ->map(fn ($connection) => $connection->child?->getMeta('organisation'))
            ->filter()
            ->unique()
            ->values();

        $organisations = $organisationIds->isEmpty()
            ? collect()
            : Span::query()->whereIn('id', $organisationIds)->get()->keyBy('id');

        return $connections->map(function ($connection) use ($organisations) {
            $roleSpan = $connection->child;
            $connectionSpan = $connection->connectionSpan;
            $organisationId = $roleSpan?->getMeta('organisation');
            $organisation = $organisationId ? $organisations->get($organisationId) : null;

            return [
                'role' => $roleSpan->name,
                'role_span' => $roleSpan,
                'organisation' => $organisation?->name,
                'organisation_span' => $organisation,
                'start_date' => $connectionSpan?->formatted_start_date,
                'end_date' => $connectionSpan?->formatted_end_date,
                'is_ongoing' => $connectionSpan?->is_ongoing ?? false,
            ];
        });
    }

    protected function getPastRoles(Span $person): Collection
    {
        return $this->getRoles($person)
            ->where('is_ongoing', false);
    }

    protected function getRoleNames(Span $person): string
    {
        $roles = $this->getPastRoles($person);
        
        if ($roles->isEmpty()) {
            return '';
        }
        
        $roleNames = $roles->map(function ($role) {
            $roleName = $this->makeSpanLink($role['role'], $role['role_span']);
            
            // Add organisation if available
            if ($role['organisation']) {
                $roleName .= ' at ' . $this->makeSpanLink($role['organisation'], $role['organisation_span']);
            }
            
            return $roleName;
        });
        
        return $this->formatList($roleNames->toArray());
    }

    protected function getCurrentRole(Span $person): ?string
    {
        $currentRole = $this->getRoles($person)
            ->where('is_ongoing', true)
            ->first();
        
        if (!$currentRole) {
            return null;
        }
        
        $roleName = $this->makeSpanLink($currentRole['role'], $currentRole['role_span']);
        
        // Add organisation if available
        if ($currentRole['organisation']) {
            $roleName .= ' at ' . $this->makeSpanLink($currentRole['organisation'], $currentRole['organisation_span']);
        }
        
        return $roleName;
    }

    /**
     * Check if a span is currently ongoing (hasn't ended yet)
     */
    protected function isCurrentlyOngoing(Span $span): bool
    {
        if (!$span->end_year) {
            return true; // No end year means it's ongoing
        }
        
        $currentYear = (int) date('Y');
        $currentMonth = (int) date('n');
        $currentDay = (int) date('j');
        
        // End year is in the past
        if ($span->end_year < $currentYear) {
            return false;
        }
        
        // End year is in the future
        if ($span->end_year > $currentYear) {
            return true;
        }
        
        // Same year - check month
        if (!$span->end_month) {
            return true; // No end month means it ends at end of year
        }
        
        if ($span->end_month > $currentMonth) {
            return true; // End month is in the future
        }
        
        if ($span->end_month < $currentMonth) {
            return false; // End month is in the past
        }
        
        // Same month - check day
        if (!$span->end_day) {
            return true; // No end day means it ends at end of month
        }
        
        return $span->end_day >= $currentDay; // End day is today or in the future
    }

    /**
     * Get collection of current role holders (internal helper)
     */
    protected function getCurrentRoleHoldersCollection(Span $role): Collection
    {
        // Only process if this is actually a role span
        if ($role->type_id !== 'role') {
            return collect([]);
        }
        
        // Find all has_role connections where this role is the child (object)
        $connections = Connection::where('type_id', 'has_role')
            ->where('child_id', $role->id)
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'person');
            })
            ->whereHas('connectionSpan', function ($query) {
                // Must have a connection span with a start_year
                $query->whereNotNull('start_year');
            })
            ->with(['parent', 'connectionSpan'])
            ->get();
        
        // Filter to only include connections that are currently ongoing
        $ongoingConnections = $connections->filter(function ($connection) {
            if (!$connection->connectionSpan) {
                return false;
            }
            
            $connectionSpan = $connection->connectionSpan;
            
            // Check if the connection has started (start_year is in the past or current)
            $currentYear = (int) date('Y');
            $currentMonth = (int) date('n');
            $currentDay = (int) date('j');
            
            if ($connectionSpan->start_year > $currentYear) {
                return false; // Hasn't started yet
            }
            
            if ($connectionSpan->start_year < $currentYear) {
                // Started in the past - check if it's still ongoing
                return $this->isCurrentlyOngoing($connectionSpan);
            }
            
            // Started this year - check if start date has passed
            if ($connectionSpan->start_month) {
                if ($connectionSpan->start_month > $currentMonth) {
                    return false; // Starts in the future
                }
                if ($connectionSpan->start_month < $currentMonth) {
                    // Started in a past month - check if it's still ongoing
                    return $this->isCurrentlyOngoing($connectionSpan);
                }
                // Same month - check day
                if ($connectionSpan->start_day) {
                    if ($connectionSpan->start_day > $currentDay) {
                        return false; // Starts in the future
                    }
                }
                // Started this month (today or earlier) - check if it's still ongoing
                return $this->isCurrentlyOngoing($connectionSpan);
            }
            
            // Started this year, no start month - it's started, check if still ongoing
            return $this->isCurrentlyOngoing($connectionSpan);
        });
        
        return $ongoingConnections->map(function ($connection) {
            if (!$connection->parent) {
                return null;
            }
            return [
                'person' => $connection->parent->name,
                'person_span' => $connection->parent,
            ];
        })->filter(function ($holder) {
            return $holder !== null && $holder['person_span'] && $holder['person_span']->isAccessibleBy($this->currentUser);
        });
    }

    /**
     * Check if this is a role span
     */
    protected function isRole(Span $span): bool
    {
        return $span->type_id === 'role';
    }

    /**
     * Get total count of all people who have held this role (past and present)
     */
    protected function getTotalRoleHoldersCount(Span $role): int
    {
        if ($role->type_id !== 'role') {
            return 0;
        }
        
        // Find all has_role connections where this role is the child (object)
        $connections = Connection::where('type_id', 'has_role')
            ->where('child_id', $role->id)
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'person');
            })
            ->whereHas('connectionSpan', function ($query) {
                // Must have a connection span with a start_year
                $query->whereNotNull('start_year');
            })
            ->with(['parent', 'connectionSpan'])
            ->get();
        
        // Get unique people (a person can hold the role multiple times)
        $uniquePeople = $connections->map(function ($connection) {
            return $connection->parent_id;
        })->unique()->filter(function ($personId) use ($connections) {
            // Check if the person is accessible
            $connection = $connections->firstWhere('parent_id', $personId);
            if (!$connection || !$connection->parent) {
                return false;
            }
            return $connection->parent->isAccessibleBy($this->currentUser);
        });
        
        return $uniquePeople->count();
    }

    /**
     * Check if this role has any total holders (past or present)
     */
    protected function hasTotalRoleHolders(Span $role): bool
    {
        return $this->getTotalRoleHoldersCount($role) > 0;
    }

    /**
     * Check if this role has any current holders
     */
    protected function hasCurrentRoleHolders(Span $role): bool
    {
        return $this->getCurrentRoleHoldersCollection($role)->isNotEmpty();
    }

    /**
     * Get formatted list of current role holders (for template)
     */
    protected function getCurrentRoleHolders(Span $role): string
    {
        // Only process if this is actually a role span
        if ($role->type_id !== 'role') {
            return '';
        }
        
        $holders = $this->getCurrentRoleHoldersCollection($role);
        
        if ($holders->isEmpty()) {
            return '';
        }
        
        $holderNames = $holders->map(function ($holder) {
            if (!isset($holder['person']) || !isset($holder['person_span'])) {
                return null;
            }
            return $this->makeSpanLink($holder['person'], $holder['person_span']);
        })->filter(function ($link) {
            return $link !== null;
        })->values(); // Re-index the collection to ensure sequential keys
        
        if ($holderNames->isEmpty()) {
            return '';
        }
        
        return $this->formatList($holderNames->toArray());
    }

    /**
     * Get the first current role holder (for template)
     */
    protected function getFirstCurrentRoleHolder(Span $role): ?string
    {
        // Only process if this is actually a role span
        if ($role->type_id !== 'role') {
            return null;
        }
        
        $holder = $this->getCurrentRoleHoldersCollection($role)->first();
        
        if (!$holder || !isset($holder['person']) || !isset($holder['person_span'])) {
            return null;
        }
        
        return $this->makeSpanLink($holder['person'], $holder['person_span']);
    }

    /**
     * Get the current age of a person (complete years, rounded down)
     */
    protected function getAge(Span $span): ?string
    {
        if (!$span->start_year) {
            return null;
        }

        // Missing parts expand to the start of the known period, never to day 31.
        $birthDate = $span->getExpandedStartDate();
        if (!$birthDate) {
            return null;
        }

        // Use the end of the known death period for deceased people.
        if ($span->end_year !== null && !$span->is_ongoing) {
            $endDate = $span->getExpandedEndDate();
            if (!$endDate) {
                return null;
            }
        } else {
            $endDate = \Carbon\Carbon::today();
        }
        
        // Use diff() to get complete years (always rounded down), not simple subtraction
        $diff = $birthDate->diff($endDate);
        $age = $diff->y; // Complete years (always rounded down)

        if ($age === 0) {
            return 'less than a year';
        } elseif ($age === 1) {
            return '1';
        } else {
            return (string) $age;
        }
    }

    /**
     * Get human-readable release date for albums/things
     */
    protected function getHumanReadableReleaseDate(Span $span): string
    {
        return $this->formatHumanReadableDate($span->start_year, $span->start_month, $span->start_day);
    }

    /**
     * Get creator for albums/things
     */
    protected function getCreator(Span $span): ?string
    {
        $creatorConnection = $this->precomputedForStory
            ? $this->precomputedForStory->getChildByType('created')
                ->first(fn ($connection) => $connection->parent
                    && in_array($connection->parent->type_id, ['person', 'band'], true))
            : $span->connectionsAsObjectWithAccess($this->currentUser)
                ->where('type_id', 'created')
                ->whereHas('parent', function ($query) {
                    $query->whereIn('type_id', ['person', 'band']);
                })
                ->with(['parent'])
                ->first();

        if ($creatorConnection && $creatorConnection->parent) {
            return $this->makeSpanLink($creatorConnection->parent->name, $creatorConnection->parent);
        }

        return null;
    }

    /**
     * Get tracks for albums/things
     */
    protected function getTracks(Span $span): Collection
    {
        $cacheKey = $span->id;
        if (isset($this->tracksCache[$cacheKey])) {
            return $this->tracksCache[$cacheKey];
        }

        $connections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('contains')
                ->filter(fn ($connection) => $connection->child && $connection->child->type_id === 'thing')
            : $span->connectionsAsSubjectWithAccess($this->currentUser)
                ->where('type_id', 'contains')
                ->whereHas('child', function ($query) {
                    $query->where('type_id', 'thing');
                })
                ->with(['child'])
                ->get();

        $tracks = $connections->map(function ($connection) {
            return [
                'track' => $connection->child->name,
                'track_span' => $connection->child,
            ];
        });

        $this->tracksCache[$cacheKey] = $tracks;

        return $tracks;
    }

    /**
     * Get album for tracks
     */
    protected function getAlbum(Span $span): ?string
    {
        $albumConnection = $span->connectionsAsObjectWithAccess($this->currentUser)
            ->where('type_id', 'contains')
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'thing');
            })
            ->with(['parent'])
            ->first();

        if ($albumConnection && $albumConnection->parent) {
            return $this->makeSpanLink($albumConnection->parent->name, $albumConnection->parent);
        }

        return null;
    }

    /**
     * Get artists for tracks
     */
    protected function getArtists(Span $span): Collection
    {
        $artists = collect();
        
        // First, try to get artists directly from the track
        $directArtists = $span->connectionsAsObjectWithAccess($this->currentUser)
            ->where('type_id', 'created')
            ->whereHas('parent', function ($query) {
                $query->whereIn('type_id', ['person', 'band']);
            })
            ->with(['parent'])
            ->get()
            ->map(function ($connection) {
                return [
                    'artist' => $connection->parent->name,
                    'artist_span' => $connection->parent,
                ];
            });
        
        $artists = $artists->merge($directArtists);
        
        // If no direct artists found, try to get artists from the album
        if ($artists->isEmpty()) {
            $albumConnection = $span->connectionsAsObjectWithAccess($this->currentUser)
                ->where('type_id', 'contains')
                ->whereHas('parent', function ($query) {
                    $query->where('type_id', 'thing');
                })
                ->with(['parent'])
                ->first();
            
            if ($albumConnection && $albumConnection->parent) {
                $albumArtists = $albumConnection->parent->connectionsAsObjectWithAccess($this->currentUser)
                    ->where('type_id', 'created')
                    ->whereHas('parent', function ($query) {
                        $query->whereIn('type_id', ['person', 'band']);
                    })
                    ->with(['parent'])
                    ->get()
                    ->map(function ($connection) {
                        return [
                            'artist' => $connection->parent->name,
                            'artist_span' => $connection->parent,
                        ];
                    });
                
                $artists = $artists->merge($albumArtists);
            }
        }
        
        return $artists;
    }

    /**
     * Get artist names for tracks
     */
    protected function getArtistNames(Span $span): string
    {
        $artists = $this->getArtists($span);
        
        if ($artists->isEmpty()) {
            return '';
        }

        $artistNames = $artists->map(function ($artist) {
            return $this->makeSpanLink($artist['artist'], $artist['artist_span']);
        });

        return $this->formatList($artistNames->toArray());
    }

    /**
     * Get first artist name for tracks
     */
    protected function getFirstArtistName(Span $span): ?string
    {
        $firstArtist = $this->getArtists($span)->first();
        
        if ($firstArtist) {
            return $this->makeSpanLink($firstArtist['artist'], $firstArtist['artist_span']);
        }

        return null;
    }

    /**
     * Get duration for tracks
     */
    protected function getDuration(Span $span): ?string
    {
        $duration = $span->getMeta('duration');
        
        if (!$duration) {
            return null;
        }

        // Format duration (assuming it's stored in seconds or as a formatted string)
        if (is_numeric($duration)) {
            $minutes = floor($duration / 60);
            $seconds = $duration % 60;
            return "{$minutes}:{$seconds}";
        }

        return $duration;
    }

    /**
     * Get the artist for a track (fallback to album's artist)
     */
    protected function getTrackArtist(Span $span): ?string
    {
        // Try direct artist (person or band via 'created')
        $directArtist = $span->connectionsAsObjectWithAccess($this->currentUser)
            ->where('type_id', 'created')
            ->whereHas('parent', function ($query) {
                $query->whereIn('type_id', ['person', 'band']);
            })
            ->with(['parent'])
            ->first();
        if ($directArtist && $directArtist->parent) {
            return $this->makeSpanLink($directArtist->parent->name, $directArtist->parent);
        }
        // Fallback: get album, then its artist
        $albumConnection = $span->connectionsAsObjectWithAccess($this->currentUser)
            ->where('type_id', 'contains')
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'thing');
            })
            ->with(['parent'])
            ->first();
        if ($albumConnection && $albumConnection->parent) {
            $album = $albumConnection->parent;
            $albumArtist = $album->connectionsAsObjectWithAccess($this->currentUser)
                ->where('type_id', 'created')
                ->whereHas('parent', function ($query) {
                    $query->whereIn('type_id', ['person', 'band']);
                })
                ->with(['parent'])
                ->first();
            if ($albumArtist && $albumArtist->parent) {
                return $this->makeSpanLink($albumArtist->parent->name, $albumArtist->parent);
            }
        }
        return null;
    }

    /**
     * Get the release date for a track (fallback to album's release date)
     */
    protected function getTrackReleaseDate(Span $span): ?string
    {
        // Try track's own date
        $date = $this->getHumanReadableReleaseDate($span);
        if ($date) {
            return $date;
        }
        // Fallback: get album, then its date
        $albumConnection = $span->connectionsAsObjectWithAccess($this->currentUser)
            ->where('type_id', 'contains')
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'thing');
            })
            ->with(['parent'])
            ->first();
        if ($albumConnection && $albumConnection->parent) {
            return $this->getHumanReadableReleaseDate($albumConnection->parent);
        }
        return null;
    }

    /**
     * Get the album for a track
     */
    protected function getTrackAlbum(Span $span): ?string
    {
        $albumConnection = $span->connectionsAsObjectWithAccess($this->currentUser)
            ->where('type_id', 'contains')
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'thing');
            })
            ->with(['parent'])
            ->first();
        if ($albumConnection && $albumConnection->parent) {
            return $this->makeSpanLink($albumConnection->parent->name, $albumConnection->parent);
        }
        return null;
    }

    // --- Conditions for track story sentences ---
    protected function hasTrackArtist(Span $span): bool
    {
        return $this->getTrackArtist($span) !== null;
    }
    protected function hasTrackReleaseDate(Span $span): bool
    {
        return $this->getTrackReleaseDate($span) !== null;
    }
    protected function hasTrackAlbum(Span $span): bool
    {
        return $this->getTrackAlbum($span) !== null;
    }

    // Photo-specific methods
    protected function getFeaturedSpanName(Span $photo): ?string
    {
        // Look for "features" connections to find what this photo is of
        $featuresConnections = $photo->connectionsAsSubject()
            ->where('type_id', 'features')
            ->whereHas('child')
            ->with(['child'])
            ->get();
        
        if ($featuresConnections->isEmpty()) {
            return null;
        }
        
        $featuredSpans = Span::sortByAgeOldestFirst(
            $featuresConnections->pluck('child')->filter()
        )->map(function (Span $span) {
            return $this->makeSpanLink($span->name, $span);
        });
        
        // Join multiple spans with commas and "and" for the last one
        if ($featuredSpans->count() === 1) {
            return $featuredSpans->first();
        } elseif ($featuredSpans->count() === 2) {
            return $featuredSpans->join(' and ');
        } else {
            $lastSpan = $featuredSpans->pop();
            return $featuredSpans->join(', ') . ' and ' . $lastSpan;
        }
    }

    protected function getPhotoDate(Span $photo): ?string
    {
        // Use the photo's start date if available
        if ($photo->start_year) {
            return $this->formatHumanReadableDate($photo->start_year, $photo->start_month, $photo->start_day);
        }
        
        // Fallback to metadata date_taken if available
        if (isset($photo->metadata['date_taken'])) {
            return $photo->metadata['date_taken'];
        }
        
        return null;
    }

    protected function getPhotoDatePreposition(Span $photo): string
    {
        return $this->getGenericDatePreposition($photo->start_year, $photo->start_month, $photo->start_day);
    }

    protected function formatPhotoDateForUrl(Span $photo): string
    {
        // Format the photo date for use in URL (YYYY-MM-DD format)
        if ($photo->start_year && $photo->start_month && $photo->start_day) {
            return sprintf('%04d-%02d-%02d', $photo->start_year, $photo->start_month, $photo->start_day);
        } elseif ($photo->start_year && $photo->start_month) {
            return sprintf('%04d-%02d-01', $photo->start_year, $photo->start_month);
        } elseif ($photo->start_year) {
            return sprintf('%04d-01-01', $photo->start_year);
        }
        
        return '';
    }

    protected function createDateFromSpan(Span $span): ?\DateTime
    {
        // Create a DateTime object from span date information
        if ($span->start_year && $span->start_month && $span->start_day) {
            return new \DateTime(sprintf('%04d-%02d-%02d', $span->start_year, $span->start_month, $span->start_day));
        } elseif ($span->start_year && $span->start_month) {
            return new \DateTime(sprintf('%04d-%02d-%02d', $span->start_year, $span->start_month, 1));
        } elseif ($span->start_year) {
            return new \DateTime(sprintf('%04d-%02d-%02d', $span->start_year, 1, 1));
        }
        
        return null;
    }

    protected function getFeaturedSpanAgeAtPhotoDate(Span $photo): ?string
    {
        // Get all featured people
        $featuresConnections = $photo->connectionsAsSubject()
            ->where('type_id', 'features')
            ->whereHas('child', function ($query) {
                $query->where('type_id', 'person');
            })
            ->with(['child'])
            ->get();
        
        if ($featuresConnections->isEmpty()) {
            return null;
        }
        
        $ageDescriptions = [];
        
        foreach ($featuresConnections as $connection) {
            $person = $connection->child;
            
            // Calculate age at photo date using proper date arithmetic
            if ($person->start_year && $photo->start_year) {
                // Create proper dates for calculation
                $photoDate = $this->createDateFromSpan($photo);
                $birthDate = $this->createDateFromSpan($person);
                
                if ($photoDate && $birthDate) {
                    $ageInterval = $birthDate->diff($photoDate);
                    $age = $ageInterval->y; // Years only, which automatically rounds down
                    
                    // Only include age if it's reasonable (between 0 and 150)
                    if ($age >= 0 && $age <= 150) {
                        // Create a link to the person's span at the photo date for the entire age sentence
                        $photoDateUrl = $this->formatPhotoDateForUrl($photo);
                        $ageText = $person->name . ' was ' . $age . ' years old';
                        $ageLink = $this->makeSpanLink($ageText, $person, $photoDateUrl);
                        $ageDescriptions[] = $ageLink;
                    }
                }
            }
        }
        
        if (empty($ageDescriptions)) {
            return null;
        }
        
        // Join multiple age descriptions with commas and "and" for the last one
        if (count($ageDescriptions) === 1) {
            return $ageDescriptions[0];
        } elseif (count($ageDescriptions) === 2) {
            return implode(' and ', $ageDescriptions);
        } else {
            $lastAge = array_pop($ageDescriptions);
            return implode(', ', $ageDescriptions) . ' and ' . $lastAge;
        }
    }

    protected function getPhotoPeopleAtPhotoDate(Span $photo): ?string
    {
        $people = $photo->connectionsAsSubject()
            ->where('type_id', 'features')
            ->whereHas('child', function ($query) {
                $query->where('type_id', 'person');
            })
            ->with(['child'])
            ->get()
            ->pluck('child')
            ->filter()
            ->unique('id')
            ->values();

        $people = Span::sortByAgeOldestFirst($people);

        if ($people->isEmpty()) {
            return null;
        }

        $items = $people->map(fn (Span $person) => '<li>'.$this->photoPersonBullet($photo, $person).'</li>');

        return '<ul class="mb-0 ps-3">'.$items->implode('').'</ul>';
    }

    protected function photoPersonBullet(Span $photo, Span $person): string
    {
        $parts = [];
        $name = $this->makeSpanLink($person->name, $person);
        $age = $this->photoPersonAge($photo, $person);

        if ($age !== null) {
            $photoDateUrl = $this->formatPhotoDateForUrl($photo);
            $ageText = $person->name.' was '.$age.' years old';
            $parts[] = $this->makeSpanLink($ageText, $person, $photoDateUrl).'.';
        } else {
            $parts[] = $name.'.';
        }

        $pronoun = ucfirst($this->getPronoun($person, 'subject'));
        foreach ($this->photoPersonActivities($photo, $person) as $activity) {
            $parts[] = $pronoun.' '.$activity.'.';
        }

        return implode(' ', $parts);
    }

    protected function photoPersonAge(Span $photo, Span $person): ?int
    {
        if (! $person->start_year || ! $photo->start_year) {
            return null;
        }

        $photoDate = $this->createDateFromSpan($photo);
        $birthDate = $this->createDateFromSpan($person);
        if (! $photoDate || ! $birthDate) {
            return null;
        }

        $age = $birthDate->diff($photoDate)->y;

        return ($age >= 0 && $age <= 150) ? $age : null;
    }

    /**
     * @return list<string>
     */
    protected function photoPersonActivities(Span $photo, Span $person): array
    {
        $from = $this->photoBoundDate($photo->start_min);
        $to = $this->photoBoundDate($photo->start_max);
        if ((! $from || ! $to) && $photo->exists) {
            $photo->refresh();
            $from = $this->photoBoundDate($photo->start_min);
            $to = $this->photoBoundDate($photo->start_max);
        }
        if (! $from || ! $to) {
            return [];
        }

        $activities = [];
        $connections = $person->connectionsAsSubjectWithAccess($this->currentUser)
            ->whereIn('type_id', ['has_role', 'employment', 'education', 'membership', 'residence'])
            ->with(['child', 'connectionSpan'])
            ->get();

        foreach ($connections as $connection) {
            $activity = $this->photoActivityPhrase($connection, $from, $to);
            if ($activity) {
                $activities[] = $activity;
            }
        }

        $relationships = Connection::query()
            ->where('type_id', 'relationship')
            ->where(function ($query) use ($person) {
                $query->where('parent_id', $person->id)->orWhere('child_id', $person->id);
            })
            ->with(['parent', 'child', 'connectionSpan'])
            ->get();

        foreach ($relationships as $connection) {
            $other = $connection->parent_id === $person->id ? $connection->child : $connection->parent;
            if (! $other || ! $other->isAccessibleBy($this->currentUser)) {
                continue;
            }
            if ($connection->connectionSpan && ! $connection->connectionSpan->isAccessibleBy($this->currentUser)) {
                continue;
            }

            $overlap = $this->photoConnectionOverlap($connection->connectionSpan, $from, $to);
            if (! $overlap) {
                continue;
            }

            $phrase = 'was in a relationship with '.$this->makeSpanLink($other->name, $other);
            $activities[] = $overlap === 'possibly' ? 'possibly '.$phrase : $phrase;
        }

        return $activities;
    }

    protected function photoActivityPhrase(Connection $connection, Carbon $from, Carbon $to): ?string
    {
        if (! $connection->child || ! $connection->connectionSpan) {
            return null;
        }

        $overlap = $this->photoConnectionOverlap($connection->connectionSpan, $from, $to);
        if (! $overlap) {
            return null;
        }

        $named = $this->makeSpanLink($connection->child->name, $connection->child);
        $phrase = match ($connection->type_id) {
            'has_role' => $this->photoRolePhrase($connection, $named),
            'employment' => 'worked at '.$named,
            'education' => 'studied at '.$named,
            'membership' => 'was a member of '.$named,
            'residence' => 'lived in '.$named,
            default => null,
        };

        if (! $phrase) {
            return null;
        }

        return $overlap === 'possibly' ? 'possibly '.$phrase : $phrase;
    }

    protected function photoRolePhrase(Connection $connection, string $namedRole): string
    {
        $atOrg = Connection::query()
            ->where('type_id', 'at_organisation')
            ->where('parent_id', $connection->connectionSpan->id)
            ->with('child')
            ->first();

        if ($atOrg?->child && $atOrg->child->isAccessibleBy($this->currentUser)) {
            return 'was '.$namedRole.' at '.$this->makeSpanLink($atOrg->child->name, $atOrg->child);
        }

        return 'was '.$namedRole;
    }

    protected function photoConnectionOverlap(?Span $connectionSpan, Carbon $from, Carbon $to): ?string
    {
        if (! $connectionSpan) {
            return null;
        }

        $startMin = $this->photoBoundDate($connectionSpan->start_min);
        $startMax = $this->photoBoundDate($connectionSpan->start_max);
        $endMin = $this->photoBoundDate($connectionSpan->end_min, true);
        $endMax = $this->photoBoundDate($connectionSpan->end_max, true) ?? Carbon::parse('9999-12-31');

        if (! $startMin || $startMin->gt($to) || $endMax->lt($from)) {
            return null;
        }

        $definitely = $startMax
            && $startMax->lte($from)
            && ($endMin === null || $endMin->gte($to));

        return $definitely ? 'definitely' : 'possibly';
    }

    protected function photoBoundDate(mixed $value, bool $allowInfinity = false): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;
        if ($value === 'infinity' || $value === '-infinity') {
            return null;
        }

        return Carbon::parse($value)->startOfDay();
    }

    // Photo condition methods
    protected function hasFeaturedSpan(Span $photo): bool
    {
        return $this->getFeaturedSpanName($photo) !== null;
    }

    protected function hasPhotoDate(Span $photo): bool
    {
        return $this->getPhotoDate($photo) !== null;
    }

    protected function hasFeaturedSpanAgeAtPhotoDate(Span $photo): bool
    {
        return $this->getFeaturedSpanAgeAtPhotoDate($photo) !== null;
    }

    /**
     * Get the pronoun for the featured person in a photo
     * Returns lowercase pronoun (he/she/they) - capitalization is handled by sentence generator
     */
    protected function getFeaturedPersonPronoun(Span $photo): ?string
    {
        // Get the first featured person
        $featuredPerson = $this->getFirstFeaturedPerson($photo);
        
        if (!$featuredPerson) {
            return null;
        }
        
        // Return lowercase pronoun - capitalization is handled automatically for sentence starts
        return $this->getPronoun($featuredPerson, 'subject');
    }

    /**
     * Helper method to get the first featured person from a photo
     */
    protected function getFirstFeaturedPerson(Span $photo): ?Span
    {
        $featuresConnection = $photo->connectionsAsSubject()
            ->where('type_id', 'features')
            ->whereHas('child', function ($query) {
                $query->where('type_id', 'person');
            })
            ->with(['child'])
            ->first();
        
        return $featuresConnection?->child;
    }

    /**
     * Get role held at photo date
     */
    protected function getRoleAtPhotoDate(Span $photo): ?string
    {
        $featuredPerson = $this->getFirstFeaturedPerson($photo);
        
        if (!$featuredPerson || !$photo->start_year) {
            return null;
        }
        
        // Create context date from photo date
        $photoDate = $this->createDateFromSpan($photo);
        if (!$photoDate) {
            return null;
        }
        
        // Look for has_role connections active at the photo date
        $roleConnection = $featuredPerson->connectionsAsSubject()
            ->where('connections.type_id', 'has_role')
            ->whereHas('connectionSpan', function ($query) use ($photoDate) {
                $query->where(function ($q) use ($photoDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($photoDate) {
                          $q2->where('start_year', '<=', $photoDate->format('Y'))
                             ->where(function ($q3) use ($photoDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $photoDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $roleSpan = $roleConnection?->child;
        return $roleSpan ? $this->makeSpanLink($roleSpan->name, $roleSpan) : null;
    }

    /**
     * Get organisation where role was held at photo date
     */
    protected function getRoleOrganisationAtPhotoDate(Span $photo): ?string
    {
        $featuredPerson = $this->getFirstFeaturedPerson($photo);
        
        if (!$featuredPerson || !$photo->start_year) {
            return null;
        }
        
        // Create context date from photo date
        $photoDate = $this->createDateFromSpan($photo);
        if (!$photoDate) {
            return null;
        }
        
        // Look for has_role connections active at the photo date
        $roleConnection = $featuredPerson->connectionsAsSubject()
            ->where('connections.type_id', 'has_role')
            ->whereHas('connectionSpan', function ($query) use ($photoDate) {
                $query->where(function ($q) use ($photoDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($photoDate) {
                          $q2->where('start_year', '<=', $photoDate->format('Y'))
                             ->where(function ($q3) use ($photoDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $photoDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        if (!$roleConnection || !$roleConnection->connectionSpan) {
            return null;
        }
        
        // Look for at_organisation connection from the connection span
        $atOrgConnection = Connection::where('type_id', 'at_organisation')
            ->where('parent_id', $roleConnection->connectionSpan->id)
            ->whereHas('child')
            ->with(['child'])
            ->first();
        
        $organisationSpan = $atOrgConnection?->child;
        return $organisationSpan ? $this->makeSpanLink($organisationSpan->name, $organisationSpan) : null;
    }

    /**
     * Get membership (band, organisation) active at photo date
     */
    protected function getMembershipAtPhotoDate(Span $photo): ?string
    {
        $featuredPerson = $this->getFirstFeaturedPerson($photo);
        
        if (!$featuredPerson || !$photo->start_year) {
            return null;
        }
        
        // Create context date from photo date
        $photoDate = $this->createDateFromSpan($photo);
        if (!$photoDate) {
            return null;
        }
        
        // Look for membership connections active at the photo date
        $membershipConnection = $featuredPerson->connectionsAsSubject()
            ->where('connections.type_id', 'membership')
            ->whereHas('connectionSpan', function ($query) use ($photoDate) {
                $query->where(function ($q) use ($photoDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($photoDate) {
                          $q2->where('start_year', '<=', $photoDate->format('Y'))
                             ->where(function ($q3) use ($photoDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $photoDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $organisationSpan = $membershipConnection?->child;
        return $organisationSpan ? $this->makeSpanLink($organisationSpan->name, $organisationSpan) : null;
    }

    /**
     * Get residence active at photo date
     */
    protected function getResidenceAtPhotoDate(Span $photo): ?string
    {
        $featuredPerson = $this->getFirstFeaturedPerson($photo);
        
        if (!$featuredPerson || !$photo->start_year) {
            return null;
        }
        
        // Create context date from photo date
        $photoDate = $this->createDateFromSpan($photo);
        if (!$photoDate) {
            return null;
        }
        
        // Get the most recent residence that was active at this date
        $residenceConnection = $featuredPerson->connectionsAsSubject()
            ->where('connections.type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($photoDate) {
                $query->where(function ($q) use ($photoDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($photoDate) {
                          $q2->where('start_year', '<=', $photoDate->format('Y'))
                             ->where(function ($q3) use ($photoDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $photoDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $residenceSpan = $residenceConnection?->child;
        return $residenceSpan ? $this->makeSpanLink($residenceSpan->name, $residenceSpan) : null;
    }

    /**
     * Get education active at photo date
     */
    protected function getEducationAtPhotoDate(Span $photo): ?string
    {
        $featuredPerson = $this->getFirstFeaturedPerson($photo);
        
        if (!$featuredPerson || !$photo->start_year) {
            return null;
        }
        
        // Create context date from photo date
        $photoDate = $this->createDateFromSpan($photo);
        if (!$photoDate) {
            return null;
        }
        
        // Get the most recent education connection that was active at this date
        $educationConnection = $featuredPerson->connectionsAsSubject()
            ->where('connections.type_id', 'education')
            ->whereHas('connectionSpan', function ($query) use ($photoDate) {
                $query->where(function ($q) use ($photoDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($photoDate) {
                          $q2->where('start_year', '<=', $photoDate->format('Y'))
                             ->where(function ($q3) use ($photoDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $photoDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $institutionSpan = $educationConnection?->child;
        return $institutionSpan ? $this->makeSpanLink($institutionSpan->name, $institutionSpan) : null;
    }

    /**
     * Get employment role active at photo date
     */
    protected function getEmploymentRoleAtPhotoDate(Span $photo): ?string
    {
        $featuredPerson = $this->getFirstFeaturedPerson($photo);
        
        if (!$featuredPerson || !$photo->start_year) {
            return null;
        }
        
        // Create context date from photo date
        $photoDate = $this->createDateFromSpan($photo);
        if (!$photoDate) {
            return null;
        }
        
        // Get the most recent employment connection that was active at this date
        $employmentConnection = $featuredPerson->connectionsAsSubject()
            ->where('connections.type_id', 'employment')
            ->whereHas('connectionSpan', function ($query) use ($photoDate) {
                $query->where(function ($q) use ($photoDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($photoDate) {
                          $q2->where('start_year', '<=', $photoDate->format('Y'))
                             ->where(function ($q3) use ($photoDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $photoDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        if (!$employmentConnection || !$employmentConnection->connectionSpan) {
            return null;
        }
        
        // Get role from connection span metadata
        $role = $employmentConnection->connectionSpan->getMeta('role');
        return $role;
    }

    /**
     * Get employment organisation active at photo date
     */
    protected function getEmploymentOrganisationAtPhotoDate(Span $photo): ?string
    {
        $featuredPerson = $this->getFirstFeaturedPerson($photo);
        
        if (!$featuredPerson || !$photo->start_year) {
            return null;
        }
        
        // Create context date from photo date
        $photoDate = $this->createDateFromSpan($photo);
        if (!$photoDate) {
            return null;
        }
        
        // Get the most recent employment connection that was active at this date
        $employmentConnection = $featuredPerson->connectionsAsSubject()
            ->where('connections.type_id', 'employment')
            ->whereHas('connectionSpan', function ($query) use ($photoDate) {
                $query->where(function ($q) use ($photoDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($photoDate) {
                          $q2->where('start_year', '<=', $photoDate->format('Y'))
                             ->where(function ($q3) use ($photoDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $photoDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $organisationSpan = $employmentConnection?->child;
        return $organisationSpan ? $this->makeSpanLink($organisationSpan->name, $organisationSpan) : null;
    }

    // Photo context condition methods
    protected function hasRoleAtPhotoDate(Span $photo): bool
    {
        return $this->getRoleAtPhotoDate($photo) !== null;
    }

    protected function hasMembershipAtPhotoDate(Span $photo): bool
    {
        return $this->getMembershipAtPhotoDate($photo) !== null;
    }

    protected function hasResidenceAtPhotoDate(Span $photo): bool
    {
        return $this->getResidenceAtPhotoDate($photo) !== null;
    }

    protected function hasEducationAtPhotoDate(Span $photo): bool
    {
        return $this->getEducationAtPhotoDate($photo) !== null;
    }

    protected function hasEmploymentAtPhotoDate(Span $photo): bool
    {
        return $this->getEmploymentRoleAtPhotoDate($photo) !== null;
    }

    // Plaque-specific methods
    protected function getPlaqueFeatures(Span $plaque): ?string
    {
        $featuresConnections = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('features')
                ->filter(fn ($connection) => $connection->child)
            : $plaque->connectionsAsSubject()
                ->where('type_id', 'features')
                ->whereHas('child')
                ->with(['child'])
                ->get();

        if ($featuresConnections->isEmpty()) {
            return null;
        }

        $featuredSpans = $featuresConnections->map(function ($connection) {
            return $this->makeSpanLink($connection->child->name, $connection->child);
        });

        if ($featuredSpans->count() === 1) {
            return $featuredSpans->first();
        }
        if ($featuredSpans->count() === 2) {
            return $featuredSpans->join(' and ');
        }

        $lastSpan = $featuredSpans->pop();

        return $featuredSpans->join(', ').' and '.$lastSpan;
    }

    protected function getPlaqueLocation(Span $plaque): ?string
    {
        $locationConnection = $this->precomputedForStory
            ? $this->precomputedForStory->getParentByType('located')->first(fn ($connection) => $connection->child)
            : \App\Models\Connection::where('type_id', 'located')
                ->where('parent_id', $plaque->id)
                ->whereHas('child')
                ->with(['child'])
                ->first();

        if (! $locationConnection || ! $locationConnection->child) {
            return null;
        }

        return $this->makeSpanLink($locationConnection->child->name, $locationConnection->child);
    }

    // Plaque condition methods
    protected function hasPlaqueFeatures(Span $plaque): bool
    {
        return $this->getPlaqueFeatures($plaque) !== null;
    }

    protected function hasPlaqueLocation(Span $plaque): bool
    {
        return $this->getPlaqueLocation($plaque) !== null;
    }

    // At-date specific methods
    protected function getAtDateDisplay(Span $span): string
    {
        if (!$this->contextDate) {
            return '';
        }
        
        // Parse the context date and format it nicely
        $dateParts = explode('-', $this->contextDate);
        if (count($dateParts) === 3) {
            $year = (int) $dateParts[0];
            $month = (int) $dateParts[1];
            $day = (int) $dateParts[2];
            
            $date = new \DateTime("{$year}-{$month}-{$day}");
            return $date->format('j F Y'); // e.g., "25 June 2006"
        }
        
        return $this->contextDate;
    }

    protected function getAgeAtDate(Span $span): ?int
    {
        if (!$this->contextDate || !$span->start_year) {
            return null;
        }
        
        // Create proper dates for calculation
        $contextDate = $this->createDateFromContextDate();
        $birthDate = $this->createDateFromSpan($span);
        
        if ($contextDate && $birthDate) {
            // Check if person wasn't born yet
            if ($contextDate < $birthDate) {
                return null;
            }
            
            $ageInterval = $birthDate->diff($contextDate);
            $age = $ageInterval->y; // Years only, which automatically rounds down
            
            // Only return age if it's reasonable (between 0 and 150)
            if ($age >= 0 && $age <= 150) {
                return $age;
            }
        }
        
        return null;
    }

    protected function getYearsDeadAtDate(Span $span): ?string
    {
        if (!$this->contextDate || $span->type_id !== 'person' || !$span->end_year) {
            return null;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return null;
        }
        
        // End of the known period: a month-only death counts from the last day of that month.
        $endDate = $span->getExpandedEndDate();

        if (!$endDate || $contextDate <= $endDate) {
            return null;
        }
        
        // Calculate years between death and context date
        $yearsInterval = $endDate->diff($contextDate);
        $years = $yearsInterval->y;
        
        // Format the output with proper grammar
        if ($years === 0) {
            return 'less than a year';
        } elseif ($years === 1) {
            return '1 year';
        } else {
            return $years . ' years';
        }
    }

    protected function getYearsUntilBirthAtDate(Span $span): ?string
    {
        if (!$this->contextDate || $span->type_id !== 'person' || !$span->start_year) {
            return null;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return null;
        }
        
        $birthDate = $this->createDateFromSpan($span);
        if (!$birthDate || $contextDate >= $birthDate) {
            return null;
        }
        
        // Calculate years between context date and birth
        $yearsInterval = $contextDate->diff($birthDate);
        $years = $yearsInterval->y;
        
        // Format the output with proper grammar
        if ($years === 0) {
            return 'less than a year';
        } elseif ($years === 1) {
            return '1 year';
        } else {
            return $years . ' years';
        }
    }

    protected function getCurrentActivitiesAtDate(Span $span): ?string
    {
        if (!$this->contextDate) {
            return null;
        }
        
        // Get ongoing connections at this date
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return null;
        }
        
        $activities = [];
        
        // Check employment connections
        $employmentConnections = $span->connectionsAsSubject()
            ->where('type_id', 'employment')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->get();
        
        foreach ($employmentConnections as $connection) {
            $activities[] = 'working at ' . $connection->child->name;
        }
        
        // Check education connections
        $educationConnections = $span->connectionsAsSubject()
            ->where('type_id', 'education')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->get();
        
        foreach ($educationConnections as $connection) {
            $activities[] = 'studying at ' . $connection->child->name;
        }
        
        if (empty($activities)) {
            return null;
        }
        
        // Format the activities list
        if (count($activities) === 1) {
            return $activities[0];
        } elseif (count($activities) === 2) {
            return implode(' and ', $activities);
        } else {
            $lastActivity = array_pop($activities);
            return implode(', ', $activities) . ' and ' . $lastActivity;
        }
    }

    protected function getResidenceAtDate(Span $span): ?string
    {
        if (!$this->contextDate) {
            return null;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return null;
        }
        
        // Get the most recent residence that was active at this date
        $residenceConnection = $span->connectionsAsSubject()
            ->where('connections.type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $residenceSpan = $residenceConnection?->child;
        return $residenceSpan ? $this->makeSpanLink($residenceSpan->name, $residenceSpan) : null;
    }

    protected function getEmploymentRoleAtDate(Span $span): ?string
    {
        if (!$this->contextDate) {
            return null;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return null;
        }
        
        // Get the most recent role that was active at this date
        $roleConnection = $span->connectionsAsSubject()
            ->where('connections.type_id', 'has_role')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $roleSpan = $roleConnection?->child;
        return $roleSpan ? $this->makeSpanLink($roleSpan->name, $roleSpan) : null;
    }

    protected function getEmploymentOrganisationAtDate(Span $span): ?string
    {
        if (!$this->contextDate) {
            return null;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return null;
        }
        
        // Get the most recent role that was active at this date
        $roleConnection = $span->connectionsAsSubject()
            ->where('connections.type_id', 'has_role')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        if (!$roleConnection) {
            return null;
        }
        
        // Look for at_organisation connections on the connection span itself
        $organisationConnection = $roleConnection->connectionSpan->connectionsAsSubject()
            ->where('connections.type_id', 'at_organisation')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $organisationSpan = $organisationConnection?->child;
        return $organisationSpan ? $this->makeSpanLink($organisationSpan->name, $organisationSpan) : null;
    }

    protected function getRelationshipAtDate(Span $span): ?string
    {
        if (!$this->contextDate) {
            return null;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return null;
        }
        
        // Check relationships where this person is the subject (parent)
        $relationshipAsSubject = $span->connectionsAsSubject()
            ->where('connections.type_id', 'relationship')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        // Check relationships where this person is the object (child)
        $relationshipAsChild = $span->connectionsAsObject()
            ->where('connections.type_id', 'relationship')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['parent', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        // Return the most recent relationship (either direction)
        $relationshipConnection = null;
        $relationshipSpan = null;
        
        if ($relationshipAsSubject && $relationshipAsChild) {
            // Compare dates to get the most recent
            $subjectDate = $relationshipAsSubject->connectionSpan->start_year ?? 0;
            $childDate = $relationshipAsChild->connectionSpan->start_year ?? 0;
            
            if ($subjectDate >= $childDate) {
                $relationshipConnection = $relationshipAsSubject;
                $relationshipSpan = $relationshipAsSubject->child;
            } else {
                $relationshipConnection = $relationshipAsChild;
                $relationshipSpan = $relationshipAsChild->parent;
            }
        } elseif ($relationshipAsSubject) {
            $relationshipConnection = $relationshipAsSubject;
            $relationshipSpan = $relationshipAsSubject->child;
        } elseif ($relationshipAsChild) {
            $relationshipConnection = $relationshipAsChild;
            $relationshipSpan = $relationshipAsChild->parent;
        }
        
        return $relationshipSpan ? $this->makeSpanLink($relationshipSpan->name, $relationshipSpan) : null;
    }

    protected function getEducationAtDate(Span $span): ?string
    {
        if (!$this->contextDate) {
            return null;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return null;
        }
        
        // Get the most recent education connection that was active at this date
        $educationConnection = $span->connectionsAsSubject()
            ->where('connections.type_id', 'education')
            ->whereHas('connectionSpan', function ($query) use ($contextDate) {
                $query->where(function ($q) use ($contextDate) {
                    $q->whereNull('start_year')
                      ->orWhere(function ($q2) use ($contextDate) {
                          $q2->where('start_year', '<=', $contextDate->format('Y'))
                             ->where(function ($q3) use ($contextDate) {
                                 $q3->whereNull('end_year')
                                    ->orWhere('end_year', '>=', $contextDate->format('Y'));
                             });
                      });
                });
            })
            ->with(['child', 'connectionSpan'])
            ->join('spans as connection_spans', 'connections.connection_span_id', '=', 'connection_spans.id')
            ->orderBy('connection_spans.start_year', 'desc')
            ->orderBy('connection_spans.start_month', 'desc')
            ->orderBy('connection_spans.start_day', 'desc')
            ->select('connections.*')
            ->first();
        
        $educationSpan = $educationConnection?->child;
        return $educationSpan ? $this->makeSpanLink($educationSpan->name, $educationSpan) : null;
    }

    protected function getRecentEventsAtDate(Span $span): ?string
    {
        // This would require more complex logic to find recent events
        // For now, return null to keep it simple
        return null;
    }

    protected function getUpcomingEventsAtDate(Span $span): ?string
    {
        // This would require more complex logic to find upcoming events
        // For now, return null to keep it simple
        return null;
    }

    protected function createDateFromContextDate(): ?\DateTime
    {
        if (!$this->contextDate) {
            return null;
        }
        
        $dateParts = explode('-', $this->contextDate);
        if (count($dateParts) === 3) {
            $year = (int) $dateParts[0];
            $month = (int) $dateParts[1];
            $day = (int) $dateParts[2];
            return new \DateTime("{$year}-{$month}-{$day}");
        }
        
        return null;
    }

    // At-date condition methods
    protected function wasDeadAtDate(Span $span): bool
    {
        // Only applies to person spans with an end date (death date)
        if ($span->type_id !== 'person' || !$span->end_year || !$this->contextDate) {
            return false;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return false;
        }
        
        // End of the known period, so a month-only death is not treated as the 1st or the 31st.
        $endDate = $span->getExpandedEndDate();

        // Return true if the person had already died by this date
        return $endDate && $contextDate > $endDate;
    }

    protected function notYetBornAtDate(Span $span): bool
    {
        // Only applies to person spans
        if ($span->type_id !== 'person' || !$span->start_year || !$this->contextDate) {
            return false;
        }
        
        $contextDate = $this->createDateFromContextDate();
        if (!$contextDate) {
            return false;
        }
        
        $birthDate = $this->createDateFromSpan($span);
        if (!$birthDate) {
            return false;
        }
        
        // Return true if the person wasn't born yet at this date
        return $contextDate < $birthDate;
    }

    protected function hasAgeAtDate(Span $span): bool
    {
        // First check if we can calculate an age
        if ($this->getAgeAtDate($span) === null) {
            return false;
        }
        
        // For person spans, check if they were still alive at the context date
        if ($span->type_id === 'person' && $span->end_year && $this->contextDate) {
            $contextDate = $this->createDateFromContextDate();
            
            if ($contextDate) {
                // End of the known period, so a month-only death is not treated as the 1st or the 31st.
                $endDate = $span->getExpandedEndDate();

                // If the person had already died by this date, don't show the age
                if ($endDate && $contextDate > $endDate) {
                    return false;
                }
            }
        }
        
        return true;
    }

    protected function hasCurrentActivitiesAtDate(Span $span): bool
    {
        return $this->getCurrentActivitiesAtDate($span) !== null;
    }

    protected function hasRecentEventsAtDate(Span $span): bool
    {
        return $this->getRecentEventsAtDate($span) !== null;
    }

    protected function hasUpcomingEventsAtDate(Span $span): bool
    {
        return $this->getUpcomingEventsAtDate($span) !== null;
    }

    protected function hasResidenceAtDate(Span $span): bool
    {
        return $this->getResidenceAtDate($span) !== null;
    }

    protected function hasEmploymentAtDate(Span $span): bool
    {
        return $this->getEmploymentRoleAtDate($span) !== null;
    }

    protected function hasRelationshipAtDate(Span $span): bool
    {
        return $this->getRelationshipAtDate($span) !== null;
    }

    protected function hasEducationAtDate(Span $span): bool
    {
        return $this->getEducationAtDate($span) !== null;
    }
} 