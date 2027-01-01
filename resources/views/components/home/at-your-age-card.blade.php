@php
    $user = auth()->user();
    if (!$user || !$user->personalSpan) {
        return;
    }

    $personalSpan = $user->personalSpan;
    $today = \App\Helpers\DateHelper::getCurrentDate();
    
    // Calculate age
    $birthDate = \Carbon\Carbon::createFromDate(
        $personalSpan->start_year,
        $personalSpan->start_month ?? 1,
        $personalSpan->start_day ?? 1
    );
    
    // Always the signed-in user's age today. Time travel changes who we compare, not how old you are.
    $realNow = \Carbon\Carbon::now();
    $isTimeTravel = !$today->isSameDay($realNow);
    $age = $birthDate->diff($realNow);
    $ageText = "{$age->y} years, {$age->m} months, and {$age->d} days old";
    $isBeforeBirth = false;
    $travelAgeWindowYears = 15;
    
    // Initialize story generator for later use
    $storyGenerator = app(\App\Services\ConfigurableStoryGeneratorService::class);

    // Get random person spans that the user can see (excluding the user themselves)
    $query = \App\Models\Span::where('type_id', 'person')
        ->where('id', '!=', $personalSpan->id) // Exclude the user
        ->where('access_level', 'public') // Only public spans
        ->where('state', 'complete') // Only complete spans (includes living and deceased)
        ->whereNotNull('start_year') // Only spans with birth dates
        ->whereNotNull('start_month')
        ->whereNotNull('start_day');
    
    if ($isTimeTravel) {
        // People born so that "your age" lands near the travelled-to date.
        // Includes people who are dead now, as long as they reached that age.
        $ageAnchor = $today->copy()->subYears($age->y)->subMonths($age->m)->subDays($age->d);
        $query->whereBetween('start_year', [
            $ageAnchor->year - $travelAgeWindowYears,
            $ageAnchor->year + $travelAgeWindowYears,
        ]);
    } else {
        // Normal mode: only people older than the user
        $query->where('start_year', '<', $personalSpan->start_year);
    }

    if ($isTimeTravel) {
        $randomSpans = (clone $query)->inRandomOrder()->limit(80)->get();
    } else {
    // Get a larger pool of candidates from different time periods to ensure variety
    // Instead of pure random, we'll sample from different historical periods
    $candidatesByPeriod = [];
    
    // Define time period buckets (birth year ranges)
    $timePeriods = [
        'ancient' => ['min' => 0, 'max' => 500], // Ancient (0-500 CE)
        'medieval' => ['min' => 500, 'max' => 1500], // Medieval (500-1500)
        'early_modern' => ['min' => 1500, 'max' => 1800], // Early Modern (1500-1800)
        'modern' => ['min' => 1800, 'max' => 1950], // Modern (1800-1950)
        'contemporary' => ['min' => 1950, 'max' => 2100], // Contemporary (1950+)
    ];
    
    // Sample from each time period
    $candidatesPerPeriod = 30; // Get 30 candidates from each period
    foreach ($timePeriods as $periodName => $range) {
        $periodQuery = (clone $query)
            ->where('start_year', '>=', $range['min'])
            ->where('start_year', '<', $range['max'])
            ->inRandomOrder()
            ->limit($candidatesPerPeriod)
            ->get();
        
        if ($periodQuery->isNotEmpty()) {
            $candidatesByPeriod[$periodName] = $periodQuery;
        }
    }
    
    // Combine all candidates from different periods
    $randomSpans = collect();
    foreach ($candidatesByPeriod as $periodCandidates) {
        $randomSpans = $randomSpans->concat($periodCandidates);
    }
    
    // If we still don't have enough, fill with pure random
    if ($randomSpans->count() < 100) {
        $additionalNeeded = 100 - $randomSpans->count();
        $additionalSpans = $query->inRandomOrder()
            ->limit($additionalNeeded)
        ->get();
        $randomSpans = $randomSpans->concat($additionalSpans);
    }
    
    // Shuffle to mix periods
    $randomSpans = $randomSpans->shuffle();
    }

    $randomComparisons = [];
    // Time travel still prefers well-connected people via later weighting, but
    // does not require them, so a thin historical cohort can still appear.
    $connectionThreshold = $isTimeTravel ? 0 : 5;
    
    // First pass: collect all valid candidates
    $validCandidates = [];
    foreach ($randomSpans as $randomSpan) {
        $randomBirthDate = \Carbon\Carbon::createFromDate(
            $randomSpan->start_year,
            $randomSpan->start_month ?? 1,
            $randomSpan->start_day ?? 1
        );
        
        // Date when this person was the signed-in user's age.
        $randomAgeDate = $randomBirthDate->copy()->addYears($age->y)
            ->addMonths($age->m)
            ->addDays($age->d);

        if ($isTimeTravel && $randomAgeDate->diffInDays($today) > ($travelAgeWindowYears * 366)) {
            continue;
        }

        if ($isTimeTravel) {
            if (!$randomSpan->wasAliveOn($randomAgeDate)) {
                continue;
            }
        } else {
            // Check if this person was already dead when they were the user's current age
            $wasDeadAtUserAge = false;
            if ($randomSpan->end_year && $randomSpan->end_month && $randomSpan->end_day) {
                $deathDate = \Carbon\Carbon::createFromDate(
                    $randomSpan->end_year,
                    $randomSpan->end_month,
                    $randomSpan->end_day
                );
                
                // If they died before reaching the user's current age, exclude them
                if ($deathDate->lt($randomAgeDate)) {
                    $wasDeadAtUserAge = true;
                }
            }
            
            // Skip if they were dead at the user's age
            if ($wasDeadAtUserAge) {
                continue;
            }
        }
        
        // Check if this person has enough connections that will be visible at the target date
        $connectionsAtDate = \App\Models\Connection::where(function($query) use ($randomSpan) {
            $query->where('parent_id', $randomSpan->id)
                  ->orWhere('child_id', $randomSpan->id);
        })
        ->where('child_id', '!=', $randomSpan->id) // Exclude self-referential connections
        ->where('type_id', '!=', 'contains') // Exclude contains connections
        ->whereHas('connectionSpan', function($query) use ($randomAgeDate) {
            $query->where('start_year', '<=', $randomAgeDate->year)
                  ->where(function($q) use ($randomAgeDate) {
                      $q->whereNull('end_year')
                        ->orWhere('end_year', '>=', $randomAgeDate->year);
                  });
        })
        ->count();
        
        if ($connectionsAtDate < $connectionThreshold) {
            continue; // Skip people with insufficient connections at the target date
        }
        
        // Add this person to valid candidates
        $validCandidates[] = [
            'span' => $randomSpan,
            'date' => $randomAgeDate,
            'birth_year' => $randomSpan->start_year,
            'age_date_year' => $randomAgeDate->year,
            'connection_count' => $connectionsAtDate
        ];
    }
    
    // If we didn't find enough people with 5+ connections, try with 3+ connections
    if (count($validCandidates) < 5 && $connectionThreshold == 5) {
        $connectionThreshold = 3;
        $validCandidates = [];
        
        foreach ($randomSpans as $randomSpan) {
            $randomBirthDate = \Carbon\Carbon::createFromDate(
                $randomSpan->start_year,
                $randomSpan->start_month ?? 1,
                $randomSpan->start_day ?? 1
            );

            $randomAgeDate = $randomBirthDate->copy()->addYears($age->y)
                ->addMonths($age->m)
                ->addDays($age->d);

            if ($isTimeTravel && $randomAgeDate->diffInDays($today) > ($travelAgeWindowYears * 366)) {
                continue;
            }

            if ($isTimeTravel) {
                if (!$randomSpan->wasAliveOn($randomAgeDate)) {
                    continue;
                }
            } else {
                // Check if this person was already dead when they were the user's current age
                $wasDeadAtUserAge = false;
                if ($randomSpan->end_year && $randomSpan->end_month && $randomSpan->end_day) {
                    $deathDate = \Carbon\Carbon::createFromDate(
                        $randomSpan->end_year,
                        $randomSpan->end_month,
                        $randomSpan->end_day
                    );

                    if ($deathDate->lt($randomAgeDate)) {
                        $wasDeadAtUserAge = true;
                    }
                }

                if ($wasDeadAtUserAge) {
                    continue;
                }
            }
            
            // Check if this person has enough connections that will be visible at the target date
            $connectionsAtDate = \App\Models\Connection::where(function($query) use ($randomSpan) {
                $query->where('parent_id', $randomSpan->id)
                      ->orWhere('child_id', $randomSpan->id);
            })
            ->where('child_id', '!=', $randomSpan->id) // Exclude self-referential connections
            ->where('type_id', '!=', 'contains') // Exclude contains connections
            ->whereHas('connectionSpan', function($query) use ($randomAgeDate) {
                $query->where('start_year', '<=', $randomAgeDate->year)
                      ->where(function($q) use ($randomAgeDate) {
                          $q->whereNull('end_year')
                            ->orWhere('end_year', '>=', $randomAgeDate->year);
                      });
            })
            ->count();
            
            if ($connectionsAtDate < $connectionThreshold) {
                continue; // Skip people with insufficient connections at the target date
            }
            
            // Add this person to valid candidates
            $validCandidates[] = [
                'span' => $randomSpan,
                'date' => $randomAgeDate,
                'birth_year' => $randomSpan->start_year,
                'age_date_year' => $randomAgeDate->year,
                'connection_count' => $connectionsAtDate
            ];
        }
    }
    
    // Now select diverse candidates: try to get people from different time periods
    if (count($validCandidates) >= 1) {
        // Select diverse candidates: divide into time period buckets and pick from each
        $targetCount = 5;
        $selectedComparisons = [];
        $usedBirthYears = [];
        $usedAgeDateYears = [];
        
        // Group candidates by time period for better diversity
        $candidatesByPeriod = [];
        foreach ($validCandidates as $candidate) {
            $birthYear = $candidate['birth_year'];
            if ($birthYear < 500) {
                $period = 'ancient';
            } elseif ($birthYear < 1500) {
                $period = 'medieval';
            } elseif ($birthYear < 1800) {
                $period = 'early_modern';
            } elseif ($birthYear < 1950) {
                $period = 'modern';
            } else {
                $period = 'contemporary';
            }
            
            if (!isset($candidatesByPeriod[$period])) {
                $candidatesByPeriod[$period] = [];
            }
            $candidatesByPeriod[$period][] = $candidate;
        }
        
        // Try to select one from each available period first
        // Use weighted random selection: prefer higher connection counts but add randomness
        $periodsUsed = [];
        foreach ($candidatesByPeriod as $period => $periodCandidates) {
            if (count($selectedComparisons) >= $targetCount) {
                break;
            }
            
            // Shuffle to randomize, but weight by connection count
            // Create a weighted array where candidates with more connections have higher weight
            $weightedCandidates = [];
            foreach ($periodCandidates as $candidate) {
                $weight = $candidate['connection_count'];
                // Add some randomness: multiply weight by random factor between 0.5 and 1.5
                $randomFactor = 0.5 + (mt_rand() / mt_getrandmax()) * 1.0;
                $weightedCandidates[] = [
                    'candidate' => $candidate,
                    'weight' => $weight * $randomFactor
                ];
            }
            
            // Sort by weighted score (descending)
            usort($weightedCandidates, function($a, $b) {
                return $b['weight'] <=> $a['weight'];
            });
            
            // Take a random candidate from the top 30% (to ensure quality but add variety)
            $topCount = max(1, (int) ceil(count($weightedCandidates) * 0.3));
            $topCandidates = array_slice($weightedCandidates, 0, $topCount);
            $selected = $topCandidates[array_rand($topCandidates)];
            $candidate = $selected['candidate'];
            
            $selectedComparisons[] = [
                'span' => $candidate['span'],
                'date' => $candidate['date']
            ];
            $usedBirthYears[] = $candidate['birth_year'];
            $usedAgeDateYears[] = $candidate['age_date_year'];
            $periodsUsed[] = $period;
        }
        
        // If we still need more, select from remaining candidates with wider time gaps
        if (count($selectedComparisons) < $targetCount) {
            // Filter out already used candidates
            $remainingCandidates = array_filter($validCandidates, function($candidate) use ($selectedComparisons) {
                foreach ($selectedComparisons as $selected) {
                    if ($selected['span']->id === $candidate['span']->id) {
                        return false;
                    }
                }
                return true;
            });
            
            // Score candidates by diversity (time gaps) and connection count
            $scoredCandidates = [];
            foreach ($remainingCandidates as $candidate) {
                $diversityScore = 0;
                $minBirthYearGap = PHP_INT_MAX;
                $minAgeDateGap = PHP_INT_MAX;
                
                // Calculate minimum gaps to already selected candidates
                foreach ($usedBirthYears as $usedYear) {
                    $gap = abs($candidate['birth_year'] - $usedYear);
                    $minBirthYearGap = min($minBirthYearGap, $gap);
                }
                foreach ($usedAgeDateYears as $usedYear) {
                    $gap = abs($candidate['age_date_year'] - $usedYear);
                    $minAgeDateGap = min($minAgeDateGap, $gap);
                }
                
                // Diversity score: prefer larger gaps
                $diversityScore = $minBirthYearGap + ($minAgeDateGap * 0.5);
                
                // Combine diversity score with connection count, add randomness
                $randomFactor = 0.7 + (mt_rand() / mt_getrandmax()) * 0.6; // 0.7 to 1.3
                $totalScore = ($diversityScore * 0.6) + ($candidate['connection_count'] * 0.4) * $randomFactor;
                
                $scoredCandidates[] = [
                    'candidate' => $candidate,
                    'score' => $totalScore,
                    'diversity_score' => $diversityScore
                ];
            }
            
            // Sort by score (descending)
            usort($scoredCandidates, function($a, $b) {
                return $b['score'] <=> $a['score'];
            });
            
            // Take candidates from the top, ensuring diversity
            foreach ($scoredCandidates as $scored) {
                if (count($selectedComparisons) >= $targetCount) {
                    break;
                }
                
                $candidate = $scored['candidate'];
                
                // Check diversity thresholds
                $isDiverse = true;
                foreach ($usedBirthYears as $usedYear) {
                    if (abs($candidate['birth_year'] - $usedYear) < 100) {
                        if (count($selectedComparisons) < $targetCount - 1) {
                            $isDiverse = false;
                            break;
                        }
                    }
                }
                
                foreach ($usedAgeDateYears as $usedYear) {
                    if (abs($candidate['age_date_year'] - $usedYear) < 30) {
                        if (count($selectedComparisons) < $targetCount - 1) {
                            $isDiverse = false;
                            break;
                        }
                    }
                }
                
                // If diverse enough or we need more candidates, add it
                if ($isDiverse || count($selectedComparisons) < $targetCount) {
                    $selectedComparisons[] = [
                        'span' => $candidate['span'],
                        'date' => $candidate['date']
                    ];
                    $usedBirthYears[] = $candidate['birth_year'];
                    $usedAgeDateYears[] = $candidate['age_date_year'];
                }
            }
        }
        
        // If we still don't have enough, fill with remaining candidates
        if (count($selectedComparisons) < $targetCount) {
            foreach ($validCandidates as $candidate) {
                if (count($selectedComparisons) >= $targetCount) {
                    break;
                }
                
                // Check if we've already used this candidate
                $alreadyUsed = false;
                foreach ($selectedComparisons as $selected) {
                    if ($selected['span']->id === $candidate['span']->id) {
                        $alreadyUsed = true;
                        break;
                    }
                }
                
                if (!$alreadyUsed) {
                    $selectedComparisons[] = [
                        'span' => $candidate['span'],
                        'date' => $candidate['date']
                    ];
                }
            }
        }
        
        // Shuffle the final selection to randomize display order
        shuffle($selectedComparisons);
        $randomComparisons = $selectedComparisons;
    } else {
        // If we have fewer than 3 candidates, just use what we have
        foreach ($validCandidates as $candidate) {
            $randomComparisons[] = [
                'span' => $candidate['span'],
                'date' => $candidate['date']
            ];
        }
    }
    
    // Get photos for all comparison people in one batch query (optimize to avoid N+1)
    $personIds = collect($randomComparisons)->pluck('span.id')->filter()->unique()->toArray();
    $photoConnections = collect();
    
    if (!empty($personIds)) {
        $photoConnections = \App\Models\Connection::where('type_id', 'features')
            ->whereIn('child_id', $personIds)
            ->whereHas('parent', function($q) {
                $q->where('type_id', 'thing')
                  ->whereJsonContains('metadata->subtype', 'photo');
            })
            ->with(['parent'])
            ->get()
            ->groupBy('child_id')
            ->map(function($connections) {
                // Get first photo for each person
                return $connections->first();
            });
    }
    
    // Generate stories for each comparison and add photo URLs
    $enhancedComparisons = [];
    foreach ($randomComparisons as $comparison) {
        $story = $storyGenerator->generateStoryAtDate($comparison['span'], $comparison['date']->format('Y-m-d'));
        
        // Get photo URL for this person
        $photoUrl = null;
        $photoConnection = $photoConnections->get($comparison['span']->id);
        if ($photoConnection && $photoConnection->parent) {
            $photoUrl = \App\Support\StoredImageUrl::forSpan($photoConnection->parent, 'thumbnail');
        }
        
        $enhancedComparisons[] = [
            'span' => $comparison['span'],
            'date' => $comparison['date'],
            'story' => $story,
            'photo_url' => $photoUrl
        ];
    }
@endphp

<div class="card mb-3" data-tour="home-at-your-age">
    <div class="card-header">
        <h3 class="h6 mb-0">
            <i class="bi bi-arrow-left-right text-primary me-2"></i>
            <a href="{{ route('explore.at-your-age') }}" class="text-decoration-none">At Your Age</a>
        </h3>
        @if($isTimeTravel)
            <div class="text-muted small mt-1">People who were your age around {{ $today->format('j F Y') }}</div>
        @endif
    </div>
    <div class="card-body">
        
        @if(!empty($enhancedComparisons))
            @foreach($enhancedComparisons as $comparison)
                <div class="mb-3">
                    @php
                        $comparisonDateObj = (object)[
                            'year' => $comparison['date']->year,
                            'month' => $comparison['date']->month,
                            'day' => $comparison['date']->day,
                        ];
                        
                        $isFutureDate = $comparison['date']->isFuture();
                    @endphp
                    
                    @php
                        $ageHeading = $comparison['span']->name . ' was your age on ' . $comparison['date']->format('j F Y');
                        $ageEventText = 'was your age on';
                    @endphp
                    @if($isFutureDate && !$isBeforeBirth)
                        <p class="text-muted small mb-2">
                            <i class="bi bi-info-circle me-1"></i>
                            <strong>{{ $comparison['span']->name }}</strong> will be your age in {{ $comparisonDateObj->year }}.
                        </p>
                    @else
                        {{-- Story-based display --}}
                        @if(!empty($comparison['story']['paragraphs']))
                            <div class="card mb-2">
                                <div class="card-header py-2">
                                    <h6 class="mb-0 small">
                                        <a href="{{ route('spans.at-date', ['span' => $comparison['span']->slug ?: $comparison['span']->id, 'date' => $comparison['date']->format('Y-m-d')]) }}" class="text-decoration-none">
                                            {{ $ageHeading }}
                                        </a>
                                    </h6>
                                </div>
                                <div class="card-body py-2">
                                    <div class="d-flex align-items-start gap-2 mb-2">
                                        @if($comparison['photo_url'])
                                            <a href="{{ route('spans.show', $comparison['span']) }}" class="text-decoration-none flex-shrink-0">
                                                <img src="{{ $comparison['photo_url'] }}" 
                                                     alt="{{ $comparison['span']->name }}" 
                                                     class="rounded"
                                                     style="width: 48px; height: 48px; object-fit: cover;"
                                                     loading="lazy">
                                            </a>
                                        @endif
                                        <div class="flex-grow-1">
                                    @foreach($comparison['story']['paragraphs'] as $paragraph)
                                        @php
                                            $dateText = $comparison['date']->format('j F Y');
                                            $dateUrl = url('/date/' . $comparison['date']->format('Y-m-d'));
                                            $linkedParagraph = str_replace(
                                                $dateText,
                                                '<a href="' . $dateUrl . '" class="text-decoration-none">' . $dateText . '</a>',
                                                $paragraph
                                            );
                                        @endphp
                                        <p class="mb-2 small">{!! $linkedParagraph !!}</p>
                                    @endforeach
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @else
                            {{-- Fallback to statement card if no story --}}
                            <div class="d-flex align-items-start gap-2 mb-2">
                                @if($comparison['photo_url'])
                                    <a href="{{ route('spans.show', $comparison['span']) }}" class="text-decoration-none flex-shrink-0">
                                        <img src="{{ $comparison['photo_url'] }}" 
                                             alt="{{ $comparison['span']->name }}" 
                                             class="rounded"
                                             style="width: 48px; height: 48px; object-fit: cover;"
                                             loading="lazy">
                                    </a>
                                @endif
                                <div class="flex-grow-1">
                            <x-spans.display.statement-card 
                                :span="$comparison['span']" 
                                eventType="custom"
                                :eventDate="$comparison['date']->format('Y-m-d')"
                                customEventText="{{ $ageEventText }}" />
                                </div>
                            </div>
                        @endif
                    @endif
                </div>
            @endforeach
            
        @else
            <p class="text-muted small mb-3">
                @if($isTimeTravel)
                    No people found who were your age around {{ $today->format('j F Y') }}.
                @else
                    No historical figures found with sufficient data who were alive at your current age.
                @endif
            </p>
            <a href="{{ route('explore.at-your-age') }}" class="btn btn-primary btn-sm">
                <i class="bi bi-arrow-right me-2"></i>
                More...
            </a>
        @endif
    </div>
</div>
