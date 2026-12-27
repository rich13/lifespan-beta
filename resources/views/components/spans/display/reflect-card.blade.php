@props(['span'])

@php
    $user = Auth::user();
    $personalSpan = $user->personalSpan;
    $canCalculateReflection = false;
    $personDiedBeforeReachingUserAge = false;
    
    if ($personalSpan && $span->id !== $personalSpan->id) {
        // Get start dates with precision
        $hasPersonalStart = $personalSpan->start_year !== null;
        $personalStart = $hasPersonalStart ? (object)[
            'year' => $personalSpan->start_year,
            'month' => $personalSpan->start_month,
            'day' => $personalSpan->start_day,
        ] : null;

        $hasSpanStart = $span->start_year !== null;
        $spanStart = $hasSpanStart ? (object)[
            'year' => $span->start_year,
            'month' => $span->start_month,
            'day' => $span->start_day,
        ] : null;

        $hasSpanEnd = $span->end_year !== null;
        $spanEnd = $hasSpanEnd ? (object)[
            'year' => $span->end_year,
            'month' => $span->end_month,
            'day' => $span->end_day,
        ] : null;

        $now = (object)[
            'year' => now()->year,
            'month' => now()->month,
            'day' => now()->day,
        ];
        
        if ($hasPersonalStart && $hasSpanStart) {
            // Calculate your current age with precision
            $yourAge = \App\Helpers\DateDurationCalculator::calculateDuration($personalStart, $now);
            
            if ($yourAge) {
                // Expand partial dates to the edge of the known period.
                // A missing death day is the end of that month, not the 1st.
                $personBirthDate = $span->getExpandedStartDate();
                $viewerBirthDate = $personalSpan->getExpandedStartDate();

                $nowCarbon = \Carbon\Carbon::now();

                $spanEndCarbon = $hasSpanEnd ? $span->getExpandedEndDate() : null;

                // Calculate person's current age
                $personCurrentAge = \App\Helpers\DateDurationCalculator::calculateDuration(
                    (object)['year' => $personBirthDate->year, 'month' => $personBirthDate->month, 'day' => $personBirthDate->day],
                    (object)['year' => $nowCarbon->year, 'month' => $nowCarbon->month, 'day' => $nowCarbon->day]
                );

                // Determine if person is alive and their current age
                $personIsAlive = !$spanEndCarbon || $spanEndCarbon->gt($nowCarbon);
                $personAgeAtDeath = null;
                
                if (!$personIsAlive && $spanEndCarbon) {
                    $personAgeAtDeath = \App\Helpers\DateDurationCalculator::calculateDuration(
                        (object)['year' => $personBirthDate->year, 'month' => $personBirthDate->month, 'day' => $personBirthDate->day],
                        (object)['year' => $spanEndCarbon->year, 'month' => $spanEndCarbon->month, 'day' => $spanEndCarbon->day]
                    );
                }

                // Determine which reflection to show based on relative ages
                $personIsOlder = $personBirthDate->lt($viewerBirthDate);
                $personIsYounger = $personBirthDate->gt($viewerBirthDate);
                
                // Check if person is currently older than user (based on current ages, not birth dates)
                $personIsCurrentlyOlder = false;
                $canShowFutureReflection = false;
                if ($personIsAlive && $personCurrentAge && $yourAge) {
                    $personIsCurrentlyOlder = $personCurrentAge['years'] > $yourAge['years'] || 
                        ($personCurrentAge['years'] == $yourAge['years'] && $personCurrentAge['months'] > $yourAge['months']) ||
                        ($personCurrentAge['years'] == $yourAge['years'] && $personCurrentAge['months'] == $yourAge['months'] && $personCurrentAge['days'] > $yourAge['days']);
                    
                    if ($personIsCurrentlyOlder) {
                        $canShowFutureReflection = true;
                    }
                }
                
                // Initialize story generator early so it can be used in reflection calculations
                $storyGenerator = app(\App\Services\ConfigurableStoryGeneratorService::class);
                
                if ($personIsOlder) {
                    // Person is older - show when they were your current age
                    $canCalculateReflection = true;
                    $reflectionDate = $personBirthDate->copy()
                        ->addYears($yourAge['years'])
                        ->addMonths($yourAge['months'])
                        ->addDays($yourAge['days']);
                    
                    $reflectionType = 'person_older';
                    
                    // Check if person died before reaching viewer's current age
                    $personDiedBeforeReachingUserAge = false;
                    if (!$personIsAlive && $personAgeAtDeath) {
                        $personDiedBeforeReachingUserAge = $personAgeAtDeath['years'] < $yourAge['years'] || 
                            ($personAgeAtDeath['years'] == $yourAge['years'] && $personAgeAtDeath['months'] < $yourAge['months']) ||
                            ($personAgeAtDeath['years'] == $yourAge['years'] && $personAgeAtDeath['months'] == $personAgeAtDeath['months'] && $personAgeAtDeath['days'] < $yourAge['days']);
                    }
                    
                    // Calculate when you were their age at death (used for reflections and messaging)
                    if ($personAgeAtDeath) {
                        $userAtPersonDeathAge = $viewerBirthDate->copy()
                            ->addYears($personAgeAtDeath['years'])
                            ->addMonths($personAgeAtDeath['months'])
                            ->addDays($personAgeAtDeath['days']);
                        
                        $userAtPersonDeathAgeObj = (object)[
                            'year' => $userAtPersonDeathAge->year,
                            'month' => $userAtPersonDeathAge->month,
                            'day' => $userAtPersonDeathAge->day,
                        ];
                    }
                } elseif ($personIsYounger && $personIsAlive) {
                    // Person is younger and alive - show when you were their current age
                    $canCalculateReflection = true;
                    $reflectionDate = $viewerBirthDate->copy()
                        ->addYears($personCurrentAge['years'])
                        ->addMonths($personCurrentAge['months'])
                        ->addDays($personCurrentAge['days']);
                    
                    $reflectionType = 'person_younger';
                } elseif ($personIsYounger && !$personIsAlive) {
                    // Person is younger but died - show when you were their age at death
                    $canCalculateReflection = true;
                    $reflectionDate = $viewerBirthDate->copy()
                        ->addYears($personAgeAtDeath['years'])
                        ->addMonths($personAgeAtDeath['months'])
                        ->addDays($personAgeAtDeath['days']);
                    
                    $reflectionType = 'person_younger_dead';
                }

                if ($canCalculateReflection) {
                    // Determine various conditions using Carbon's comparison methods
                    $isReflectionInPast = $reflectionDate->lt($nowCarbon);
                    $isReflectionBeforeBirth = $reflectionDate->lt($viewerBirthDate);
                    $isReflectionAfterDeath = $spanEndCarbon && $reflectionDate->gt($spanEndCarbon);
                    
                    // Check if reflection date is before person's birth (for all reflection types)
                    $isReflectionBeforePersonBirth = $reflectionDate->lt($personBirthDate);

                    // Convert reflection date to object format for view
                    $reflectionDateObj = (object)[
                        'year' => $reflectionDate->year,
                        'month' => $reflectionDate->month,
                        'day' => $reflectionDate->day,
                    ];

                    // Generate stories for both the person and user at the reflection date
                    $personStory = null;
                    $userStory = null;
                    
                    if (!$isReflectionBeforePersonBirth) {
                        $personStory = $storyGenerator->generateStoryAtDate($span, $reflectionDate->format('Y-m-d'));
                    }
                    
                    if (!$isReflectionBeforeBirth) {
                        $userStory = $storyGenerator->generateStoryAtDate($personalSpan, $reflectionDate->format('Y-m-d'));
                    }

                    // Generate story for special case: when person died before reaching user's age
                    $userAtDeathStory = null;
                    if ($personDiedBeforeReachingUserAge && isset($userAtPersonDeathAge)) {
                        $userAtDeathStory = $storyGenerator->generateStoryAtDate($personalSpan, $userAtPersonDeathAge->format('Y-m-d'));
                    }

                    // Calculate future reflection: when user will be person's current age (if person is currently older and alive)
                    $futureReflectionDate = null;
                    $futureReflectionDateObj = null;
                    $futureDuration = null;
                    
                    if ($canShowFutureReflection && $personIsAlive && $personCurrentAge) {
                        // Calculate when user will reach person's current age
                        $futureReflectionDate = $viewerBirthDate->copy()
                            ->addYears($personCurrentAge['years'])
                            ->addMonths($personCurrentAge['months'])
                            ->addDays($personCurrentAge['days']);
                        
                        $futureReflectionDateObj = (object)[
                            'year' => $futureReflectionDate->year,
                            'month' => $futureReflectionDate->month,
                            'day' => $futureReflectionDate->day,
                        ];
                        
                        $futureDuration = \App\Helpers\DateDurationCalculator::calculateDuration(
                            (object)['year' => $viewerBirthDate->year, 'month' => $viewerBirthDate->month, 'day' => $viewerBirthDate->day],
                            (object)['year' => $futureReflectionDate->year, 'month' => $futureReflectionDate->month, 'day' => $futureReflectionDate->day]
                        );
                    }

                    // Calculate when user was the same age as person was when user was born
                    // Only makes sense if person is older than user
                    $sameAgeReflectionDate = null;
                    $sameAgeReflectionDateObj = null;
                    $personAgeWhenUserBorn = null;
                    $isSameAgeReflectionInPast = null;
                    
                    if ($hasPersonalStart && $hasSpanStart && $personIsOlder) {
                        // Calculate person's age when user was born
                        $personAgeWhenUserBorn = \App\Helpers\DateDurationCalculator::calculateDuration(
                            (object)['year' => $personBirthDate->year, 'month' => $personBirthDate->month, 'day' => $personBirthDate->day],
                            (object)['year' => $viewerBirthDate->year, 'month' => $viewerBirthDate->month, 'day' => $viewerBirthDate->day]
                        );
                        
                        if ($personAgeWhenUserBorn) {
                            // Calculate when user reached that age
                            $sameAgeReflectionDate = $viewerBirthDate->copy()
                                ->addYears($personAgeWhenUserBorn['years'])
                                ->addMonths($personAgeWhenUserBorn['months'])
                                ->addDays($personAgeWhenUserBorn['days']);
                            
                            $sameAgeReflectionDateObj = (object)[
                                'year' => $sameAgeReflectionDate->year,
                                'month' => $sameAgeReflectionDate->month,
                                'day' => $sameAgeReflectionDate->day,
                            ];
                            
                            // Check if this date is in the past or future
                            $isSameAgeReflectionInPast = $sameAgeReflectionDate->lt($nowCarbon);
                        // Adjust reflection if the person died before this reflection date
                        $personDiedBeforeUserBirth = $spanEndCarbon && $spanEndCarbon->lt($viewerBirthDate);
                        $personDiedBeforeSameAgeDate = $spanEndCarbon && $spanEndCarbon->lt($sameAgeReflectionDate);
                        $effectiveSameAgeDate = $sameAgeReflectionDate;
                        $effectiveSameAgeDateObj = $sameAgeReflectionDateObj;
                        $effectiveIsSameAgeReflectionInPast = $isSameAgeReflectionInPast;
                        $sameAgeReferenceAge = $personAgeWhenUserBorn;

                        if (($personDiedBeforeUserBirth || $personDiedBeforeSameAgeDate) && isset($userAtPersonDeathAge) && $personAgeAtDeath) {
                            $effectiveSameAgeDate = $userAtPersonDeathAge;
                            $effectiveSameAgeDateObj = $userAtPersonDeathAgeObj ?? (object)[
                                'year' => $userAtPersonDeathAge->year,
                                'month' => $userAtPersonDeathAge->month,
                                'day' => $userAtPersonDeathAge->day,
                            ];
                            $effectiveIsSameAgeReflectionInPast = $userAtPersonDeathAge->lt($nowCarbon);
                            $sameAgeReferenceAge = $personAgeAtDeath;
                        }
                        }
                    }

                    // Calculate when younger person will be the same age as user is now
                    $youngerPersonAtUserAgeDate = null;
                    $youngerPersonAtUserAgeDateObj = null;
                    $isYoungerPersonAtUserAgeInPast = null;
                    $userAgeAtYoungerPersonDate = null;
                    
                    if ($personIsYounger && $personIsAlive && $hasPersonalStart && $hasSpanStart && $yourAge) {
                        // Calculate when person will reach user's current age
                        $youngerPersonAtUserAgeDate = $personBirthDate->copy()
                            ->addYears($yourAge['years'])
                            ->addMonths($yourAge['months'])
                            ->addDays($yourAge['days']);
                        
                        $youngerPersonAtUserAgeDateObj = (object)[
                            'year' => $youngerPersonAtUserAgeDate->year,
                            'month' => $youngerPersonAtUserAgeDate->month,
                            'day' => $youngerPersonAtUserAgeDate->day,
                        ];
                        
                        // Check if this date is in the past or future
                        $isYoungerPersonAtUserAgeInPast = $youngerPersonAtUserAgeDate->lt($nowCarbon);
                        
                        // Calculate user's age at that future date
                        $userAgeAtYoungerPersonDate = \App\Helpers\DateDurationCalculator::calculateDuration(
                            (object)['year' => $viewerBirthDate->year, 'month' => $viewerBirthDate->month, 'day' => $viewerBirthDate->day],
                            (object)['year' => $youngerPersonAtUserAgeDate->year, 'month' => $youngerPersonAtUserAgeDate->month, 'day' => $youngerPersonAtUserAgeDate->day]
                        );
                    }

                    // Calculate durations using DateDurationCalculator
                    if ($isReflectionBeforeBirth) {
                        $duration = \App\Helpers\DateDurationCalculator::calculateDuration(
                            (object)['year' => $reflectionDate->year, 'month' => $reflectionDate->month, 'day' => $reflectionDate->day],
                            (object)['year' => $viewerBirthDate->year, 'month' => $viewerBirthDate->month, 'day' => $viewerBirthDate->day]
                        );
                    } else {
                        $duration = \App\Helpers\DateDurationCalculator::calculateDuration(
                            (object)['year' => $viewerBirthDate->year, 'month' => $viewerBirthDate->month, 'day' => $viewerBirthDate->day],
                            (object)['year' => $reflectionDate->year, 'month' => $reflectionDate->month, 'day' => $reflectionDate->day]
                        );
                    }

                    // Calculate time after death if applicable
                    $timeAfterDeath = null;
                    if ($isReflectionAfterDeath && $spanEndCarbon) {
                        $timeAfterDeath = \App\Helpers\DateDurationCalculator::calculateDuration(
                            (object)['year' => $spanEndCarbon->year, 'month' => $spanEndCarbon->month, 'day' => $spanEndCarbon->day],
                            (object)['year' => $reflectionDate->year, 'month' => $reflectionDate->month, 'day' => $reflectionDate->day]
                        );
                    }

                    // Determine if the reflection age is in the past
                    $isReflectionAgeInPast = $isReflectionInPast && !$isReflectionBeforeBirth;
                }
            }
        }
    }
@endphp

@if($personalSpan && $span->id !== $personalSpan->id && $canCalculateReflection)
    <div class="card mb-4">
        <div class="card-header">
            <h6 class="card-title mb-0">
                <i class="bi bi-symmetry-vertical me-2"></i>
                Reflection
            </h6>
        </div>

        <div class="card-body">
            @if($personDiedBeforeReachingUserAge)
                <div class="story-view">
                    @if(isset($userAtPersonDeathAgeObj))
                        {{-- Show story for the user at the person's death age --}}
                        @if($userAtDeathStory && !empty($userAtDeathStory['paragraphs']))
                            <div class="card mb-3">
                                <div class="card-header py-2">
                                    <h6 class="mb-0">
                                        When you were the same age as {{ $span->getDisplayTitle() }} when they died, it was <x-date-link :year="$userAtPersonDeathAgeObj->year" :month="$userAtPersonDeathAgeObj->month" :day="$userAtPersonDeathAgeObj->day" />
                                    </h6>
                                </div>
                                <div class="card-body py-3">
                                    @foreach($userAtDeathStory['paragraphs'] as $paragraph)
                                        <p class="mb-2">{!! $paragraph !!}</p>
                                    @endforeach
                                </div>
                            </div>
                        @else
                            <div class="alert alert-info mb-3">
                                <i class="bi bi-info-circle me-1"></i>
                                No story available for you on this date.
                            </div>
                        @endif
                    @endif
                </div>
            @else
                <div class="story-view">
                    @if($reflectionType === 'person_older')
                        {{-- Show story for the person at the reflection date --}}
                        @if(!$isReflectionBeforePersonBirth && $personStory && !empty($personStory['paragraphs']))
                            <div class="card mb-3">
                                <div class="card-header py-2">
                                    <h6 class="mb-0">
                                        @if($reflectionType === 'person_older')
                                            @if($personDiedBeforeReachingUserAge)
                                                {{ $span->getDisplayTitle() }} died at {{ $personAgeAtDeath['years'] }} years, {{ $personAgeAtDeath['months'] }} months, and {{ $personAgeAtDeath['days'] }} days old, which was before reaching your current age.
                                            @elseif(!$isReflectionInPast)
                                                When {{ $span->getDisplayTitle() }} is your current age, it will be <x-date-link :year="$reflectionDateObj->year" :month="$reflectionDateObj->month" :day="$reflectionDateObj->day" />
                                            @else
                                                When {{ $span->getDisplayTitle() }} was your current age, it was <x-date-link :year="$reflectionDateObj->year" :month="$reflectionDateObj->month" :day="$reflectionDateObj->day" />
                                            @endif
                                        @endif
                                    </h6>
                                </div>
                                <div class="card-body py-3">
                                    @foreach($personStory['paragraphs'] as $paragraph)
                                        <p class="mb-2">{!! $paragraph !!}</p>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                        
                        {{-- Show story for the user at the reflection date (only if reflection is not before birth) --}}
                        @if(!$isReflectionBeforeBirth)
                            @if($userStory && !empty($userStory['paragraphs']))
                                <div class="card mb-3">
                                    <div class="card-header py-2">
                                        <h6 class="mb-0">
                                            @if(isset($duration))
                                                This is when you {{ $isReflectionAgeInPast ? 'were' : 'will be' }} {{ $duration['years'] ?? 0 }} years, {{ $duration['months'] ?? 0 }} months, and {{ $duration['days'] ?? 0 }} days old.
                                            @endif
                                        </h6>
                                    </div>
                                    <div class="card-body py-3">
                                        @foreach($userStory['paragraphs'] as $paragraph)
                                            <p class="mb-2">{!! $paragraph !!}</p>
                                        @endforeach
                                    </div>
                                </div>
                            @else
                                <div class="alert alert-info mb-3">
                                    <i class="bi bi-info-circle me-1"></i>
                                    No story available for you on this date.
                                </div>
                            @endif
                        @endif
                    @else
                        {{-- For younger people, show user's story first, then person's --}}
                        {{-- Show story for the user at the reflection date --}}
                        @if($userStory && !empty($userStory['paragraphs']))
                            <div class="card mb-3">
                                <div class="card-header py-2">
                                    <h6 class="mb-0">
                                        @if($reflectionType === 'person_younger')
                                            When you were {{ $span->getDisplayTitle() }}'s current age, it was <x-date-link :year="$reflectionDateObj->year" :month="$reflectionDateObj->month" :day="$reflectionDateObj->day" />
                                        @elseif($reflectionType === 'person_younger_dead')
                                            When you were the same age as {{ $span->getDisplayTitle() }} when they died, it was <x-date-link :year="$reflectionDateObj->year" :month="$reflectionDateObj->month" :day="$reflectionDateObj->day" />
                                        @endif
                                    </h6>
                                </div>
                                <div class="card-body py-3">
                                    @foreach($userStory['paragraphs'] as $paragraph)
                                        <p class="mb-2">{!! $paragraph !!}</p>
                                    @endforeach
                                </div>
                            </div>
                        @else
                            <div class="alert alert-info mb-3">
                                <i class="bi bi-info-circle me-1"></i>
                                No story available for you on this date.
                            </div>
                        @endif
                        
                        {{-- Show story for the person at the reflection date --}}
                        @if(!$isReflectionBeforePersonBirth && $personStory && !empty($personStory['paragraphs']))
                            <div class="card mb-3">
                                <div class="card-header py-2">
                                    <h6 class="mb-0">
                                        @if($reflectionType === 'person_younger')
                                            @php
                                                if (!$isReflectionBeforePersonBirth) {
                                                    // Calculate the person's age as of the reflection date, not their current age
                                                    $personAgeAtReflection = \App\Helpers\DateDurationCalculator::calculateDuration(
                                                        (object)['year' => $personBirthDate->year, 'month' => $personBirthDate->month, 'day' => $personBirthDate->day],
                                                        (object)['year' => $reflectionDate->year, 'month' => $reflectionDate->month, 'day' => $reflectionDate->day]
                                                    );
                                                }
                                            @endphp
                                            @if(!$isReflectionBeforePersonBirth)
                                                This is when {{ $span->getDisplayTitle() }} {{ $isReflectionAgeInPast ? 'was' : 'will be' }} {{ $personAgeAtReflection['years'] ?? 0 }} years, {{ $personAgeAtReflection['months'] ?? 0 }} months, and {{ $personAgeAtReflection['days'] ?? 0 }} days old.
                                            @else
                                                @php
                                                    // Calculate time before person's birth
                                                    $timeBeforePersonBirth = \App\Helpers\DateDurationCalculator::calculateDuration(
                                                        (object)['year' => $reflectionDate->year, 'month' => $reflectionDate->month, 'day' => $reflectionDate->day],
                                                        (object)['year' => $personBirthDate->year, 'month' => $personBirthDate->month, 'day' => $personBirthDate->day]
                                                    );
                                                @endphp
                                                This is {{ $timeBeforePersonBirth['years'] ?? 0 }} years, {{ $timeBeforePersonBirth['months'] ?? 0 }} months, and {{ $timeBeforePersonBirth['days'] ?? 0 }} days before {{ $span->getDisplayTitle() }} was born.
                                            @endif
                                        @elseif($reflectionType === 'person_younger_dead')
                                            This is when {{ $span->getDisplayTitle() }} {{ $isReflectionAgeInPast ? 'was' : 'would have been' }} {{ $personAgeAtDeath['years'] ?? 0 }} years, {{ $personAgeAtDeath['months'] ?? 0 }} months, and {{ $personAgeAtDeath['days'] ?? 0 }} days old.
                                        @endif
                                    </h6>
                                </div>
                                <div class="card-body py-3">
                                    @foreach($personStory['paragraphs'] as $paragraph)
                                        <p class="mb-2">{!! $paragraph !!}</p>
                                    @endforeach
                                </div>
                            </div>
                        @elseif(!$isReflectionBeforePersonBirth)
                            <div class="alert alert-info mb-3">
                                <i class="bi bi-info-circle me-1"></i>
                                No story available for {{ $span->getDisplayTitle() }} on this date.
                            </div>
                        @endif
                    @endif

                    {{-- Future Reflection: When user will be person's current age --}}
                    @if($canShowFutureReflection && isset($futureReflectionDateObj) && isset($futureDuration))
                        <div class="card mb-3">
                            <div class="card-header py-2">
                                <h6 class="mb-0">
                                    When you are {{ $span->getDisplayTitle() }}'s age now, it will be 
                                    <x-date-link 
                                        :year="$futureReflectionDateObj->year" 
                                        :month="$futureReflectionDateObj->month" 
                                        :day="$futureReflectionDateObj->day" />
                                </h6>
                            </div>
                            <div class="card-body py-3">
                                <p class="text-muted mb-0">
                                    This is when you'll be {{ $futureDuration['years'] ?? 0 }} years, {{ $futureDuration['months'] ?? 0 }} months, and {{ $futureDuration['days'] ?? 0 }} days old.
                                </p>
                            </div>
                        </div>
                    @endif

                    {{-- Same Age Reflection: When user was the same age as person was when user was born --}}
                    @if(isset($sameAgeReflectionDateObj) && isset($personAgeWhenUserBorn))
                        <div class="card mb-3">
                            <div class="card-header py-2">
                                <h6 class="mb-0">
                                    On 
                                    <x-date-link 
                                        :year="$effectiveSameAgeDateObj->year" 
                                        :month="$effectiveSameAgeDateObj->month" 
                                        :day="$effectiveSameAgeDateObj->day" />, 
                                    you {{ $effectiveIsSameAgeReflectionInPast ? 'were' : 'will be' }} the same age as they were when {{ $personDiedBeforeUserBirth ? 'they died' : 'you were born' }}.
                                </h6>
                            </div>
                            <div class="card-body py-3">
                                <p class="text-muted mb-0">
                                    {{ $span->getDisplayTitle() }} was {{ $sameAgeReferenceAge['years'] ?? 0 }} years, {{ $sameAgeReferenceAge['months'] ?? 0 }} months, and {{ $sameAgeReferenceAge['days'] ?? 0 }} days old when {{ $personDiedBeforeUserBirth ? 'they died' : 'you were born' }}.
                                </p>
                            </div>
                        </div>
                    @endif

                    {{-- Younger Person Reflection: When younger person will be the same age as user is now --}}
                    @if(isset($youngerPersonAtUserAgeDateObj))
                        <div class="card mb-3">
                            <div class="card-header py-2">
                                <h6 class="mb-0">
                                    On 
                                    <x-date-link 
                                        :year="$youngerPersonAtUserAgeDateObj->year" 
                                        :month="$youngerPersonAtUserAgeDateObj->month" 
                                        :day="$youngerPersonAtUserAgeDateObj->day" />, 
                                    they {{ $isYoungerPersonAtUserAgeInPast ? 'were' : 'will be' }} the same age as you now.
                                </h6>
                            </div>
                            <div class="card-body py-3">
                                <p class="text-muted mb-0">
                                    This is when you {{ $isYoungerPersonAtUserAgeInPast ? 'were' : 'will be' }} {{ $userAgeAtYoungerPersonDate['years'] ?? 0 }} years, {{ $userAgeAtYoungerPersonDate['months'] ?? 0 }} months, and {{ $userAgeAtYoungerPersonDate['days'] ?? 0 }} days old.
                                </p>
                            </div>
                        </div>
                    @endif
                </div>

            @endif
        </div>
    </div>

@endif 