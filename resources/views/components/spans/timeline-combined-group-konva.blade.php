@props(['span', 'timeTravelDate' => null, 'timelineSeed' => null, 'personalTimelineSeed' => null])

@php
    $currentUserSpanId = optional(auth()->user())->personal_span_id;
    $sliderMilestones = [];
    $viewerSpan = optional(auth()->user())->personalSpan;

    $sliderDateLabel = function ($year, $month, $day) {
        if (!$year) {
            return '';
        }
        if ($month && $day) {
            return \Carbon\Carbon::create($year, $month, $day)->format('j M Y');
        }
        if ($month) {
            return \Carbon\Carbon::create($year, $month, 1)->format('M Y');
        }

        return (string) $year;
    };

    $sliderFractionalYear = function ($year, $month, $day) {
        if (!$year) {
            return null;
        }
        if (!$month) {
            return (float) $year;
        }
        $date = \Carbon\Carbon::create($year, $month, $day ?: 1);
        $daysInYear = $date->isLeapYear() ? 366 : 365;

        return $date->year + (($date->dayOfYear - 1) / $daysInYear);
    };

    $completedYearsBetween = function ($startYear, $startMonth, $startDay, $endYear, $endMonth, $endDay) {
        if ($startMonth && $startDay && $endMonth && $endDay) {
            $duration = \App\Helpers\DateDurationCalculator::calculateDuration(
                (object) ['year' => $startYear, 'month' => $startMonth, 'day' => $startDay],
                (object) ['year' => $endYear, 'month' => $endMonth, 'day' => $endDay]
            );
            if ($duration) {
                return $duration['years'];
            }
        }

        return (int) $endYear - (int) $startYear;
    };

    $subjectIsPointEvent = $span
        && $span->type_id === 'event'
        && $span->hasIdenticalStartAndEndDates();
    $subjectIsJourney = $span && $span->type_id === 'journey';
    $subjectIsPointJourney = $subjectIsJourney && $span->hasIdenticalStartAndEndDates();
    $subjectIsPointSpan = $subjectIsPointEvent || $subjectIsPointJourney;

    if ($span && $span->start_year) {
        if ($subjectIsPointSpan) {
            $sliderMilestones[] = [
                'id' => $subjectIsPointJourney ? 'subject_journey' : 'subject_event',
                'absolute' => $sliderFractionalYear($span->start_year, $span->start_month, $span->start_day),
                'relative' => 0,
                'absoluteYear' => (int) $span->start_year,
                'captionAbsolute' => $span->name,
                'captionRelative' => $span->name,
                'hint' => $subjectIsPointJourney
                    ? $span->name.' started on '.$sliderDateLabel($span->start_year, $span->start_month, $span->start_day)
                    : $span->name.' happened on '.$sliderDateLabel($span->start_year, $span->start_month, $span->start_day),
            ];
        } else {
            $sliderMilestones[] = [
                'id' => 'subject_birth',
                'absolute' => $sliderFractionalYear($span->start_year, $span->start_month, $span->start_day),
                'relative' => 0,
                'absoluteYear' => (int) $span->start_year,
                'captionAbsolute' => $subjectIsJourney ? 'Started' : 'Born',
                'captionRelative' => (string) $span->start_year,
                'hint' => $subjectIsJourney
                    ? $span->name.' started on '.$sliderDateLabel($span->start_year, $span->start_month, $span->start_day)
                    : $span->name.' was born on '.$sliderDateLabel($span->start_year, $span->start_month, $span->start_day),
            ];
        }
    }

    if ($span && $span->end_year && $span->start_year && ! $subjectIsPointSpan) {
        $subjectEnd = $span->getExpandedEndDate();
        if ($subjectEnd && $subjectEnd->lte(now())) {
            $sliderMilestones[] = [
                'id' => 'subject_death',
                'absolute' => $sliderFractionalYear($span->end_year, $span->end_month, $span->end_day),
                'relative' => $completedYearsBetween(
                    $span->start_year,
                    $span->start_month,
                    $span->start_day,
                    $span->end_year,
                    $span->end_month,
                    $span->end_day
                ),
                'absoluteYear' => (int) $span->end_year,
                'captionAbsolute' => $subjectIsJourney ? 'Ended' : 'Died',
                'captionRelative' => (string) $span->end_year,
                'hint' => $subjectIsJourney
                    ? $span->name.' ended on '.$sliderDateLabel($span->end_year, $span->end_month, $span->end_day)
                    : $span->name.' died on '.$sliderDateLabel($span->end_year, $span->end_month, $span->end_day),
            ];
        }
    }

    if ($viewerSpan && $span && $viewerSpan->id !== $span->id && $viewerSpan->start_year) {
        $viewerBirthAge = $span->start_year
            ? $completedYearsBetween(
                $span->start_year,
                $span->start_month,
                $span->start_day,
                $viewerSpan->start_year,
                $viewerSpan->start_month,
                $viewerSpan->start_day
            )
            : null;

        $sliderMilestones[] = [
            'id' => 'viewer_birth',
            'absolute' => $sliderFractionalYear($viewerSpan->start_year, $viewerSpan->start_month, $viewerSpan->start_day),
            'relative' => $viewerBirthAge,
            'absoluteYear' => (int) $viewerSpan->start_year,
            'captionAbsolute' => 'Your birth',
            'captionRelative' => (string) $viewerSpan->start_year,
            'hint' => 'You were born on '.$sliderDateLabel($viewerSpan->start_year, $viewerSpan->start_month, $viewerSpan->start_day),
        ];

        $viewerBirth = $viewerSpan->getExpandedStartDate();
        $subjectBirth = $span->start_year ? $span->getExpandedStartDate() : null;
        $today = now();
        $viewerAge = $viewerBirth
            ? \App\Helpers\DateDurationCalculator::calculateDuration(
                (object) ['year' => $viewerBirth->year, 'month' => $viewerBirth->month, 'day' => $viewerBirth->day],
                (object) ['year' => $today->year, 'month' => $today->month, 'day' => $today->day]
            )
            : null;

        if ($viewerAge && $subjectBirth) {
            $whenSubjectWasViewerAge = $subjectBirth->copy()
                ->addYears($viewerAge['years'])
                ->addMonths($viewerAge['months'])
                ->addDays($viewerAge['days']);
            $subjectEnd = $span->getExpandedEndDate();
            $subjectReachedViewerAge = !$subjectEnd || $whenSubjectWasViewerAge->lte($subjectEnd);

            if ($subjectReachedViewerAge) {
                $daysInYear = $whenSubjectWasViewerAge->isLeapYear() ? 366 : 365;
                $sliderMilestones[] = [
                    'id' => 'subject_at_viewer_age',
                    'absolute' => $whenSubjectWasViewerAge->year + (($whenSubjectWasViewerAge->dayOfYear - 1) / $daysInYear),
                    'relative' => $today->year - (int) $viewerSpan->start_year,
                    'absoluteYear' => $whenSubjectWasViewerAge->year,
                    'captionAbsolute' => 'Age '.$viewerAge['years'],
                    'captionRelative' => (string) $whenSubjectWasViewerAge->year,
                    'hint' => $span->name.' was your age on '.$whenSubjectWasViewerAge->format('j M Y'),
                ];
            }
        }

        $milestoneAlreadyAt = function ($fractionalYear) use (&$sliderMilestones) {
            foreach ($sliderMilestones as $existing) {
                if ($existing['absolute'] !== null && abs($existing['absolute'] - $fractionalYear) < 0.02) {
                    return true;
                }
            }

            return false;
        };

        $pushViewerAgeMilestone = function ($id, $date, $ageYears, $hint) use (&$sliderMilestones, $sliderFractionalYear, $milestoneAlreadyAt) {
            if (!$date || $ageYears === null) {
                return;
            }
            $fractionalYear = $sliderFractionalYear($date->year, $date->month, $date->day);
            if ($fractionalYear === null || $milestoneAlreadyAt($fractionalYear)) {
                return;
            }
            $sliderMilestones[] = [
                'id' => $id,
                'absolute' => $fractionalYear,
                'relative' => (int) $ageYears,
                'absoluteYear' => (int) $date->year,
                'captionAbsolute' => 'You at '.$ageYears,
                'captionRelative' => (string) $date->year,
                'hint' => $hint,
            ];
        };

        if ($viewerBirth && $subjectBirth) {
            $subjectEnd = $span->end_year ? $span->getExpandedEndDate() : null;
            $subjectIsAlive = !$subjectEnd || $subjectEnd->gt($today);
            $dateParts = function ($date) {
                return (object) ['year' => $date->year, 'month' => $date->month, 'day' => $date->day];
            };

            if ($subjectIsAlive) {
                $subjectAgeNow = \App\Helpers\DateDurationCalculator::calculateDuration(
                    $dateParts($subjectBirth),
                    $dateParts($today)
                );
                if ($subjectAgeNow) {
                    $whenViewerAtSubjectAge = $viewerBirth->copy()
                        ->addYears($subjectAgeNow['years'])
                        ->addMonths($subjectAgeNow['months'])
                        ->addDays($subjectAgeNow['days']);
                    $viewerAgeVerb = $whenViewerAtSubjectAge->lte($today) ? 'were' : 'will be';
                    $pushViewerAgeMilestone(
                        'viewer_at_subject_age',
                        $whenViewerAtSubjectAge,
                        $subjectAgeNow['years'],
                        'On '.$whenViewerAtSubjectAge->format('j M Y').' you '.$viewerAgeVerb.' '.$span->name.'\'s current age'
                    );
                }
            }

            $subjectAliveWhenViewerBorn = !$subjectEnd || $subjectEnd->gte($viewerBirth);
            if ($subjectBirth->lt($viewerBirth) && $subjectAliveWhenViewerBorn) {
                $subjectAgeAtViewerBirth = \App\Helpers\DateDurationCalculator::calculateDuration(
                    $dateParts($subjectBirth),
                    $dateParts($viewerBirth)
                );
                if ($subjectAgeAtViewerBirth) {
                    $whenViewerMatchesBirthAge = $viewerBirth->copy()
                        ->addYears($subjectAgeAtViewerBirth['years'])
                        ->addMonths($subjectAgeAtViewerBirth['months'])
                        ->addDays($subjectAgeAtViewerBirth['days']);
                    $birthAgeVerb = $whenViewerMatchesBirthAge->lte($today) ? 'were' : 'will be';
                    $pushViewerAgeMilestone(
                        'viewer_at_subject_birth_age',
                        $whenViewerMatchesBirthAge,
                        $subjectAgeAtViewerBirth['years'],
                        'On '.$whenViewerMatchesBirthAge->format('j M Y').' you '.$birthAgeVerb.' the age '.$span->name.' was when you were born'
                    );
                }
            }

            if ($subjectEnd && $subjectEnd->lte($today)) {
                $subjectAgeAtDeath = \App\Helpers\DateDurationCalculator::calculateDuration(
                    $dateParts($subjectBirth),
                    $dateParts($subjectEnd)
                );
                if ($subjectAgeAtDeath) {
                    $whenViewerAtDeathAge = $viewerBirth->copy()
                        ->addYears($subjectAgeAtDeath['years'])
                        ->addMonths($subjectAgeAtDeath['months'])
                        ->addDays($subjectAgeAtDeath['days']);
                    $deathAgeVerb = $whenViewerAtDeathAge->lte($today) ? 'were' : 'will be';
                    $pushViewerAgeMilestone(
                        'viewer_at_subject_death_age',
                        $whenViewerAtDeathAge,
                        $subjectAgeAtDeath['years'],
                        'On '.$whenViewerAtDeathAge->format('j M Y').' you '.$deathAgeVerb.' the age '.$span->name.' was when '.($subjectIsJourney ? 'it ended' : 'they died')
                    );
                }
            }
        }
    }
@endphp

<div class="card timeline-combined-group-konva-card bg-primary-subtle" data-span-id="{{ $span->id }}" data-tour="span-timeline">
    @if($timelineSeed)
        <script type="application/json" id="timeline-seed-{{ $span->id }}">@json($timelineSeed)</script>
    @endif
    @if($personalTimelineSeed && isset($personalTimelineSeed['span']['span']['id']) && $personalTimelineSeed['span']['span']['id'] !== $span->id)
        <script type="application/json" id="timeline-seed-{{ $personalTimelineSeed['span']['span']['id'] }}">@json($personalTimelineSeed)</script>
    @endif
    <div class="card-header d-flex justify-content-between align-items-center bg-primary-subtle">
        <h5 class="card-title mb-0">
            <i class="bi bi-person-lines-fill me-2"></i>
            Timeline
        </h5>
        <div class="d-flex gap-2 align-items-center">
            <a href="{{ route('spans.all-connections', $span) }}" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-clock-history me-1"></i>
                Overview
            </a>
            <div class="btn-group btn-group-sm" role="group">
                <input type="radio" class="btn-check" name="timeline-mode-{{ $span->id }}" id="absolute-mode-{{ $span->id }}" value="absolute" checked>
                <label class="btn btn-outline-primary" for="absolute-mode-{{ $span->id }}">
                    Absolute
                </label>
                <input type="radio" class="btn-check" name="timeline-mode-{{ $span->id }}" id="relative-mode-{{ $span->id }}" value="relative">
                <label class="btn btn-outline-primary" for="relative-mode-{{ $span->id }}">
                    Relative
                </label>
            </div>
        </div>
    </div>
    <div class="card-body">
        <div class="d-flex">
            <div id="timeline-combined-container-{{ $span->id }}" style="height: 60px; flex: 1; cursor: crosshair; position: relative; overflow: hidden; transition: height 0.3s cubic-bezier(.4,0,.2,1);">
                <div id="timeline-combined-spinner-{{ $span->id }}" class="d-flex justify-content-center align-items-center h-100" style="position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255,255,255,0.7); z-index: 10;">
                    <div class="spinner-border text-secondary" role="status" style="width: 2rem; height: 2rem;">
                        <span class="visually-hidden">Loading...</span>
                    </div>
                </div>
                <!-- Konva timeline will be rendered here -->
            </div>
            <div id="timeline-swimlane-panel-{{ $span->id }}" class="timeline-swimlane-panel ms-2">
                <div id="timeline-hidden-swimlanes-{{ $span->id }}" class="swimlane-panel-body">
                </div>
            </div>
        </div>
    </div>
</div>

@push('styles')
<style>
    .timeline-combined-group-konva-card .timeline-legend .d-flex {
        flex-wrap: wrap;
    }
    
    .timeline-swimlane-panel {
        width: 180px;
        min-width: 180px;
        border-left: 1px solid #dee2e6;
        padding-left: 0.5rem;
        max-height: 400px;
        overflow-y: auto;
    }

    .swimlane-panel-section {
        margin-top: 0.65rem;
    }
    
    .swimlane-panel-body {
        display: flex;
        flex-direction: column;
        gap: 0.25rem;
    }
    
    .swimlane-visible-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.25rem;
        padding: 0.15rem 0.4rem;
        font-size: 0.7rem;
        background-color: #e9ecef;
        border-radius: 0.25rem;
        cursor: default;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        max-width: 100%;
    }
    
    .swimlane-visible-badge.current-span {
        background-color: #e3f2fd;
        border: 1px solid #90caf9;
    }
    
    .swimlane-visible-badge .remove-swimlane {
        cursor: pointer;
        opacity: 0.6;
        transition: opacity 0.15s;
        flex-shrink: 0;
    }
    
    .swimlane-visible-badge .remove-swimlane:hover {
        opacity: 1;
        color: #dc3545;
    }
    
    .swimlane-hidden-btn {
        display: block;
        width: 100%;
        text-align: left;
        padding: 0.2rem 0.4rem;
        font-size: 0.7rem;
        border: 1px solid #dee2e6;
        background-color: #f8f9fa;
        border-radius: 0.25rem;
        cursor: pointer;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        transition: background-color 0.15s, border-color 0.15s;
    }
    
    .swimlane-hidden-btn:hover {
        background-color: #e9ecef;
        border-color: #adb5bd;
    }
    
    .swimlane-hidden-btn i {
        margin-right: 0.25rem;
        color: #6c757d;
    }
</style>
@endpush

@push('scripts')
    @once
        <script src="https://unpkg.com/konva@9/konva.min.js"></script>
    @endonce
    <script>
    (function() {
        var spanId = '{{ $span->id }}';
        var spanIdSafe = '{{ str_replace('-', '_', $span->id) }}';
        var currentUserSpanId = '{{ $currentUserSpanId }}';
        var timeTravelDate = @json($timeTravelDate);
        var serverToday = @json(['year' => now()->year, 'month' => now()->month, 'day' => now()->day]);
        var spanName = @json($span->name ?? 'Unknown');
        var currentSpanTypeId = @json($span->type_id);
        var sliderMilestones = @json($sliderMilestones);

        var tooltipLocked = false;
        var tooltipMask = null;
        var tooltipEscapeListener = null;
        var unlockListener = null;
        var connectionTypeFilters = {};
        var currentTimelineData = null;
        var currentSpan = null;
        var currentUserSpanIdStored = null;
        var currentMode = 'absolute';
        var stage = null;
        var $tooltip = null;
        var optionalLanes = [
            { id: 'events', name: 'Events' },
            { id: 'prime_ministers', name: 'Prime Ministers' },
            { id: 'presidents', name: 'US Presidents' }
        ];
        var enabledOptionalLanes = {};
        var suggestedBands = [];
        var bandLoadsInFlight = {};
        var eventsOverlayCache = {};
        var eventsOverlayDebounceTimer = null;
        var pmOverlayCache = {};
        var pmOverlayDebounceTimer = null;
        var presidentOverlayCache = {};
        var presidentOverlayDebounceTimer = null;
        var renderGeneration = 0;
        var currentContextOverlayActivities = [];
        var currentTooltipTimelineOrder = [];
        var contextOverlayBarColour = '#4f86c6';
        var hiddenSwimlanes = {}; // Track hidden swimlanes by id
        var lanePreferences = readLanePreferences();
        var nowScrubValue = null;
        var nowScrubMode = null;
        var nowScrubberBandHeight = 56;
        function isWorkMilestone(milestone) {
            return milestone && (milestone.kind === 'created' || milestone.kind === 'appeared');
        }

        var createdCaptionReserve = (sliderMilestones || []).some(isWorkMilestone) ? 56 : 0;
        var nowScrubDocPointerUp = null;
        var renderedTimelineWidth = null;
        var timelineResizeTimer = null;
        var activeScrubTween = null;

        function stopScrubAnimation() {
            var tween = activeScrubTween;
            activeScrubTween = null;
            if (tween) tween.destroy();
        }

        function fetchJsonOrFallback(url, fallback) {
            return $.ajax({
                url: url,
                dataType: 'json'
            }).then(function(data) {
                return data;
            }, function() {
                return fallback;
            });
        }

        function loadTimelineSeedFor(id) {
            var raw = $('#timeline-seed-' + id).text();
            if (!raw) {
                return null;
            }
            try {
                return JSON.parse(raw);
            } catch (e) {
                return null;
            }
        }

        function loadTimelineSeed() {
            return loadTimelineSeedFor(spanId);
        }

        function swimlaneFromSeed(seed, id, name, isCurrentUser) {
            if (!seed || !seed.span || !seed.span.span) {
                return null;
            }

            var duringConnections = (seed.during_connections && seed.during_connections.connections) || [];
            (seed.span.connections || []).forEach(function(connection) {
                if (connection.nested_connections) {
                    duringConnections = duringConnections.concat(connection.nested_connections);
                }
            });

            return {
                id: id,
                name: name,
                timeline: { span: seed.span.span, connections: seed.span.connections || [] },
                duringConnections: duringConnections,
                isCurrentSpan: false,
                isCurrentUser: !!isCurrentUser
            };
        }

        function loadCurrentSpanTimelinePayloads() {
            var seed = loadTimelineSeed();
            var spanFallback = { span: { id: spanId, name: spanName, start_year: null, end_year: null }, connections: [] };
            var connectionsFallback = { span: { id: spanId, name: spanName, start_year: null, end_year: null }, connections: [] };

            if (seed && seed.span && seed.object_connections && seed.subject_connections && seed.during_connections) {
                return $.Deferred().resolve([
                    seed.span,
                    seed.object_connections,
                    seed.subject_connections,
                    seed.during_connections
                ]).promise();
            }

            return $.when(
                fetchJsonOrFallback('/api/spans/' + spanId, spanFallback),
                fetchJsonOrFallback('/api/spans/' + spanId + '/object-connections', connectionsFallback),
                fetchJsonOrFallback('/api/spans/' + spanId + '/subject-connections', connectionsFallback),
                fetchJsonOrFallback('/api/spans/' + spanId + '/during-connections', connectionsFallback)
            ).then(function(spanResult, objectResult, subjectResult, duringResult) {
                return [spanResult, objectResult, subjectResult, duringResult];
            });
        }

        function filterConnectionsDeep(connections) {
            return (connections || []).filter(function(conn) {
                if (conn.target_type === 'connection') return false;
                if (conn.target_type === 'note') return false;
                if (conn.target_type === 'thing' && conn.target_metadata && (conn.target_metadata.subtype === 'photo' || conn.target_metadata.subtype === 'set' || conn.target_metadata.subtype === 'tweet')) return false;
                if (conn.type_id === 'family') return false;
                return true;
            }).map(function(conn) {
                if (Array.isArray(conn.nested_connections)) {
                    return Object.assign({}, conn, { nested_connections: filterConnectionsDeep(conn.nested_connections) });
                }
                return conn;
            });
        }

        function shouldShowConnection(typeId) {
            var filterState = connectionTypeFilters[typeId];
            if (!filterState) return true;
            if (filterState === 'hidden') return false;
            if (filterState === 'isolated') {
                var isolatedTypes = Object.keys(connectionTypeFilters).filter(function(k) { return connectionTypeFilters[k] === 'isolated'; });
                return isolatedTypes.length === 0 ? true : isolatedTypes.indexOf(typeId) >= 0;
            }
            return true;
        }

        function getConnectionColor(typeId) {
            var cssColor = getComputedStyle(document.documentElement).getPropertyValue('--connection-' + typeId + '-color');
            if (cssColor && cssColor.trim() !== '') return cssColor.trim();
            var fallbackColors = {
                'residence': '#007bff', 'employment': '#28a745', 'education': '#ffc107', 'membership': '#dc3545',
                'family': '#6f42c1', 'relationship': '#fd7e14', 'travel': '#20c997', 'participation': '#e83e8c',
                'ownership': '#6c757d', 'created': '#17a2b8', 'features': '#17a2b8', 'contains': '#6610f2', 'has_role': '#fd7e14',
                'at_organisation': '#20c997', 'life': '#000000', 'event': '#17596d', 'journey': '#0e7490'
            };
            return fallbackColors[typeId] || '#6c757d';
        }

        function timelineSpanTypeId(timeline, timelineSpan) {
            if (timelineSpan && timelineSpan.type_id) return timelineSpan.type_id;
            if (timeline && timeline.isCurrentSpan) return currentSpanTypeId;
            return null;
        }

        function lifeBarAppearance(timeline, timelineSpan, hasConnections) {
            var spanTypeId = timelineSpanTypeId(timeline, timelineSpan);
            if (spanTypeId === 'event' || spanTypeId === 'journey') {
                var spanColour = getConnectionColor(spanTypeId);
                return {
                    fill: spanColour,
                    stroke: spanColour,
                    strokeWidth: 1,
                    opacity: 0.95,
                    minWidth: 3
                };
            }

            return {
                fill: '#000000',
                stroke: 'white',
                strokeWidth: hasConnections ? 2 : 3,
                opacity: hasConnections ? 0.3 : 0.7,
                minWidth: 2
            };
        }

        function fractionalYear(year, month, day) {
            var utc = Date.UTC(year, (month || 1) - 1, day || 1);
            var start = Date.UTC(year, 0, 1);
            var index = Math.round((utc - start) / 86400000);
            var leap = (year % 4 === 0 && year % 100 !== 0) || (year % 400 === 0);
            var length = leap ? 366 : 365;
            return year + (index / length);
        }

        function fractionalYearToEnd(year, month, day) {
            if (!year) return null;
            if (!month) return fractionalYear(year, 12, 31);
            if (!day) {
                var lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
                return fractionalYear(year, month, lastDay);
            }
            return fractionalYear(year, month, day);
        }

        function sameCalendarDate(startYear, startMonth, startDay, endYear, endMonth, endDay) {
            return !!startYear && !!endYear
                && Number(startYear) === Number(endYear)
                && Number(startMonth || 0) === Number(endMonth || 0)
                && Number(startDay || 0) === Number(endDay || 0);
        }

        function isPointEventSpan(timeline, timelineSpan) {
            return timelineSpanTypeId(timeline, timelineSpan) === 'event'
                && sameCalendarDate(
                    timelineSpan.start_year,
                    timelineSpan.start_month,
                    timelineSpan.start_day,
                    timelineSpan.end_year,
                    timelineSpan.end_month,
                    timelineSpan.end_day
                )
                && timelineSpan.start_month
                && timelineSpan.start_day;
        }

        function isPointConnection(connection) {
            if (!connection || !connection.start_year) return false;
            if (connection.type_id === 'ended' || connection.type_id === 'started') return true;
            return sameCalendarDate(
                connection.start_year,
                connection.start_month,
                connection.start_day,
                connection.end_year,
                connection.end_month,
                connection.end_day
            ) && connection.start_month && connection.start_day;
        }

        function spanStartValue(span, mode) {
            if (!span || !span.start_year) return null;
            if (mode === 'absolute') {
                return fractionalYear(span.start_year, span.start_month, span.start_day);
            }
            return 0;
        }

        function spanEndValue(span, mode) {
            if (!span || !span.start_year) return null;
            var endAbsolute = span.end_year
                ? fractionalYearToEnd(span.end_year, span.end_month, span.end_day)
                : calendarTodayValue();
            if (mode === 'absolute') return endAbsolute;
            return endAbsolute - fractionalYear(span.start_year, span.start_month, span.start_day);
        }

        function connectionStartValue(connection, timelineSpan, mode) {
            var startAbsolute = fractionalYear(connection.start_year, connection.start_month, connection.start_day);
            if (mode === 'absolute') return startAbsolute;
            return startAbsolute - fractionalYear(timelineSpan.start_year, timelineSpan.start_month, timelineSpan.start_day);
        }

        function connectionEndValue(connection, timelineSpan, mode) {
            var endAbsolute = connection.end_year
                ? fractionalYearToEnd(connection.end_year, connection.end_month, connection.end_day)
                : calendarTodayValue();
            if (mode === 'absolute') return endAbsolute;
            return endAbsolute - fractionalYear(timelineSpan.start_year, timelineSpan.start_month, timelineSpan.start_day);
        }

        function calendarTodayValue() {
            if (timeTravelDate) {
                var travelled = new Date(timeTravelDate);
                if (!isNaN(travelled.getTime())) {
                    return fractionalYear(travelled.getFullYear(), travelled.getMonth() + 1, travelled.getDate());
                }
            }
            return fractionalYear(serverToday.year, serverToday.month, serverToday.day);
        }

        var createdMilestoneExcludedTypes = { set: true, note: true };
        var createdMilestoneExcludedSubtypes = { photo: true, set: true, tweet: true };
        var createdMilestoneLeadRank = { album: 0, book: 0, film: 0, novel: 0 };
        var laneMilestoneContributors = [createdMilestonesForLane];

        function formatMilestoneDate(year, month, day) {
            var monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            if (!year) return '';
            if (month && day) return day + ' ' + monthNames[month - 1] + ' ' + year;
            if (month) return monthNames[month - 1] + ' ' + year;
            return String(year);
        }

        function pointWorkKind(connection) {
            if (!connection || !connection.start_year) return null;
            var subtype = connection.target_metadata && connection.target_metadata.subtype;
            if (createdMilestoneExcludedTypes[connection.target_type] || createdMilestoneExcludedSubtypes[subtype]) return null;
            if (connection.type_id === 'created') return 'created';
            if (connection.type_id === 'features' && subtype === 'film') return 'appeared';
            return null;
        }

        function createdMilestonesForLane(timeline) {
            var span = timeline.timeline && timeline.timeline.span;
            var connections = (timeline.timeline && timeline.timeline.connections) || [];
            var creatorName = timeline.name || (span && span.name) || 'Someone';
            var groups = {};
            connections.forEach(function(connection) {
                var kind = pointWorkKind(connection);
                if (!kind) return;
                var key = kind + ':' + [connection.start_year, connection.start_month || 0, connection.start_day || 0].join('-');
                if (!groups[key]) groups[key] = [];
                groups[key].push(connection);
            });
            return Object.keys(groups).map(function(key) {
                var items = groups[key].slice().sort(function(left, right) {
                    var leftSubtype = (left.target_metadata && left.target_metadata.subtype) || '';
                    var rightSubtype = (right.target_metadata && right.target_metadata.subtype) || '';
                    var leftRank = createdMilestoneLeadRank[leftSubtype] == null ? 1 : createdMilestoneLeadRank[leftSubtype];
                    var rightRank = createdMilestoneLeadRank[rightSubtype] == null ? 1 : createdMilestoneLeadRank[rightSubtype];
                    if (leftRank !== rightRank) return leftRank - rightRank;
                    return String(left.target_name || '').localeCompare(String(right.target_name || ''), undefined, { sensitivity: 'base' });
                });
                var lead = items[0];
                var kind = pointWorkKind(lead) || 'created';
                var works = items.map(function(connection) {
                    return { id: connection.target_id, name: connection.target_name, state: connection.target_state };
                });
                var caption = lead.target_name || (kind === 'appeared' ? 'Film' : 'Created');
                var verb = kind === 'appeared' ? 'appeared in' : 'created';
                return {
                    id: kind + ':' + timeline.id + ':' + lead.target_id,
                    kind: kind,
                    sourceSpanId: String(timeline.id),
                    creatorName: creatorName,
                    creatorState: span && span.state,
                    creatorType: span && span.type_id,
                    creatorBirth: span && span.start_year ? {
                        year: span.start_year,
                        month: span.start_month || 1,
                        day: span.start_day || 1
                    } : null,
                    absolute: fractionalYear(lead.start_year, lead.start_month, lead.start_day),
                    relative: span && span.start_year ? (lead.start_year - span.start_year) : null,
                    absoluteYear: lead.start_year,
                    captionAbsolute: caption,
                    captionRelative: caption,
                    hint: creatorName + ' ' + verb + ' ' + works.map(function(work) { return work.name; }).join(', ') + ' on ' + formatMilestoneDate(lead.start_year, lead.start_month, lead.start_day),
                    workDate: {
                        year: lead.start_year,
                        month: lead.start_month || null,
                        day: lead.start_day || null
                    },
                    works: works
                };
            });
        }

        function milestonesForVisibleLanes(timelines) {
            var milestones = [];
            (timelines || []).forEach(function(timeline) {
                if (!timeline || !isSwimlaneVisible(timeline.id)) return;
                laneMilestoneContributors.forEach(function(contribute) {
                    (contribute(timeline) || []).forEach(function(milestone) {
                        milestones.push(milestone);
                    });
                });
            });
            return milestones;
        }

        function activeSliderMilestones(timelines) {
            var lifeMilestones = (sliderMilestones || []).filter(function(milestone) {
                return !isWorkMilestone(milestone);
            });
            return lifeMilestones.concat(milestonesForVisibleLanes(timelines));
        }

        function axisLabelValues(rangeStart, rangeEnd) {
            var span = Math.max(1, rangeEnd - rangeStart);
            var rough = span / 8;
            var magnitude = Math.pow(10, Math.floor(Math.log10(rough)));
            var residual = rough / magnitude;
            var nice = residual <= 1.5 ? 1 : residual <= 3 ? 2 : residual <= 7 ? 5 : 10;
            var step = Math.max(1, nice * magnitude);
            var first = Math.ceil((rangeStart - 1e-9) / step) * step;
            var values = [];
            for (var value = first, guard = 0; value <= rangeEnd + 1e-6 && guard < 40; value += step, guard += 1) {
                values.push(Math.round(value));
            }
            return values;
        }

        function calculateCombinedTimeRange(timelineData, currentSpan) {
            var currentYear = new Date().getFullYear();
            var start = currentSpan.start_year || 1900;
            var end = currentYear;
            timelineData.forEach(function(timeline) {
                if (timeline.roleOccupancies && timeline.roleOccupancies.length > 0) {
                    timeline.roleOccupancies.forEach(function(c) {
                        if (c.start_year && c.start_year < start) start = c.start_year;
                        if (c.end_year && c.end_year > end) end = c.end_year;
                        else if (!c.end_year && currentYear > end) end = currentYear;
                    });
                }
                if (timeline.timeline && timeline.timeline.span) {
                    var ts = timeline.timeline.span;
                    if (ts.start_year && ts.start_year < start) start = ts.start_year;
                    if (timeline.timeline.connections) {
                        timeline.timeline.connections.forEach(function(c) {
                            if (c.start_year && c.start_year < start) start = c.start_year;
                        });
                    }
                }
                if (timeline.duringConnections) {
                    timeline.duringConnections.forEach(function(c) {
                        if (c.start_year && c.start_year < start) start = c.start_year;
                    });
                }
            });
            var padding = Math.max(5, Math.floor((end - start) * 0.1));
            return { start: start - padding, end: end + padding };
        }

        function calculateRelativeTimeRange(timelineData, currentSpan) {
            var currentYear = new Date().getFullYear();
            var allAges = [];
            timelineData.forEach(function(timeline) {
                if (timeline.roleOccupancies && timeline.roleOccupancies.length > 0) {
                    var occupancies = timeline.roleOccupancies.filter(function(c) { return c.start_year; });
                    if (occupancies.length > 0) {
                        var earliestYear = Math.min.apply(null, occupancies.map(function(o) { return o.start_year; }));
                        occupancies.forEach(function(c) {
                            if (c.start_year) {
                                allAges.push(c.start_year - earliestYear);
                                if (c.end_year) allAges.push(c.end_year - earliestYear);
                                else allAges.push(currentYear - earliestYear);
                            }
                        });
                    }
                }
                if (timeline.timeline && timeline.timeline.span) {
                    var ts = timeline.timeline.span;
                    if (ts.start_year) {
                        var lifeEndAge = ts.end_year ? ts.end_year - ts.start_year : currentYear - ts.start_year;
                        allAges.push(0, lifeEndAge);
                        if (timeline.timeline.connections) {
                            timeline.timeline.connections.forEach(function(c) {
                                if (c.start_year) {
                                    allAges.push(c.start_year - ts.start_year);
                                    if (c.end_year) allAges.push(c.end_year - ts.start_year);
                                }
                            });
                        }
                        if (timeline.duringConnections) {
                            timeline.duringConnections.forEach(function(c) {
                                if (c.start_year) {
                                    allAges.push(c.start_year - ts.start_year);
                                    if (c.end_year) allAges.push(c.end_year - ts.start_year);
                                }
                            });
                        }
                    }
                }
            });
            if (allAges.length === 0) return { start: 0, end: 100 };
            var minAge = Math.min.apply(null, allAges);
            var maxAge = Math.max.apply(null, allAges);
            var padding = Math.max(2, Math.floor((maxAge - minAge) * 0.1));
            return { start: Math.max(0, minAge - padding), end: maxAge + padding };
        }

        // Unpadded content range from the non-leader swimlanes.
        // Used to clip leader overlay bars so they don't extend into timeline padding.
        function calculateMainAbsoluteContentRange(timelineData, currentSpan) {
            var currentYear = calendarTodayValue();
            var startCandidates = [];
            var endCandidates = [];

            if (currentSpan && currentSpan.start_year) {
                startCandidates.push(currentSpan.start_year);
            }

            timelineData.forEach(function(timeline) {
                var timelineSpan = timeline.timeline && timeline.timeline.span ? timeline.timeline.span : null;
                if (timelineSpan && timelineSpan.start_year) {
                    startCandidates.push(timelineSpan.start_year);
                    endCandidates.push(Math.min(currentYear, timelineSpan.end_year || currentYear));
                }

                if (timeline.timeline && timeline.timeline.connections) {
                    timeline.timeline.connections.forEach(function(connection) {
                        if (connection.start_year) {
                            startCandidates.push(connection.start_year);
                            endCandidates.push(Math.min(currentYear, connection.end_year || currentYear));
                        }
                    });
                }

                if (timeline.duringConnections) {
                    timeline.duringConnections.forEach(function(connection) {
                        if (connection.start_year) {
                            startCandidates.push(connection.start_year);
                            endCandidates.push(Math.min(currentYear, connection.end_year || currentYear));
                        }
                    });
                }

                if (timeline.roleOccupancies) {
                    timeline.roleOccupancies.forEach(function(connection) {
                        if (connection.start_year) {
                            startCandidates.push(connection.start_year);
                            endCandidates.push(Math.min(currentYear, connection.end_year || currentYear));
                        }
                    });
                }
            });

            var minStart = startCandidates.length ? Math.min.apply(null, startCandidates) : (currentSpan && currentSpan.start_year ? currentSpan.start_year : (currentYear - 100));
            var maxEnd = endCandidates.length ? Math.max.apply(null, endCandidates) : currentYear;
            maxEnd = Math.min(currentYear, maxEnd);

            if (maxEnd < minStart) {
                maxEnd = minStart;
            }

            return { start: minStart, end: maxEnd };
        }

        function findActivitiesAtTime(year, timelineData, currentTimelineName, mode) {
            var activities = [];
            // Filter to only visible swimlanes
            var visibleTimelines = timelineData.filter(function(t) {
                return isSwimlaneVisible(t.id);
            });
            if (mode === 'absolute') {
                visibleTimelines.forEach(function(timeline) {
                    if (timeline.timeline && timeline.timeline.connections) {
                        filterConnectionsDeep(timeline.timeline.connections).forEach(function(oc) {
                            var otherEnd = oc.end_year || new Date().getFullYear();
                            if (oc.start_year <= year && otherEnd >= year) {
                                activities.push({
                                    timelineName: timeline.name,
                                    type_name: oc.type_name,
                                    type_id: oc.type_id,
                                    target_name: oc.target_name,
                                    start_year: oc.start_year,
                                    end_year: oc.end_year,
                                    isCurrentSpan: timeline.isCurrentSpan,
                                    nested_connections: oc.nested_connections || [],
                                    span_id: timeline.id,
                                    span_state: timeline.timeline && timeline.timeline.span ? timeline.timeline.span.state : null,
                                    target_id: oc.target_id,
                                    target_state: oc.target_state,
                                    connection_id: oc.id || null
                                });
                            }
                        });
                    }
                });

                currentContextOverlayActivities.forEach(function(leaderActivity) {
                    var leaderEnd = leaderActivity.end_year || new Date().getFullYear();
                    if (leaderActivity.start_year <= year && leaderEnd >= year) {
                        activities.push({
                            timelineName: leaderActivity.timelineName,
                            type_name: leaderActivity.type_name,
                            type_id: leaderActivity.type_id,
                            target_name: leaderActivity.target_name,
                            start_year: leaderActivity.start_year,
                            end_year: leaderActivity.end_year,
                            isCurrentSpan: false,
                            nested_connections: [],
                            span_id: null,
                            target_id: leaderActivity.target_id,
                            target_state: leaderActivity.target_state
                        });
                    }
                });
            } else {
                visibleTimelines.forEach(function(timeline) {
                    var timelineSpan = timeline.timeline && timeline.timeline.span ? timeline.timeline.span : null;
                    var lifeEndAge = null;
                    if (timelineSpan && timelineSpan.start_year) {
                        lifeEndAge = (timelineSpan.end_year || new Date().getFullYear()) - timelineSpan.start_year;
                    }
                    var alive = lifeEndAge !== null && year >= 0 && year <= lifeEndAge;
                    if (lifeEndAge !== null) {
                        activities.push({
                            timelineName: timeline.name,
                            type_name: 'Life span',
                            type_id: 'life-span',
                            target_name: '',
                            start_age: 0,
                            end_age: lifeEndAge,
                            isCurrentSpan: timeline.isCurrentSpan,
                            isLifeSpan: true,
                            alive: alive,
                            span_id: timeline.id,
                            span_state: timelineSpan && timelineSpan.state,
                            target_id: null
                        });
                    }
                    if (timeline.timeline && timeline.timeline.connections && timelineSpan && timelineSpan.start_year) {
                        filterConnectionsDeep(timeline.timeline.connections).forEach(function(oc) {
                            var otherStart = oc.start_year - timelineSpan.start_year;
                            var otherEnd = oc.end_year ? oc.end_year - timelineSpan.start_year : new Date().getFullYear() - timelineSpan.start_year;
                            if (otherStart <= year && otherEnd >= year) {
                                activities.push({
                                    timelineName: timeline.name,
                                    type_name: oc.type_name,
                                    type_id: oc.type_id,
                                    target_name: oc.target_name,
                                    start_year: oc.start_year,
                                    end_year: oc.end_year,
                                    start_age: otherStart,
                                    end_age: otherEnd,
                                    isCurrentSpan: timeline.isCurrentSpan,
                                    nested_connections: oc.nested_connections || [],
                                    span_id: timeline.id,
                                    span_state: timelineSpan && timelineSpan.state,
                                    target_id: oc.target_id,
                                    target_state: oc.target_state,
                                    connection_id: oc.id || null
                                });
                            }
                        });
                    }
                    if (lifeEndAge === null) {
                        activities.push({ timelineName: timeline.name, notAlive: true, isCurrentSpan: timeline.isCurrentSpan, span_id: timeline.id, span_state: timelineSpan && timelineSpan.state, target_id: null });
                    } else if (!alive) {
                        activities.push({ timelineName: timeline.name, notAlive: true, isCurrentSpan: timeline.isCurrentSpan, span_id: timeline.id, span_state: timelineSpan && timelineSpan.state, target_id: null });
                    } else if (!activities.some(function(a) { return a.timelineName === timeline.name && !a.isLifeSpan && !a.notAlive; })) {
                        activities.push({ timelineName: timeline.name, noActivity: true, isCurrentSpan: timeline.isCurrentSpan, span_id: timeline.id, span_state: timelineSpan && timelineSpan.state, target_id: null });
                    }
                });
            }
            return activities.sort(function(a, b) {
                var ai = currentTooltipTimelineOrder.indexOf(a.timelineName);
                var bi = currentTooltipTimelineOrder.indexOf(b.timelineName);
                if (ai === -1) ai = 9999;
                if (bi === -1) bi = 9999;
                return ai - bi;
            });
        }

        function emphasiseSpanShape(shape) {
            if (!shape || shape.getAttr('spanEmphasised')) return;
            shape.setAttr('spanBaseOpacity', shape.opacity());
            shape.opacity(1);
            shape.setAttr('spanEmphasised', true);
            var layer = shape.getLayer();
            if (layer) layer.batchDraw();
        }

        function restoreSpanShape(shape) {
            if (!shape || !shape.getAttr('spanEmphasised')) return;
            var baseOpacity = shape.getAttr('spanBaseOpacity');
            if (typeof baseOpacity === 'number') shape.opacity(baseOpacity);
            shape.setAttr('spanEmphasised', false);
            var layer = shape.getLayer();
            if (layer) layer.batchDraw();
        }

        function hoveredSpanInlineStyle() {
            return 'font-weight: 700; color: #fff; background: rgba(255,255,255,0.22); box-shadow: inset 3px 0 0 #ffd666; border-radius: 2px; padding: 1px 4px 1px 6px;';
        }

        function sameSpanId(left, right) {
            if (left == null || right == null || left === '' || right === '') return false;
            return String(left) === String(right);
        }

        function highlightFromConnection(connection, timelineName) {
            if (!connection) return null;
            return {
                connectionId: connection.id || null,
                timelineName: timelineName || null,
                typeId: connection.type_id || null,
                targetId: connection.target_id || null,
                startYear: connection.start_year
            };
        }

        function activityIsHighlighted(activity, highlight) {
            if (!highlight || !activity || activity.notAlive || activity.noActivity || activity.isLifeSpan) return false;
            if (highlight.connectionId) {
                return sameSpanId(activity.connection_id, highlight.connectionId);
            }
            return activity.timelineName === highlight.timelineName
                && activity.type_id === highlight.typeId
                && sameSpanId(activity.target_id, highlight.targetId)
                && Number(activity.start_year) === Number(highlight.startYear);
        }

        function nestedIsHighlighted(nestedConnection, highlight) {
            if (!highlight || !nestedConnection) return false;
            if (highlight.connectionId) {
                return sameSpanId(nestedConnection.id, highlight.connectionId);
            }
            return nestedConnection.type_id === highlight.typeId
                && sameSpanId(nestedConnection.target_id, highlight.targetId)
                && Number(nestedConnection.start_year) === Number(highlight.startYear);
        }

        function groupContainsHighlight(acts, highlight) {
            if (!highlight) return false;
            return acts.some(function(activity) {
                if (activityIsHighlighted(activity, highlight)) return true;
                return (activity.nested_connections || []).some(function(nestedConnection) {
                    return nestedIsHighlighted(nestedConnection, highlight);
                });
            });
        }

        function spanLink(spanId, label, state) {
            if (!tooltipLocked || !spanId || !label) return label || '';
            var linkClass = window.lifespanSpanLinkClass
                ? window.lifespanSpanLinkClass(state, 'text-decoration-underline')
                : 'text-decoration-underline';
            return '<a href="/spans/' + spanId + '" class="' + linkClass + '">' + label + '</a>';
        }

        function formatActivitiesWithDividers(activities, mode, hoverYear, highlight) {
            if (!activities.length) return '';
            var grouped = {};
            activities.forEach(function(a) {
                if (!grouped[a.timelineName]) grouped[a.timelineName] = [];
                grouped[a.timelineName].push(a);
            });
            var html = '';
            Object.keys(grouped).forEach(function(timelineName, idx) {
                if (idx > 0) html += '<hr style="margin: 4px 0; border: none; border-top: 1px solid white;">';
                var acts = grouped[timelineName];
                var groupHasHover = !!(highlight && groupContainsHighlight(acts, highlight));
                var groupStyle = (highlight && !groupHasHover) ? ' style="opacity: 0.5;"' : '';
                var firstAct = acts.find(function(a) { return a.span_id; });
                var nameHtml = (firstAct && firstAct.span_id) ? spanLink(firstAct.span_id, timelineName, firstAct.span_state) : timelineName;
                html += '<div' + groupStyle + '><strong>' + nameHtml + '</strong>';
                acts.forEach(function(activity) {
                    function rowStyle(isMatch, extra) {
                        var style = extra || '';
                        if (!highlight) return style;
                        if (isMatch) return style + ' ' + hoveredSpanInlineStyle();
                        if (groupHasHover) return style + ' opacity: 0.5;';
                        return style;
                    }
                    if (activity.notAlive) {
                        html += '<div style="' + rowStyle(false, 'color:#aaa; margin-left: 1.5em;') + '">Not alive at this age</div>';
                    } else if (activity.noActivity) {
                        html += '<div style="' + rowStyle(false, 'color:#aaa; margin-left: 1.5em;') + '">No span at this age</div>';
                    } else if (activity.isLifeSpan && mode === 'absolute') {
                        var endD = (activity.end_year == null) ? 'now' : activity.end_year;
                        html += '<div style="' + rowStyle(false, 'margin-left: 1.5em;') + '">• <strong>Life span</strong> (' + activity.start_year + ' - ' + endD + ')</div>';
                    } else {
                        var timeInfo = '';
                        if (mode === 'absolute') {
                            var endD = (activity.end_year == null) ? 'now' : activity.end_year;
                            timeInfo = ' (' + activity.start_year + ' - ' + endD + ')';
                        } else if (typeof activity.start_age !== 'undefined' && typeof activity.end_age !== 'undefined') {
                            var endD = (activity.end_age == null) ? 'now' : activity.end_age;
                            timeInfo = ' (Age ' + activity.start_age + ' - ' + endD + ')';
                        }
                        var targetHtml = spanLink(activity.target_id, activity.target_name, activity.target_state);
                        var isContextLane = activity.timelineName === 'Events' || activity.timelineName === 'Prime Ministers' || activity.timelineName === 'US Presidents';
                        var line = isContextLane
                            ? ('- ' + targetHtml + timeInfo)
                            : ('- ' + activity.type_name + ' ' + targetHtml + timeInfo);
                        html += '<div style="' + rowStyle(activityIsHighlighted(activity, highlight), 'margin-left: 1.5em;') + '">' + line + '</div>';
                    }
                    if (activity.nested_connections && activity.nested_connections.length > 0 && hoverYear != null) {
                        activity.nested_connections.forEach(function(nc) {
                            var nEnd = nc.end_year || new Date().getFullYear();
                            if (nc.start_year <= hoverYear && nEnd >= hoverYear) {
                                var ncColor = getConnectionColor(nc.type_id);
                                var nestedMatch = nestedIsHighlighted(nc, highlight);
                                var nestedTarget = spanLink(nc.target_id, nc.target_name, nc.target_state);
                                html += '<div style="' + rowStyle(nestedMatch, 'margin-left: 3em; color: ' + ncColor + ';') + '">└─ ' + nc.type_name + ' ' + nestedTarget + '</div>';
                            }
                        });
                    }
                });
                html += '</div>';
            });
            return html;
        }

        function showTooltipContent(event, connections, timelineName, isCurrentSpan, hoverYear, mode, isDuring) {
            var tooltipContent = '';
            if (mode === 'relative') {
                tooltipContent = '<strong>At age ' + hoverYear + '</strong>';
            } else {
                tooltipContent = '<strong>In ' + hoverYear + '</strong>';
            }
            var highlight = (connections && connections.length > 0)
                ? highlightFromConnection(connections[0], timelineName)
                : null;
            var concurrentActivities = findActivitiesAtTime(hoverYear, currentTimelineData, timelineName, mode);
            if (concurrentActivities.length > 0) {
                tooltipContent += '<br/><br/>' + formatActivitiesWithDividers(concurrentActivities, mode, hoverYear, highlight);
            }
            return tooltipContent;
        }

        function showTooltip(html, evt) {
            if (!$tooltip || !evt) return;
            var pageX = evt.pageX || (evt.clientX + (window.scrollX || document.documentElement.scrollLeft));
            var pageY = evt.pageY || (evt.clientY + (window.scrollY || document.documentElement.scrollTop));
            $tooltip.html(html).css({
                left: (pageX - 50) + 'px',
                top: (pageY + 20) + 'px',
                display: 'block',
                opacity: 1
            });
        }

        function hideTooltip() {
            if ($tooltip) $tooltip.css({ opacity: 0, display: 'none' });
        }

        function lockTooltip(evt, htmlOrBuilder) {
            tooltipLocked = true;
            if ($tooltip) $tooltip.css('pointer-events', 'auto');
            var html = typeof htmlOrBuilder === 'function' ? htmlOrBuilder() : htmlOrBuilder;
            if (!tooltipMask) {
                tooltipMask = document.createElement('div');
                tooltipMask.className = 'timeline-tooltip-mask';
                Object.assign(tooltipMask.style, {
                    position: 'fixed', top: 0, left: 0, width: '100vw', height: '100vh',
                    background: 'rgba(255,255,255,0.7)', zIndex: 9998, cursor: 'pointer'
                });
                tooltipMask.addEventListener('mousedown', function() {
                    tooltipLocked = false;
                    hideTooltip();
                    if ($tooltip) $tooltip.css('pointer-events', 'none');
                    if (tooltipMask && tooltipMask.parentNode) tooltipMask.parentNode.removeChild(tooltipMask);
                    tooltipMask = null;
                    if (tooltipEscapeListener) {
                        document.removeEventListener('keydown', tooltipEscapeListener);
                        tooltipEscapeListener = null;
                    }
                    if (unlockListener) {
                        document.removeEventListener('mousedown', unlockListener);
                        unlockListener = null;
                    }
                });
            }
            document.body.appendChild(tooltipMask);
            if (!tooltipEscapeListener) {
                tooltipEscapeListener = function(e) {
                    if (e.key === 'Escape') {
                        tooltipLocked = false;
                        hideTooltip();
                        if ($tooltip) $tooltip.css('pointer-events', 'none');
                        if (tooltipMask && tooltipMask.parentNode) tooltipMask.parentNode.removeChild(tooltipMask);
                        tooltipMask = null;
                        document.removeEventListener('keydown', tooltipEscapeListener);
                        tooltipEscapeListener = null;
                        if (unlockListener) {
                            document.removeEventListener('mousedown', unlockListener);
                            unlockListener = null;
                        }
                    }
                };
                document.addEventListener('keydown', tooltipEscapeListener);
            }
            if (unlockListener) document.removeEventListener('mousedown', unlockListener);
            unlockListener = function(e) {
                var container = document.getElementById('timeline-combined-container-' + spanId);
                if (tooltipMask && e.target === tooltipMask) return;
                var tooltipNode = $tooltip ? $tooltip[0] : null;
                if (tooltipNode && !tooltipNode.contains(e.target) && container && !container.contains(e.target)) {
                    tooltipLocked = false;
                    hideTooltip();
                    if ($tooltip) $tooltip.css('pointer-events', 'none');
                    if (tooltipMask && tooltipMask.parentNode) tooltipMask.parentNode.removeChild(tooltipMask);
                    tooltipMask = null;
                    document.removeEventListener('mousedown', unlockListener);
                    unlockListener = null;
                    if (tooltipEscapeListener) {
                        document.removeEventListener('keydown', tooltipEscapeListener);
                        tooltipEscapeListener = null;
                    }
                }
            };
            document.addEventListener('mousedown', unlockListener);
            showTooltip(html, evt);
        }

        function updateTimelineLegend(timelineData) {
            var legendContainer = document.getElementById('timeline-legend-' + spanId);
            var legendItems = document.getElementById('timeline-legend-items-' + spanId);
            var resetBtn = document.getElementById('timeline-legend-reset-' + spanId);
            if (!legendContainer || !legendItems) return;
            var connectionTypes = new Set();
            timelineData.forEach(function(t) {
                if (t.timeline && t.timeline.connections) {
                    t.timeline.connections.forEach(function(c) {
                        if (c.type_id && c.type_id !== 'life') connectionTypes.add(c.type_id);
                    });
                }
                if (t.roleOccupancies && t.roleOccupancies.length > 0) connectionTypes.add('has_role');
                if (t.duringConnections) {
                    t.duringConnections.forEach(function(c) {
                        if (c.type_id) connectionTypes.add(c.type_id);
                    });
                }
            });
            if (connectionTypes.size === 0) {
                legendContainer.style.display = 'none';
                return;
            }
            var typeLabels = {
                'residence': 'Residence', 'employment': 'Employment', 'education': 'Education', 'membership': 'Membership',
                'family': 'Family', 'relationship': 'Relationship', 'travel': 'Travel', 'participation': 'Participation',
                'ownership': 'Ownership', 'created': 'Created', 'contains': 'Contains', 'has_role': 'Role', 'at_organisation': 'At Organisation'
            };
            legendItems.innerHTML = '';
            Array.from(connectionTypes).sort().forEach(function(typeId) {
                var color = getConnectionColor(typeId);
                var label = typeLabels[typeId] || typeId.replace('_', ' ').replace(/\b\w/g, function(l) { return l.toUpperCase(); });
                var filterState = connectionTypeFilters[typeId] || 'visible';
                var item = document.createElement('div');
                item.className = 'd-flex align-items-center';
                item.style.cssText = 'font-size: 0.75rem; cursor: pointer; user-select: none; padding: 2px 6px; border-radius: 4px;';
                item.dataset.typeId = typeId;
                if (filterState === 'hidden') {
                    item.style.opacity = '0.3';
                    item.style.textDecoration = 'line-through';
                } else if (filterState === 'isolated') {
                    item.style.backgroundColor = 'rgba(13, 110, 253, 0.1)';
                    item.style.border = '1px solid rgba(13, 110, 253, 0.3)';
                }
                var clickTimeout;
                item.addEventListener('click', function() {
                    clearTimeout(clickTimeout);
                    clickTimeout = setTimeout(function() { isolateConnectionType(typeId); }, 250);
                });
                item.addEventListener('dblclick', function(e) {
                    e.preventDefault();
                    clearTimeout(clickTimeout);
                    toggleHideConnectionType(typeId);
                });
                var colorBox = document.createElement('span');
                colorBox.style.cssText = 'display: inline-block; width: 12px; height: 12px; background-color: ' + color + '; border: 1px solid #fff; border-radius: 2px; margin-right: 4px;';
                var labelText = document.createElement('span');
                labelText.textContent = label;
                item.appendChild(colorBox);
                item.appendChild(labelText);
                legendItems.appendChild(item);
            });
            legendContainer.style.display = 'block';
            if (resetBtn) resetBtn.style.display = Object.keys(connectionTypeFilters).length > 0 ? 'block' : 'none';
        }

        function isolateConnectionType(typeId) {
            if (connectionTypeFilters[typeId] === 'isolated') {
                Object.keys(connectionTypeFilters).forEach(function(k) { delete connectionTypeFilters[k]; });
            } else {
                var allTypes = new Set();
                if (currentTimelineData) {
                    currentTimelineData.forEach(function(t) {
                        if (t.timeline && t.timeline.connections) {
                            t.timeline.connections.forEach(function(c) {
                                if (c.type_id && c.type_id !== 'life') allTypes.add(c.type_id);
                            });
                        }
                        if (t.roleOccupancies && t.roleOccupancies.length > 0) allTypes.add('has_role');
                        if (t.duringConnections) {
                            t.duringConnections.forEach(function(c) { if (c.type_id) allTypes.add(c.type_id); });
                        }
                    });
                }
                allTypes.forEach(function(ot) {
                    if (ot !== typeId) connectionTypeFilters[ot] = 'hidden';
                });
                connectionTypeFilters[typeId] = 'isolated';
            }
            reRenderTimeline();
        }

        function toggleHideConnectionType(typeId) {
            if (connectionTypeFilters[typeId] === 'hidden') {
                delete connectionTypeFilters[typeId];
            } else {
                if (connectionTypeFilters[typeId] === 'isolated') {
                    Object.keys(connectionTypeFilters).forEach(function(k) {
                        if (connectionTypeFilters[k] === 'hidden') delete connectionTypeFilters[k];
                    });
                    delete connectionTypeFilters[typeId];
                }
                connectionTypeFilters[typeId] = 'hidden';
            }
            reRenderTimeline();
        }

        function resetConnectionTypeFilters() {
            connectionTypeFilters = {};
            reRenderTimeline();
        }

        function reRenderTimeline() {
            if (currentTimelineData && currentSpan) {
                renderKonvaTimeline(currentTimelineData, currentSpan, currentMode, currentUserSpanIdStored);
            }
        }

        function redrawTimelineForContainerWidth() {
            var container = document.getElementById('timeline-combined-container-' + spanId);
            if (!container || !currentTimelineData || !currentSpan) return;
            var nextWidth = container.clientWidth;
            if (!nextWidth || nextWidth === renderedTimelineWidth) return;
            reRenderTimeline();
        }

        function bindTimelineResize() {
            $(window).off('resize.combinedTimeline' + spanIdSafe).on('resize.combinedTimeline' + spanIdSafe, function() {
                clearTimeout(timelineResizeTimer);
                timelineResizeTimer = setTimeout(redrawTimelineForContainerWidth, 150);
            });
        }

        function hideSwimlane(timelineId, timelineName, isCurrentSpan) {
            hiddenSwimlanes[timelineId] = { id: timelineId, name: timelineName, isCurrentSpan: isCurrentSpan };
            saveLanePreferences();
            updateSwimlanePanel();
            reRenderTimeline();
        }

        function showSwimlane(timelineId) {
            delete hiddenSwimlanes[timelineId];
            saveLanePreferences();
            updateSwimlanePanel();
            reRenderTimeline();
        }

        function isSwimlaneVisible(timelineId) {
            return !hiddenSwimlanes[timelineId];
        }

        function showOptionalLane(laneId) {
            enabledOptionalLanes[laneId] = true;
            saveLanePreferences();
            updateSwimlanePanel();
            reRenderTimeline();
        }

        function hideOptionalLane(laneId) {
            delete enabledOptionalLanes[laneId];
            saveLanePreferences();
            updateSwimlanePanel();
            reRenderTimeline();
        }

        function laneStorageKey() {
            return 'lifespan-timeline-lanes:' + spanId;
        }

        function readLanePreferences() {
            var empty = { hidden: [], optional: [], bands: [] };
            try {
                var raw = window.localStorage.getItem(laneStorageKey());
                if (!raw) return empty;
                var parsed = JSON.parse(raw);
                return {
                    hidden: Array.isArray(parsed.hidden) ? parsed.hidden.map(String) : [],
                    optional: Array.isArray(parsed.optional) ? parsed.optional.map(String) : [],
                    bands: Array.isArray(parsed.bands) ? parsed.bands.filter(function(band) {
                        return band && band.id;
                    }).map(function(band) {
                        return { id: String(band.id), name: band.name || 'Band' };
                    }) : []
                };
            } catch (e) {
                return empty;
            }
        }

        function bandIsRemembered(bandId) {
            return (lanePreferences.bands || []).some(function(band) { return String(band.id) === String(bandId); });
        }

        function rememberBands(bands) {
            (bands || []).forEach(function(band) {
                if (!band || !band.id || bandIsRemembered(band.id)) return;
                lanePreferences.bands.push({ id: String(band.id), name: band.name || 'Band' });
            });
        }

        function forgetBands(bands) {
            var ids = (bands || []).map(function(band) { return String(band.id); });
            lanePreferences.bands = (lanePreferences.bands || []).filter(function(band) {
                return ids.indexOf(String(band.id)) === -1;
            });
            lanePreferences.hidden = (lanePreferences.hidden || []).filter(function(id) {
                return ids.indexOf(String(id)) === -1;
            });
        }

        function saveLanePreferences() {
            var hidden = Object.keys(hiddenSwimlanes).map(String);
            (lanePreferences.hidden || []).forEach(function(id) {
                if (hidden.indexOf(String(id)) !== -1) return;
                if (bandIsRemembered(id) && !bandIsLoaded(id)) hidden.push(String(id));
            });
            var bands = [];
            var seenBands = {};
            function addSavedBand(band) {
                if (!band || !band.id || seenBands[String(band.id)]) return;
                seenBands[String(band.id)] = true;
                bands.push({ id: String(band.id), name: band.name || 'Band' });
            }
            (lanePreferences.bands || []).forEach(function(band) {
                var stillSuggested = suggestedBands.some(function(suggestion) { return String(suggestion.id) === String(band.id); });
                if (!stillSuggested && !bandIsLoaded(band.id)) return;
                addSavedBand(band);
            });
            (currentTimelineData || []).forEach(function(timeline) {
                if (!suggestedBands.some(function(band) { return String(band.id) === String(timeline.id); })) return;
                addSavedBand({ id: timeline.id, name: timeline.name });
            });
            lanePreferences = {
                hidden: hidden,
                optional: optionalLanes.filter(function(lane) { return enabledOptionalLanes[lane.id]; }).map(function(lane) { return lane.id; }),
                bands: bands
            };
            try {
                window.localStorage.setItem(laneStorageKey(), JSON.stringify(lanePreferences));
            } catch (e) {}
        }

        function applyStoredOptionalLanes() {
            (lanePreferences.optional || []).forEach(function(id) {
                if (optionalLanes.some(function(lane) { return lane.id === id; })) {
                    enabledOptionalLanes[id] = true;
                }
            });
        }

        function applyStoredHiddenLanes(timelines) {
            hiddenSwimlanes = {};
            (lanePreferences.hidden || []).forEach(function(id) {
                var timeline = (timelines || []).find(function(entry) { return String(entry.id) === String(id); });
                if (!timeline) return;
                hiddenSwimlanes[timeline.id] = {
                    id: timeline.id,
                    name: timeline.name,
                    isCurrentSpan: !!timeline.isCurrentSpan
                };
            });
        }

        function restoreRememberedBands() {
            var stored = (lanePreferences.bands || []).filter(function(band) { return !bandIsLoaded(band.id); });
            if (!stored.length) {
                saveLanePreferences();
                return;
            }
            fetchBandLanes(stored).always(function() {
                var failed = stored.filter(function(band) { return !bandIsLoaded(band.id); });
                if (failed.length) forgetBands(failed);
                applyStoredHiddenLanes(currentTimelineData);
                saveLanePreferences();
                reRenderTimeline();
                updateSwimlanePanel();
            });
        }

        function appendLaneButton(container, label, title, onClick, icon) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'swimlane-hidden-btn';
            btn.innerHTML = '<i class="bi ' + (icon || 'bi-plus-circle') + '"></i>' + jQuery('<div>').text(label || '').html();
            btn.title = title;
            btn.addEventListener('click', onClick);
            container.appendChild(btn);
        }

        function rememberBandSuggestions(seed) {
            ((seed && seed.band_suggestions) || []).forEach(function(band) {
                if (!band || !band.id || String(band.id) === String(spanId)) return;
                if (suggestedBands.some(function(existing) { return String(existing.id) === String(band.id); })) return;
                suggestedBands.push({ id: String(band.id), name: band.name || 'Band' });
            });
        }

        function bandIsLoaded(bandId) {
            return (currentTimelineData || []).some(function(timeline) { return String(timeline.id) === String(bandId); });
        }

        function timelineEntryFromBandResult(band, result) {
            var duringConnections = (result.during_connections || []).slice();
            (result.connections || []).forEach(function(connection) {
                if (connection.nested_connections) {
                    duringConnections = duringConnections.concat(connection.nested_connections);
                }
            });
            return {
                id: band.id,
                name: band.name,
                timeline: { span: result.span, connections: result.connections || [] },
                duringConnections: duringConnections,
                isCurrentSpan: false,
                isCurrentUser: false
            };
        }

        function fetchBandLanes(bands) {
            var pending = (bands || []).filter(function(band) {
                return band && !bandIsLoaded(band.id) && !bandLoadsInFlight[band.id];
            });
            if (!pending.length || !currentTimelineData) {
                return jQuery.Deferred().resolve().promise();
            }
            pending.forEach(function(band) { bandLoadsInFlight[band.id] = true; });
            var csrfToken = document.querySelector('meta[name="csrf-token"]') ? document.querySelector('meta[name="csrf-token"]').getAttribute('content') : '';
            return jQuery.ajax({
                url: '/api/spans/batch-timeline',
                method: 'POST',
                contentType: 'application/json',
                dataType: 'json',
                headers: { 'X-CSRF-TOKEN': csrfToken },
                data: JSON.stringify({ span_ids: pending.map(function(band) { return band.id; }) })
            }).then(function(data) {
                var results = data && data.results ? data.results : {};
                pending.forEach(function(band) {
                    var result = results[band.id];
                    if (!result || !result.span || !currentTimelineData || bandIsLoaded(band.id)) return;
                    currentTimelineData.push(timelineEntryFromBandResult(band, result));
                });
            }).always(function() {
                pending.forEach(function(band) { delete bandLoadsInFlight[band.id]; });
            });
        }

        function addBandLane(band) {
            if (bandIsLoaded(band.id)) {
                if (!isSwimlaneVisible(band.id)) showSwimlane(band.id);
                return;
            }
            rememberBands([band]);
            saveLanePreferences();
            fetchBandLanes([band]).always(function() {
                if (!bandIsLoaded(band.id)) {
                    forgetBands([band]);
                    saveLanePreferences();
                }
                reRenderTimeline();
                updateSwimlanePanel();
            });
        }

        function showAllLanes() {
            hiddenSwimlanes = {};
            lanePreferences.hidden = [];
            optionalLanes.forEach(function(lane) { enabledOptionalLanes[lane.id] = true; });
            var pending = suggestedBands.filter(function(band) { return !bandIsLoaded(band.id); });
            rememberBands(pending);
            saveLanePreferences();
            updateSwimlanePanel();
            reRenderTimeline();
            if (!pending.length) return;
            fetchBandLanes(pending).always(function() {
                var failed = pending.filter(function(band) { return !bandIsLoaded(band.id); });
                if (failed.length) {
                    forgetBands(failed);
                    saveLanePreferences();
                }
                reRenderTimeline();
                updateSwimlanePanel();
            });
        }

        function sidebarLanes() {
            var lanes = Object.keys(hiddenSwimlanes).map(function(id) {
                var lane = hiddenSwimlanes[id];
                var name = lane.name || 'Unknown';
                return {
                    name: name,
                    title: 'Show ' + name + ' on the timeline',
                    show: function() { showSwimlane(id); }
                };
            });

            suggestedBands.forEach(function(band) {
                if (bandIsLoaded(band.id) || bandLoadsInFlight[band.id] || bandIsRemembered(band.id)) return;
                lanes.push({
                    name: band.name,
                    title: 'Add ' + band.name + ' and the things they created',
                    show: function() { addBandLane(band); }
                });
            });

            optionalLanes.forEach(function(lane) {
                if (enabledOptionalLanes[lane.id]) return;
                lanes.push({
                    name: lane.name,
                    title: 'Add ' + lane.name + ' to the timeline',
                    show: function() { showOptionalLane(lane.id); }
                });
            });

            return lanes;
        }

        function updateSwimlanePanel() {
            rememberBandSuggestions(loadTimelineSeed());
            var panel = document.getElementById('timeline-swimlane-panel-' + spanId);
            var hiddenContainer = document.getElementById('timeline-hidden-swimlanes-' + spanId);
            if (!panel || !hiddenContainer) return;

            hiddenContainer.innerHTML = '';
            var lanes = sidebarLanes();
            var enabledCount = optionalLanes.filter(function(lane) { return enabledOptionalLanes[lane.id]; }).length;
            var bandsLoading = suggestedBands.some(function(band) { return bandLoadsInFlight[band.id]; });

            if (lanes.length) {
                appendLaneButton(hiddenContainer, 'Show all', 'Show every lane on the timeline', showAllLanes, 'bi-eye');
                lanes.forEach(function(lane) {
                    appendLaneButton(hiddenContainer, lane.name, lane.title, lane.show);
                });
            }

            if (currentMode === 'relative' && enabledCount) {
                var note = document.createElement('small');
                note.className = 'text-muted d-block swimlane-panel-section';
                note.textContent = 'Context lanes are shown in the absolute view.';
                hiddenContainer.appendChild(note);
            }

            if (!lanes.length && !bandsLoading && !(currentMode === 'relative' && enabledCount)) {
                var empty = document.createElement('small');
                empty.className = 'text-muted';
                empty.textContent = 'All lanes are on the timeline.';
                hiddenContainer.appendChild(empty);
            }
        }

        applyStoredOptionalLanes();
        rememberBandSuggestions(loadTimelineSeed());
        updateSwimlanePanel();

        function getPersonOverlayColour(personId) {
            var palette = ['#0d6efd', '#198754', '#fd7e14', '#6f42c1', '#20c997', '#dc3545', '#0dcaf0', '#6610f2'];
            var hash = 0;
            var text = String(personId || '');
            for (var i = 0; i < text.length; i++) {
                hash = ((hash << 5) - hash) + text.charCodeAt(i);
                hash |= 0;
            }
            return palette[Math.abs(hash) % palette.length];
        }

        function requestPmOverlayForRange(viewStartYear, viewEndYear, callback) {
            var startYear = Math.floor(viewStartYear);
            var endYear = Math.ceil(viewEndYear);
            var cacheKey = startYear + ':' + endYear;

            if (pmOverlayCache[cacheKey]) {
                callback(pmOverlayCache[cacheKey]);
                return;
            }

            clearTimeout(pmOverlayDebounceTimer);
            pmOverlayDebounceTimer = setTimeout(function() {
                var url = '/api/spans/' + spanId + '/leadership-overlay?role=prime_minister&start_year=' + startYear + '&end_year=' + endYear;
                fetchJsonOrFallback(url, {
                    role: 'prime_minister',
                    role_name: 'Prime Minister of the United Kingdom',
                    start_year: startYear,
                    end_year: endYear,
                    bars: []
                }).then(function(data) {
                    pmOverlayCache[cacheKey] = data;
                    callback(data);
                }).catch(function() {
                    callback({
                        role: 'prime_minister',
                        role_name: 'Prime Minister of the United Kingdom',
                        start_year: startYear,
                        end_year: endYear,
                        bars: []
                    });
                });
            }, 180);
        }

        function requestPresidentOverlayForRange(viewStartYear, viewEndYear, callback) {
            var startYear = Math.floor(viewStartYear);
            var endYear = Math.ceil(viewEndYear);
            var cacheKey = startYear + ':' + endYear;

            if (presidentOverlayCache[cacheKey]) {
                callback(presidentOverlayCache[cacheKey]);
                return;
            }

            clearTimeout(presidentOverlayDebounceTimer);
            presidentOverlayDebounceTimer = setTimeout(function() {
                var url = '/api/spans/' + spanId + '/leadership-overlay?role=president&start_year=' + startYear + '&end_year=' + endYear;
                fetchJsonOrFallback(url, {
                    role: 'president',
                    role_name: 'President of the United States',
                    start_year: startYear,
                    end_year: endYear,
                    bars: []
                }).then(function(data) {
                    presidentOverlayCache[cacheKey] = data;
                    callback(data);
                }).catch(function() {
                    callback({
                        role: 'president',
                        role_name: 'President of the United States',
                        start_year: startYear,
                        end_year: endYear,
                        bars: []
                    });
                });
            }, 180);
        }

        function requestEventsOverlayForRange(viewStartYear, viewEndYear, callback) {
            var startYear = Math.floor(viewStartYear);
            var endYear = Math.ceil(viewEndYear);
            var cacheKey = startYear + ':' + endYear;

            if (eventsOverlayCache[cacheKey]) {
                callback(eventsOverlayCache[cacheKey]);
                return;
            }

            clearTimeout(eventsOverlayDebounceTimer);
            eventsOverlayDebounceTimer = setTimeout(function() {
                var url = '/api/spans/' + spanId + '/context-overlay-events?start_year=' + startYear + '&end_year=' + endYear + '&v=2';
                fetchJsonOrFallback(url, {
                    start_year: startYear,
                    end_year: endYear,
                    bars: []
                }).then(function(data) {
                    eventsOverlayCache[cacheKey] = data;
                    callback(data);
                }).catch(function() {
                    callback({ start_year: startYear, end_year: endYear, bars: [] });
                });
            }, 180);
        }

        function setupModeToggle(timelineData, currentSpan, currentUserSpanId) {
            var radios = document.querySelectorAll('input[name="timeline-mode-' + spanId + '"]');
            radios.forEach(function(radio) {
                radio.removeEventListener('change', radio._modeHandler);
                var handler = function() {
                    if (this.checked) {
                        currentMode = this.value;
                        updateSwimlanePanel();
                        renderKonvaTimeline(timelineData, currentSpan, this.value, currentUserSpanId);
                    }
                };
                radio._modeHandler = handler;
                radio.addEventListener('change', handler);
            });
        }

        function renderKonvaTimeline(timelineData, spanData, mode, currentUserSpanId) {
            currentTimelineData = timelineData;
            currentSpan = spanData;
            currentUserSpanIdStored = currentUserSpanId;
            currentMode = mode;

            var container = document.getElementById('timeline-combined-container-' + spanId);
            if (!container || !window.Konva) return;

            var width = container.clientWidth;
            renderedTimelineWidth = width;
            var margin = { top: 8, right: 20, bottom: 52, left: 20 };
            var swimlaneHeight = 20;
            var swimlaneSpacing = 10;
            var swimlaneBottomMargin = 30;
            // Filter to visible swimlanes for time range calculation
            var renderedMilestones = activeSliderMilestones(timelineData);
            createdCaptionReserve = renderedMilestones.some(isWorkMilestone) ? 56 : 0;
            var visibleForRange = timelineData.filter(function(t) {
                return isSwimlaneVisible(t.id);
            });
            var timeRange = mode === 'absolute'
                ? calculateCombinedTimeRange(visibleForRange, spanData)
                : calculateRelativeTimeRange(visibleForRange, spanData);
            var viewportStartYear = Math.floor(timeRange.start);
            var viewportEndYear = Math.ceil(timeRange.end);
            renderedMilestones.forEach(function(milestone) {
                var milestoneExtent = mode === 'relative' ? milestone.relative : milestone.absolute;
                if (milestoneExtent == null || !isFinite(milestoneExtent)) return;
                if (mode === 'relative' && milestoneExtent < 0) return;
                var extentPad = mode === 'relative' ? 2 : 3;
                if (milestoneExtent - extentPad < timeRange.start) timeRange.start = milestoneExtent - extentPad;
                if (milestoneExtent + extentPad > timeRange.end) timeRange.end = milestoneExtent + extentPad;
            });
            if (mode === 'relative') timeRange.start = Math.max(0, timeRange.start);

            var eventsOverlayVisible = mode === 'absolute' && !!enabledOptionalLanes.events;
            var eventsOverlayData = null;
            var pmOverlayVisible = mode === 'absolute' && !!enabledOptionalLanes.prime_ministers;
            var pmOverlayData = null;
            var presidentOverlayVisible = mode === 'absolute' && !!enabledOptionalLanes.presidents;
            var presidentOverlayData = null;

            if (eventsOverlayVisible) {
                var eventsOverlayKey = viewportStartYear + ':' + viewportEndYear;
                if (eventsOverlayCache[eventsOverlayKey]) {
                    eventsOverlayData = eventsOverlayCache[eventsOverlayKey];
                } else {
                    var currentEventsRender = ++renderGeneration;
                    requestEventsOverlayForRange(viewportStartYear, viewportEndYear, function() {
                        if (currentEventsRender !== renderGeneration) return;
                        reRenderTimeline();
                    });
                }
            }

            if (pmOverlayVisible) {
                var overlayKey = viewportStartYear + ':' + viewportEndYear;
                if (pmOverlayCache[overlayKey]) {
                    pmOverlayData = pmOverlayCache[overlayKey];
                } else {
                    var currentRender = ++renderGeneration;
                    requestPmOverlayForRange(viewportStartYear, viewportEndYear, function() {
                        if (currentRender !== renderGeneration) return;
                        reRenderTimeline();
                    });
                }
            }

            if (presidentOverlayVisible) {
                var presidentOverlayKey = viewportStartYear + ':' + viewportEndYear;
                if (presidentOverlayCache[presidentOverlayKey]) {
                    presidentOverlayData = presidentOverlayCache[presidentOverlayKey];
                } else {
                    var currentPresidentRender = ++renderGeneration;
                    requestPresidentOverlayForRange(viewportStartYear, viewportEndYear, function() {
                        if (currentPresidentRender !== renderGeneration) return;
                        reRenderTimeline();
                    });
                }
            }

            var contextLaneCount = (eventsOverlayVisible ? 1 : 0) + (pmOverlayVisible ? 1 : 0) + (presidentOverlayVisible ? 1 : 0);
            var leaderClipRange = mode === 'absolute'
                ? calculateMainAbsoluteContentRange(timelineData, spanData)
                : null;
            currentTooltipTimelineOrder = [];
            if (eventsOverlayVisible) {
                currentTooltipTimelineOrder.push('Events');
            }
            if (pmOverlayVisible) {
                currentTooltipTimelineOrder.push('Prime Ministers');
            }
            if (presidentOverlayVisible) {
                currentTooltipTimelineOrder.push('US Presidents');
            }
            timelineData.forEach(function(t) {
                if (isSwimlaneVisible(t.id)) {
                    currentTooltipTimelineOrder.push(t.name);
                }
            });

            currentContextOverlayActivities = [];
            if (eventsOverlayVisible && eventsOverlayData && Array.isArray(eventsOverlayData.bars)) {
                eventsOverlayData.bars.forEach(function(bar) {
                    currentContextOverlayActivities.push({
                        timelineName: 'Events',
                        type_name: 'Event',
                        type_id: 'event_overlay',
                        target_name: bar.event_name || 'Unknown',
                        start_year: bar.start_year,
                        end_year: bar.end_year,
                        target_id: bar.event_id || null
                    });
                });
            }
            if (pmOverlayVisible && pmOverlayData && Array.isArray(pmOverlayData.bars)) {
                pmOverlayData.bars.forEach(function(bar) {
                    currentContextOverlayActivities.push({
                        timelineName: 'Prime Ministers',
                        type_name: 'Prime Minister',
                        type_id: 'prime_minister_overlay',
                        target_name: bar.person_name || 'Unknown',
                        start_year: bar.start_year,
                        end_year: bar.end_year,
                        target_id: bar.person_id || null,
                        target_state: bar.person_state || null
                    });
                });
            }
            if (presidentOverlayVisible && presidentOverlayData && Array.isArray(presidentOverlayData.bars)) {
                presidentOverlayData.bars.forEach(function(bar) {
                    currentContextOverlayActivities.push({
                        timelineName: 'US Presidents',
                        type_name: 'US President',
                        type_id: 'president_overlay',
                        target_name: bar.person_name || 'Unknown',
                        start_year: bar.start_year,
                        end_year: bar.end_year,
                        target_id: bar.person_id || null,
                        target_state: bar.person_state || null
                    });
                });
            }

            // Filter out hidden swimlanes
            var visibleTimelineData = timelineData.filter(function(timeline) {
                return isSwimlaneVisible(timeline.id);
            });

            var totalSwimlanes = visibleTimelineData.length + contextLaneCount;
            var totalHeight = totalSwimlanes * (swimlaneHeight + swimlaneSpacing) - swimlaneSpacing + swimlaneBottomMargin;
            var adjustedHeight = totalHeight + margin.top + margin.bottom + nowScrubberBandHeight + createdCaptionReserve;

            stopScrubAnimation();
            container.style.height = adjustedHeight + 'px';
            container.innerHTML = '';

            if (stage) {
                stage.destroy();
                stage = null;
            }

            stage = new Konva.Stage({
                container: 'timeline-combined-container-' + spanId,
                width: width,
                height: adjustedHeight
            });

            var backgroundLayer = new Konva.Layer();
            var barLayer = new Konva.Layer();
            var axisLayer = new Konva.Layer();
            stage.add(backgroundLayer);
            stage.add(barLayer);
            stage.add(axisLayer);

            var contentWidth = width - margin.left - margin.right;
            var yearSpan = Math.max(1, timeRange.end - timeRange.start);
            var pixelsPerYear = contentWidth / yearSpan;

            function xForValue(v) {
                return margin.left + (v - timeRange.start) / yearSpan * contentWidth;
            }

            function valueForX(x) {
                return timeRange.start + (x - margin.left) / contentWidth * yearSpan;
            }

            function hoverYearAt(x) {
                var value = valueForX(x);
                return mode === 'relative' ? Math.round(value) : Math.floor(value);
            }

            visibleTimelineData.forEach(function(timeline, index) {
                var swimlaneY = margin.top + (index + contextLaneCount) * (swimlaneHeight + swimlaneSpacing);
                var isCurrentSpan = timeline.isCurrentSpan;
                var isCurrentUser = currentUserSpanId && timeline.id === currentUserSpanId;
                var timelineSpan = timeline.timeline && timeline.timeline.span ? timeline.timeline.span : null;

                var bgFill = isCurrentSpan ? '#e3f2fd' : '#f8f9fa';
                var bgStroke = isCurrentUser ? '#000000' : '#dee2e6';
                backgroundLayer.add(new Konva.Rect({
                    x: margin.left,
                    y: swimlaneY,
                    width: contentWidth,
                    height: swimlaneHeight,
                    fill: bgFill,
                    stroke: bgStroke,
                    strokeWidth: 1,
                    cornerRadius: 4
                }));

                if (timelineSpan && timelineSpan.start_year) {
                    var lifeStart = spanStartValue(timelineSpan, mode);
                    var lifeEnd = spanEndValue(timelineSpan, mode);
                    var hasConnections = timeline.timeline.connections && timeline.timeline.connections.length > 0;
                    var lifeStyle = lifeBarAppearance(timeline, timelineSpan, hasConnections);
                    var lifeShape;

                    if (isPointEventSpan(timeline, timelineSpan)) {
                        var eventX = xForValue(lifeStart);
                        lifeShape = new Konva.Line({
                            points: [eventX, swimlaneY + 2, eventX, swimlaneY + swimlaneHeight - 2],
                            stroke: lifeStyle.stroke,
                            strokeWidth: 3,
                            opacity: lifeStyle.opacity,
                            lineCap: 'round',
                            listening: true,
                            hitStrokeWidth: 10
                        });
                    } else {
                        lifeShape = new Konva.Rect({
                            x: xForValue(lifeStart),
                            y: swimlaneY + 2,
                            width: Math.max(lifeStyle.minWidth, xForValue(lifeEnd) - xForValue(lifeStart)),
                            height: swimlaneHeight - 4,
                            fill: lifeStyle.fill,
                            stroke: lifeStyle.stroke,
                            strokeWidth: lifeStyle.strokeWidth,
                            cornerRadius: 2,
                            opacity: lifeStyle.opacity,
                            listening: true
                        });
                    }
                    lifeShape.setAttr('timelineData', { timeline: timeline, timelineSpan: timelineSpan, isCurrentSpan: isCurrentSpan, mode: mode });
                    lifeShape.on('mouseenter mousemove', function(evt) {
                        if (!tooltipLocked) {
                            var pos = stage.getPointerPosition();
                            if (!pos) return;
                            var hoverYear = hoverYearAt(pos.x);
                            var html = mode === 'relative' ? '<strong>At age ' + hoverYear + '</strong>' : '<strong>In ' + hoverYear + '</strong>';
                            var acts = findActivitiesAtTime(hoverYear, timelineData, timeline.name, mode);
                            if (acts.length > 0) html += '<br/><br/>' + formatActivitiesWithDividers(acts, mode, hoverYear);
                            showTooltip(html, evt.evt);
                        }
                    });
                    lifeShape.on('mouseout', function() { if (!tooltipLocked) hideTooltip(); });
                    lifeShape.on('click', function(evt) {
                        var pos = stage.getPointerPosition();
                        if (!pos) return;
                        var hoverYear = hoverYearAt(pos.x);
                        lockTooltip(evt.evt, function() {
                            var html = mode === 'relative' ? '<strong>At age ' + hoverYear + '</strong>' : '<strong>In ' + hoverYear + '</strong>';
                            var acts = findActivitiesAtTime(hoverYear, timelineData, timeline.name, mode);
                            if (acts.length > 0) html += '<br/><br/>' + formatActivitiesWithDividers(acts, mode, hoverYear);
                            return html;
                        });
                    });
                    barLayer.add(lifeShape);
                }

                if (timeline.timeline && timeline.timeline.connections) {
                    filterConnectionsDeep(timeline.timeline.connections)
                        .filter(function(c) { return shouldShowConnection(c.type_id); })
                        .forEach(function(connection) {
                            if (!timelineSpan || !timelineSpan.start_year) return;
                            var connType = connection.type_id;
                            if (isCurrentSpan && isPointEventSpan(timeline, timelineSpan) && (connType === 'ended' || connType === 'started')) {
                                return;
                            }
                            if (connection.unfinished) {
                                var unfinishedStart = connectionStartValue(connection, timelineSpan, mode);
                                var unfinishedEnd = connectionEndValue(connection, timelineSpan, mode);
                                var unfinishedBar = new Konva.Rect({
                                    x: xForValue(unfinishedStart),
                                    y: swimlaneY + 4,
                                    width: Math.max(8, xForValue(unfinishedEnd) - xForValue(unfinishedStart)),
                                    height: swimlaneHeight - 8,
                                    fill: getConnectionColor(connType),
                                    stroke: getConnectionColor(connType),
                                    strokeWidth: 1,
                                    dash: [4, 3],
                                    cornerRadius: 2,
                                    opacity: 0.28,
                                    listening: true
                                });
                                unfinishedBar.setAttr('connectionData', { connection: connection, timeline: timeline, isCurrentSpan: isCurrentSpan, mode: mode, isDuring: false });
                                unfinishedBar.on('mouseenter mousemove', function(evt) {
                                    emphasiseSpanShape(unfinishedBar);
                                    if (!tooltipLocked) {
                                        var pos = stage.getPointerPosition();
                                        var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                        var html = showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                        showTooltip(html, evt.evt);
                                    }
                                });
                                unfinishedBar.on('mouseout', function() {
                                    restoreSpanShape(unfinishedBar);
                                    if (!tooltipLocked) hideTooltip();
                                });
                                unfinishedBar.on('click', function(evt) {
                                    var pos = stage.getPointerPosition();
                                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                    lockTooltip(evt.evt, function() {
                                        return showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                    });
                                });
                                barLayer.add(unfinishedBar);

                                var knownConnection = {
                                    start_year: connection.known_year || connection.start_year,
                                    start_month: connection.known_month || connection.start_month,
                                    start_day: connection.known_day || connection.start_day
                                };
                                var knownX = xForValue(connectionStartValue(knownConnection, timelineSpan, mode));
                                var knownMark = new Konva.Circle({
                                    x: knownX,
                                    y: swimlaneY + swimlaneHeight / 2,
                                    radius: 4,
                                    fill: getConnectionColor(connType),
                                    stroke: 'white',
                                    strokeWidth: 1,
                                    opacity: 0.9,
                                    listening: true
                                });
                                knownMark.setAttr('connectionData', { connection: connection, timeline: timeline, isCurrentSpan: isCurrentSpan, mode: mode, isDuring: false });
                                knownMark.on('mouseenter mousemove', function(evt) {
                                    emphasiseSpanShape(knownMark);
                                    if (!tooltipLocked) {
                                        var pos = stage.getPointerPosition();
                                        var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                        var html = showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                        showTooltip(html, evt.evt);
                                    }
                                });
                                knownMark.on('mouseout', function() {
                                    restoreSpanShape(knownMark);
                                    if (!tooltipLocked) hideTooltip();
                                });
                                knownMark.on('click', function(evt) {
                                    var pos = stage.getPointerPosition();
                                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                    lockTooltip(evt.evt, function() {
                                        return showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                    });
                                });
                                barLayer.add(knownMark);
                                return;
                            }
                            if (pointWorkKind(connection) || isPointConnection(connection)) {
                                var connStart = connectionStartValue(connection, timelineSpan, mode);
                                var x = xForValue(connStart);
                                var line = new Konva.Line({
                                    points: [x, swimlaneY, x, swimlaneY + swimlaneHeight],
                                    stroke: getConnectionColor(connType),
                                    strokeWidth: 2,
                                    opacity: 0.8,
                                    listening: true
                                });
                                line.setAttr('connectionData', { connection: connection, timeline: timeline, isCurrentSpan: isCurrentSpan, mode: mode, isDuring: false });
                                line.on('mouseenter mousemove', function(evt) {
                                    emphasiseSpanShape(line);
                                    if (!tooltipLocked) {
                                        var pos = stage.getPointerPosition();
                                        var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                        var html = showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                        showTooltip(html, evt.evt);
                                    }
                                });
                                line.on('mouseout', function() {
                                    restoreSpanShape(line);
                                    if (!tooltipLocked) hideTooltip();
                                });
                                line.on('click', function(evt) {
                                    var pos = stage.getPointerPosition();
                                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                    lockTooltip(evt.evt, function() {
                                        return showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                    });
                                });
                                barLayer.add(line);
                                var circle = new Konva.Circle({
                                    x: x,
                                    y: swimlaneY + swimlaneHeight / 2,
                                    radius: 3,
                                    fill: getConnectionColor(connType),
                                    stroke: 'white',
                                    strokeWidth: 1,
                                    opacity: 0.9,
                                    listening: true
                                });
                                circle.setAttr('connectionData', { connection: connection, timeline: timeline, isCurrentSpan: isCurrentSpan, mode: mode, isDuring: false });
                                circle.on('mouseenter mousemove', function(evt) {
                                    emphasiseSpanShape(circle);
                                    if (!tooltipLocked) {
                                        var pos = stage.getPointerPosition();
                                        var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                        var html = showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                        showTooltip(html, evt.evt);
                                    }
                                });
                                circle.on('mouseout', function() {
                                    restoreSpanShape(circle);
                                    if (!tooltipLocked) hideTooltip();
                                });
                                circle.on('click', function(evt) {
                                    var pos = stage.getPointerPosition();
                                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                    lockTooltip(evt.evt, function() {
                                        return showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                    });
                                });
                                barLayer.add(circle);
                            } else {
                                var connStart = connectionStartValue(connection, timelineSpan, mode);
                                var connEnd = connectionEndValue(connection, timelineSpan, mode);
                                var barWidth = Math.max(1, xForValue(connEnd) - xForValue(connStart));
                                var bar = new Konva.Rect({
                                    x: xForValue(connStart),
                                    y: swimlaneY + 2,
                                    width: barWidth,
                                    height: swimlaneHeight - 4,
                                    fill: getConnectionColor(connType),
                                    stroke: 'white',
                                    strokeWidth: 1,
                                    cornerRadius: 2,
                                    opacity: 0.6,
                                    listening: true
                                });
                                bar.setAttr('connectionData', { connection: connection, timeline: timeline, isCurrentSpan: isCurrentSpan, mode: mode, isDuring: false });
                                bar.on('mouseenter mousemove', function(evt) {
                                    emphasiseSpanShape(bar);
                                    if (!tooltipLocked) {
                                        var pos = stage.getPointerPosition();
                                        var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                        var html = showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                        showTooltip(html, evt.evt);
                                    }
                                });
                                bar.on('mouseout', function() {
                                    restoreSpanShape(bar);
                                    if (!tooltipLocked) hideTooltip();
                                });
                                bar.on('click', function(evt) {
                                    var pos = stage.getPointerPosition();
                                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                    lockTooltip(evt.evt, function() {
                                        return showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, false);
                                    });
                                });
                                barLayer.add(bar);
                            }
                        });
                }

                if (isCurrentSpan && timeline.roleOccupancies && timeline.roleOccupancies.length > 0 && shouldShowConnection('has_role')) {
                    var occupancies = timeline.roleOccupancies.filter(function(c) { return c.start_year; });
                    if (occupancies.length > 0 && timelineSpan) {
                        var baseYear = timelineSpan.start_year || Math.min.apply(null, occupancies.map(function(o) { return o.start_year; }));
                        occupancies.forEach(function(connection) {
                            var connStart = connectionStartValue(connection, timelineSpan, mode);
                            var connEnd = connectionEndValue(connection, timelineSpan, mode);
                            var barWidth = Math.max(1, xForValue(connEnd) - xForValue(connStart));
                            var bar = new Konva.Rect({
                                x: xForValue(connStart),
                                y: swimlaneY + 2,
                                width: barWidth,
                                height: swimlaneHeight - 4,
                                fill: getConnectionColor('has_role'),
                                stroke: 'white',
                                strokeWidth: 1,
                                cornerRadius: 2,
                                opacity: 0.6,
                                listening: true
                            });
                            bar.setAttr('connectionData', { connection: connection, timeline: timeline, isCurrentSpan: true, mode: mode, isDuring: false });
                            bar.on('mouseenter mousemove', function(evt) {
                                emphasiseSpanShape(bar);
                                if (!tooltipLocked) {
                                    var pos = stage.getPointerPosition();
                                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                    var html = showTooltipContent(evt.evt, [connection], timeline.name, true, hoverYear, mode, false);
                                    showTooltip(html, evt.evt);
                                }
                            });
                            bar.on('mouseout', function() {
                                restoreSpanShape(bar);
                                if (!tooltipLocked) hideTooltip();
                            });
                            bar.on('click', function(evt) {
                                var pos = stage.getPointerPosition();
                                var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                lockTooltip(evt.evt, function() {
                                    return showTooltipContent(evt.evt, [connection], timeline.name, true, hoverYear, mode, false);
                                });
                            });
                            barLayer.add(bar);
                        });
                    }
                }

                if (timeline.duringConnections && timeline.duringConnections.length > 0 && timelineSpan && timelineSpan.start_year) {
                    timeline.duringConnections
                        .filter(function(c) { return shouldShowConnection(c.type_id); })
                        .forEach(function(connection) {
                            var connStart = connectionStartValue(connection, timelineSpan, mode);
                            var connEnd = connectionEndValue(connection, timelineSpan, mode);
                            var barWidth = Math.max(1, xForValue(connEnd) - xForValue(connStart));
                            var bar = new Konva.Rect({
                                x: xForValue(connStart),
                                y: swimlaneY + 4,
                                width: barWidth,
                                height: swimlaneHeight - 8,
                                fill: getConnectionColor(connection.type_id),
                                stroke: 'white',
                                strokeWidth: 1,
                                cornerRadius: 1,
                                opacity: 0.4,
                                listening: true
                            });
                            bar.setAttr('connectionData', { connection: connection, timeline: timeline, isCurrentSpan: isCurrentSpan, mode: mode, isDuring: true });
                            bar.on('mouseenter mousemove', function(evt) {
                                emphasiseSpanShape(bar);
                                if (!tooltipLocked) {
                                    var pos = stage.getPointerPosition();
                                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                    var html = showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, true);
                                    showTooltip(html, evt.evt);
                                }
                            });
                            bar.on('mouseout', function() {
                                restoreSpanShape(bar);
                                if (!tooltipLocked) hideTooltip();
                            });
                            bar.on('click', function(evt) {
                                var pos = stage.getPointerPosition();
                                var hoverYear = hoverYearAt(pos ? pos.x : 0);
                                lockTooltip(evt.evt, function() {
                                    return showTooltipContent(evt.evt, [connection], timeline.name, isCurrentSpan, hoverYear, mode, true);
                                });
                            });
                            barLayer.add(bar);
                        });
                }

                var labelColour = mode === 'relative' ? 'white' : (isCurrentSpan ? '#1976d2' : (isCurrentUser ? '#000000' : '#495057'));
                var label = new Konva.Text({
                    x: margin.left + 8,
                    y: swimlaneY + swimlaneHeight / 2 - 6,
                    text: timeline.name,
                    fontSize: 11,
                    fontFamily: 'Arial',
                    fill: labelColour,
                    fontStyle: (isCurrentSpan || isCurrentUser) ? 'bold' : 'normal',
                    listening: true
                });
                if (timeline.id) {
                    label.on('click', function() {
                        window.location.href = '/spans/' + timeline.id;
                    });
                    label.on('mouseenter', function() {
                        this.setAttr('fill', '#007bff');
                        this.setAttr('textDecoration', 'underline');
                        document.body.style.cursor = 'pointer';
                        barLayer.draw();
                    });
                    label.on('mouseout', function() {
                        this.setAttr('fill', labelColour);
                        this.setAttr('textDecoration', '');
                        document.body.style.cursor = 'default';
                        barLayer.draw();
                    });
                }
                barLayer.add(label);

                if (visibleTimelineData.length > 1) {
                    addLaneHideControl(swimlaneY, function() {
                        hideSwimlane(timeline.id, timeline.name, isCurrentSpan);
                    });
                }
            });

            function addLaneHideControl(laneY, onHide) {
                var hideBtn = new Konva.Text({
                    x: width - margin.right - 16,
                    y: laneY + swimlaneHeight / 2 - 6,
                    text: '×',
                    fontSize: 14,
                    fontFamily: 'Arial',
                    fill: '#adb5bd',
                    fontStyle: 'bold',
                    listening: true
                });
                hideBtn.on('click', function(evt) {
                    evt.cancelBubble = true;
                    onHide();
                });
                hideBtn.on('mouseenter', function() {
                    this.setAttr('fill', '#dc3545');
                    document.body.style.cursor = 'pointer';
                    barLayer.draw();
                });
                hideBtn.on('mouseout', function() {
                    this.setAttr('fill', '#adb5bd');
                    document.body.style.cursor = 'default';
                    barLayer.draw();
                });
                barLayer.add(hideBtn);
            }

            function bindContextSpanHover(shape, highlight) {
                shape.setAttr('handlesOwnTooltip', true);
                shape.on('mouseenter mousemove', function(evt) {
                    emphasiseSpanShape(shape);
                    if (tooltipLocked) return;
                    var pos = stage.getPointerPosition();
                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                    var html = mode === 'relative'
                        ? '<strong>At age ' + hoverYear + '</strong>'
                        : '<strong>In ' + hoverYear + '</strong>';
                    var acts = findActivitiesAtTime(hoverYear, currentTimelineData || [], null, mode);
                    if (acts.length > 0) {
                        html += '<br/><br/>' + formatActivitiesWithDividers(acts, mode, hoverYear, highlight);
                    } else {
                        html += '<br/><br/><span style="color:#aaa;">No spans in view at this time</span>';
                    }
                    showTooltip(html, evt.evt);
                });
                shape.on('mouseout', function() {
                    restoreSpanShape(shape);
                    if (!tooltipLocked) hideTooltip();
                });
                shape.on('click', function(evt) {
                    if (tooltipLocked) return;
                    var pos = stage.getPointerPosition();
                    var hoverYear = hoverYearAt(pos ? pos.x : 0);
                    lockTooltip(evt.evt, function() {
                        var html = mode === 'relative'
                            ? '<strong>At age ' + hoverYear + '</strong>'
                            : '<strong>In ' + hoverYear + '</strong>';
                        var acts = findActivitiesAtTime(hoverYear, currentTimelineData || [], null, mode);
                        if (acts.length > 0) {
                            html += '<br/><br/>' + formatActivitiesWithDividers(acts, mode, hoverYear, highlight);
                        } else {
                            html += '<br/><br/><span style="color:#aaa;">No spans in view at this time</span>';
                        }
                        return html;
                    });
                });
            }

            if (eventsOverlayVisible) {
                var eventsLaneIndex = 0;
                var eventsSwimlaneY = margin.top + eventsLaneIndex * (swimlaneHeight + swimlaneSpacing);
                var eventsBars = (eventsOverlayData && Array.isArray(eventsOverlayData.bars)) ? eventsOverlayData.bars : [];

                backgroundLayer.add(new Konva.Rect({
                    x: margin.left,
                    y: eventsSwimlaneY,
                    width: contentWidth,
                    height: swimlaneHeight,
                    fill: '#f0f4f8',
                    stroke: '#dee2e6',
                    strokeWidth: 1,
                    cornerRadius: 4
                }));

                var eventsLabel = new Konva.Text({
                    x: margin.left + 8,
                    y: eventsSwimlaneY + swimlaneHeight / 2 - 6,
                    text: 'Events',
                    fontSize: 11,
                    fontFamily: 'Arial',
                    fill: '#495057',
                    fontStyle: 'bold',
                    listening: false
                });
                barLayer.add(eventsLabel);
                addLaneHideControl(eventsSwimlaneY, function() { hideOptionalLane('events'); });

                if (eventsBars.length === 0) {
                    barLayer.add(new Konva.Text({
                        x: margin.left + 140,
                        y: eventsSwimlaneY + swimlaneHeight / 2 - 5,
                        text: 'No events in range',
                        fontSize: 10,
                        fontFamily: 'Arial',
                        fill: '#6c757d',
                        listening: false
                    }));
                }

                eventsBars.forEach(function(eventBar) {
                    var startValue = fractionalYear(eventBar.start_year, eventBar.start_month, eventBar.start_day);
                    var endValue = eventBar.end_year
                        ? fractionalYearToEnd(eventBar.end_year, eventBar.end_month, eventBar.end_day)
                        : calendarTodayValue();
                    var clipStart = leaderClipRange ? leaderClipRange.start : timeRange.start;
                    var clipEnd = leaderClipRange ? leaderClipRange.end : timeRange.end;
                    startValue = Math.max(clipStart, startValue);
                    endValue = Math.min(clipEnd, endValue);
                    if (endValue < startValue) return;

                    var centreY = eventsSwimlaneY + swimlaneHeight / 2;
                    var eventId = eventBar.event_id;

                    if (eventBar.is_short) {
                        var centreX = xForValue((startValue + endValue) / 2);
                        var diamondSize = 6;
                        var diamond = new Konva.Line({
                            points: [
                                centreX, centreY - diamondSize,
                                centreX + diamondSize, centreY,
                                centreX, centreY + diamondSize,
                                centreX - diamondSize, centreY
                            ],
                            closed: true,
                            fill: '#c62828',
                            stroke: 'white',
                            strokeWidth: 1,
                            opacity: 0.9,
                            listening: true
                        });
                        if (eventId) {
                            diamond.on('dblclick dbltap', function() {
                                window.location.href = '/spans/' + eventId;
                            });
                        }
                        bindContextSpanHover(diamond, {
                            connectionId: null,
                            timelineName: 'Events',
                            typeId: 'event_overlay',
                            targetId: eventId || null,
                            startYear: eventBar.start_year
                        });
                        barLayer.add(diamond);
                    } else {
                        var rect = new Konva.Rect({
                            x: xForValue(startValue),
                            y: eventsSwimlaneY + 2,
                            width: Math.max(1, xForValue(endValue) - xForValue(startValue)),
                            height: swimlaneHeight - 4,
                            fill: contextOverlayBarColour,
                            stroke: 'white',
                            strokeWidth: 1,
                            cornerRadius: 2,
                            opacity: 0.85,
                            listening: true
                        });
                        if (eventId) {
                            rect.on('dblclick dbltap', function() {
                                window.location.href = '/spans/' + eventId;
                            });
                        }
                        bindContextSpanHover(rect, {
                            connectionId: null,
                            timelineName: 'Events',
                            typeId: 'event_overlay',
                            targetId: eventId || null,
                            startYear: eventBar.start_year
                        });
                        barLayer.add(rect);
                    }
                });
            }

            if (pmOverlayVisible) {
                var pmLaneIndex = eventsOverlayVisible ? 1 : 0;
                var pmSwimlaneY = margin.top + pmLaneIndex * (swimlaneHeight + swimlaneSpacing);
                var pmBars = (pmOverlayData && Array.isArray(pmOverlayData.bars)) ? pmOverlayData.bars : [];

                backgroundLayer.add(new Konva.Rect({
                    x: margin.left,
                    y: pmSwimlaneY,
                    width: contentWidth,
                    height: swimlaneHeight,
                    fill: '#fff7e6',
                    stroke: '#dee2e6',
                    strokeWidth: 1,
                    cornerRadius: 4
                }));

                var pmLabel = new Konva.Text({
                    x: margin.left + 8,
                    y: pmSwimlaneY + swimlaneHeight / 2 - 6,
                    text: 'Prime Ministers',
                    fontSize: 11,
                    fontFamily: 'Arial',
                    fill: '#7a5200',
                    fontStyle: 'bold',
                    listening: false
                });
                barLayer.add(pmLabel);
                addLaneHideControl(pmSwimlaneY, function() { hideOptionalLane('prime_ministers'); });

                if (pmBars.length === 0) {
                    barLayer.add(new Konva.Text({
                        x: margin.left + 140,
                        y: pmSwimlaneY + swimlaneHeight / 2 - 5,
                        text: 'No PMs in range',
                        fontSize: 10,
                        fontFamily: 'Arial',
                        fill: '#6c757d',
                        listening: false
                    }));
                }

                pmBars.forEach(function(pmBar) {
                    var startYear = Math.max(
                        leaderClipRange ? leaderClipRange.start : timeRange.start,
                        pmBar.start_year
                    );
                    var endYear = Math.min(
                        leaderClipRange ? leaderClipRange.end : timeRange.end,
                        pmBar.end_year || calendarTodayValue()
                    );
                    if (endYear < startYear) return;
                    var rect = new Konva.Rect({
                        x: xForValue(startYear),
                        y: pmSwimlaneY + 2,
                        width: Math.max(1, xForValue(endYear) - xForValue(startYear)),
                        height: swimlaneHeight - 4,
                        fill: contextOverlayBarColour,
                        stroke: 'white',
                        strokeWidth: 1,
                        cornerRadius: 2,
                        opacity: 0.85,
                        listening: true
                    });

                    if (pmBar.person_id) {
                        rect.on('dblclick dbltap', function() {
                            window.location.href = '/spans/' + pmBar.person_id;
                        });
                    }
                    bindContextSpanHover(rect, {
                        connectionId: null,
                        timelineName: 'Prime Ministers',
                        typeId: 'prime_minister_overlay',
                        targetId: pmBar.person_id || null,
                        startYear: pmBar.start_year
                    });

                    barLayer.add(rect);
                });
            }

            if (presidentOverlayVisible) {
                var presidentLaneIndex = (eventsOverlayVisible ? 1 : 0) + (pmOverlayVisible ? 1 : 0);
                var presidentSwimlaneY = margin.top + presidentLaneIndex * (swimlaneHeight + swimlaneSpacing);
                var presidentBars = (presidentOverlayData && Array.isArray(presidentOverlayData.bars)) ? presidentOverlayData.bars : [];

                backgroundLayer.add(new Konva.Rect({
                    x: margin.left,
                    y: presidentSwimlaneY,
                    width: contentWidth,
                    height: swimlaneHeight,
                    fill: '#eef7ff',
                    stroke: '#dee2e6',
                    strokeWidth: 1,
                    cornerRadius: 4
                }));

                var presidentLabel = new Konva.Text({
                    x: margin.left + 8,
                    y: presidentSwimlaneY + swimlaneHeight / 2 - 6,
                    text: 'US Presidents',
                    fontSize: 11,
                    fontFamily: 'Arial',
                    fill: '#0b4f8a',
                    fontStyle: 'bold',
                    listening: false
                });
                barLayer.add(presidentLabel);
                addLaneHideControl(presidentSwimlaneY, function() { hideOptionalLane('presidents'); });

                if (presidentBars.length === 0) {
                    barLayer.add(new Konva.Text({
                        x: margin.left + 140,
                        y: presidentSwimlaneY + swimlaneHeight / 2 - 5,
                        text: 'No US Presidents in range',
                        fontSize: 10,
                        fontFamily: 'Arial',
                        fill: '#6c757d',
                        listening: false
                    }));
                }

                presidentBars.forEach(function(presidentBar) {
                    var startYear = Math.max(
                        leaderClipRange ? leaderClipRange.start : timeRange.start,
                        presidentBar.start_year
                    );
                    var endYear = Math.min(
                        leaderClipRange ? leaderClipRange.end : timeRange.end,
                        presidentBar.end_year || calendarTodayValue()
                    );
                    if (endYear < startYear) return;
                    var rect = new Konva.Rect({
                        x: xForValue(startYear),
                        y: presidentSwimlaneY + 2,
                        width: Math.max(1, xForValue(endYear) - xForValue(startYear)),
                        height: swimlaneHeight - 4,
                        fill: contextOverlayBarColour,
                        stroke: 'white',
                        strokeWidth: 1,
                        cornerRadius: 2,
                        opacity: 0.85,
                        listening: true
                    });

                    if (presidentBar.person_id) {
                        rect.on('dblclick dbltap', function() {
                            window.location.href = '/spans/' + presidentBar.person_id;
                        });
                    }
                    bindContextSpanHover(rect, {
                        connectionId: null,
                        timelineName: 'US Presidents',
                        typeId: 'president_overlay',
                        targetId: presidentBar.person_id || null,
                        startYear: presidentBar.start_year
                    });

                    barLayer.add(rect);
                });
            }

            var timelineTopY = margin.top;
            var timelineBottomY = margin.top + (totalSwimlanes * (swimlaneHeight + swimlaneSpacing)) - swimlaneSpacing;

            function showTimelineAreaTooltip(evt, hoverYear) {
                var tooltipContent = mode === 'relative'
                    ? '<strong>At age ' + hoverYear + '</strong>'
                    : '<strong>In ' + hoverYear + '</strong>';

                var concurrentActivities = findActivitiesAtTime(hoverYear, currentTimelineData || [], null, mode);
                if (concurrentActivities.length > 0) {
                    tooltipContent += '<br/><br/>' + formatActivitiesWithDividers(concurrentActivities, mode, hoverYear);
                } else {
                    tooltipContent += '<br/><br/><span style="color:#aaa;">No spans in view at this time</span>';
                }

                showTooltip(tooltipContent, evt);
            }

            // Global timeline-area tooltip trigger so leader lanes and empty areas
            // participate in the same concurrent-activity tooltip behaviour.
            stage.off('mousemove.timelineArea');
            stage.off('mouseleave.timelineArea');
            stage.off('click.timelineArea');

            stage.on('mousemove.timelineArea', function(evt) {
                if (tooltipLocked) return;

                var target = evt.target;
                var targetAttrs = target && target.attrs ? target.attrs : {};
                // Keep existing per-bar tooltip behaviour for connection bars.
                if (targetAttrs.connectionData || targetAttrs.timelineData || targetAttrs.handlesOwnTooltip) return;

                var pointer = stage.getPointerPosition();
                if (!pointer) return;
                if (pointer.x < margin.left || pointer.x > (width - margin.right)) {
                    hideTooltip();
                    return;
                }
                if (pointer.y < timelineTopY || pointer.y > timelineBottomY) {
                    hideTooltip();
                    return;
                }

                var hoverYear = hoverYearAt(pointer.x);
                showTimelineAreaTooltip(evt.evt, hoverYear);
            });

            stage.on('mouseleave.timelineArea', function() {
                if (!tooltipLocked) hideTooltip();
            });

            stage.on('click.timelineArea', function(evt) {
                if (tooltipLocked) return;

                var target = evt.target;
                var targetAttrs = target && target.attrs ? target.attrs : {};
                if (targetAttrs.connectionData || targetAttrs.timelineData || targetAttrs.handlesOwnTooltip) return;

                var pointer = stage.getPointerPosition();
                if (!pointer) return;
                if (pointer.x < margin.left || pointer.x > (width - margin.right)) return;
                if (pointer.y < timelineTopY || pointer.y > timelineBottomY) return;

                var hoverYear = hoverYearAt(pointer.x);
                lockTooltip(evt.evt, function() {
                    var tooltipContent = mode === 'relative'
                        ? '<strong>At age ' + hoverYear + '</strong>'
                        : '<strong>In ' + hoverYear + '</strong>';
                    var concurrentActivities = findActivitiesAtTime(hoverYear, currentTimelineData || [], null, mode);
                    if (concurrentActivities.length > 0) {
                        tooltipContent += '<br/><br/>' + formatActivitiesWithDividers(concurrentActivities, mode, hoverYear);
                    } else {
                        tooltipContent += '<br/><br/><span style="color:#aaa;">No spans in view at this time</span>';
                    }
                    return tooltipContent;
                });
            });

            var axisY = adjustedHeight - margin.bottom - nowScrubberBandHeight - createdCaptionReserve;
            axisLabelValues(timeRange.start, timeRange.end).forEach(function(value) {
                var x = xForValue(value);
                var labelText = mode === 'absolute' ? String(value) : 'Age ' + value;
                var labelWidth = mode === 'absolute' ? 36 : 52;
                axisLayer.add(new Konva.Line({
                    points: [x, axisY, x, axisY + 5],
                    stroke: '#333',
                    strokeWidth: 1
                }));
                axisLayer.add(new Konva.Text({
                    x: Math.max(0, Math.min(width - labelWidth, x - labelWidth / 2)),
                    y: axisY + 8,
                    text: labelText,
                    fontSize: 10,
                    fontFamily: 'Arial',
                    fill: '#333',
                    width: labelWidth,
                    align: 'center'
                }));
            });
            axisLayer.add(new Konva.Line({
                points: [margin.left, axisY, width - margin.right, axisY],
                stroke: '#333',
                strokeWidth: 1
            }));

            if (nowScrubMode !== mode) {
                nowScrubValue = null;
                nowScrubMode = mode;
            }

            function naturalNowValue() {
                if (mode === 'absolute') {
                    return calendarTodayValue();
                }
                if (!currentUserSpanId) return null;
                var userTimeline = timelineData.find(function(t) { return t.id === currentUserSpanId; });
                if (userTimeline && userTimeline.timeline && userTimeline.timeline.span && userTimeline.timeline.span.start_year) {
                    return new Date().getFullYear() - userTimeline.timeline.span.start_year;
                }
                return null;
            }

            function clampScrubValue(value) {
                return Math.max(timeRange.start, Math.min(timeRange.end, value));
            }

            function clampScrubX(x) {
                return Math.max(margin.left, Math.min(width - margin.right, x));
            }

            function milestoneValue(milestone) {
                return mode === 'relative' ? milestone.relative : milestone.absolute;
            }

            function visibleMilestones() {
                var milestones = renderedMilestones.filter(function(milestone) {
                    var value = milestoneValue(milestone);
                    return value != null && isFinite(value) && value >= timeRange.start && value <= timeRange.end;
                });
                var nowValue = naturalNowValue();
                if (nowValue != null && isFinite(nowValue)) {
                    var clampedNow = clampScrubValue(nowValue);
                    var nowAlreadyMarked = milestones.some(function(milestone) {
                        return Math.abs(milestoneValue(milestone) - clampedNow) < 0.05;
                    });
                    if (!nowAlreadyMarked && clampedNow >= timeRange.start && clampedNow <= timeRange.end) {
                        milestones.push({
                            id: 'now',
                            absolute: clampedNow,
                            relative: clampedNow,
                            absoluteYear: Math.round(clampedNow),
                            captionAbsolute: 'NOW',
                            captionRelative: 'NOW',
                            hint: 'Now'
                        });
                    }
                }
                milestones.sort(function(a, b) {
                    return milestoneValue(a) - milestoneValue(b);
                });
                return milestones;
            }

            var milestoneSnapPx = 16;

            function snappedScrubX(x) {
                var clamped = clampScrubX(x);
                var bestX = null;
                var bestDist = milestoneSnapPx;
                visibleMilestones().forEach(function(milestone) {
                    var milestoneX = xForValue(milestoneValue(milestone));
                    var dist = Math.abs(milestoneX - clamped);
                    if (dist <= bestDist) {
                        bestDist = dist;
                        bestX = milestoneX;
                    }
                });
                return bestX != null ? bestX : clamped;
            }

            function milestoneAtValue(value) {
                var match = null;
                var best = 0.02;
                visibleMilestones().forEach(function(milestone) {
                    var diff = Math.abs(milestoneValue(milestone) - value);
                    if (diff <= best) {
                        best = diff;
                        match = milestone;
                    }
                });
                return match;
            }

            function labelForScrubValue(value) {
                var rounded = Math.round(value);
                if (mode === 'relative') {
                    return 'Age ' + rounded;
                }
                if (timeTravelDate) {
                    return '';
                }
                var natural = naturalNowValue();
                if (natural != null && rounded === Math.round(natural)) {
                    return 'NOW';
                }
                return '';
            }

            var scrubberBandTop = axisY + margin.bottom;
            var bandInset = 6;
            var bandRectY = scrubberBandTop + bandInset;
            var bandRectHeight = nowScrubberBandHeight - (bandInset * 2);
            var trackY = bandRectY + (bandRectHeight / 2);
            var initialValue = nowScrubValue != null && isFinite(nowScrubValue)
                ? clampScrubValue(nowScrubValue)
                : (function() {
                    var natural = naturalNowValue();
                    return natural != null && isFinite(natural) ? clampScrubValue(natural) : timeRange.end;
                })();
            var nowX = clampScrubX(xForValue(initialValue));

            var trackHit = new Konva.Rect({
                x: margin.left,
                y: bandRectY,
                width: contentWidth,
                height: bandRectHeight,
                fill: '#f4f6f8',
                cornerRadius: 8,
                handlesOwnTooltip: true
            });
            axisLayer.add(trackHit);
            axisLayer.add(new Konva.Line({
                points: [margin.left, trackY, width - margin.right, trackY],
                stroke: '#ced4da',
                strokeWidth: 4,
                lineCap: 'round',
                listening: false
            }));

            var placedCaptions = [];
            var placedCreatedCaptions = [];
            var createdMarkerColour = getConnectionColor('created');
            var milestoneMarks = visibleMilestones().map(function(milestone) {
                return {
                    milestone: milestone,
                    x: xForValue(milestoneValue(milestone))
                };
            });
            var captionLaneBottom = scrubberBandTop - 4;
            var createdCaptionTop = bandRectY + bandRectHeight + 6;

            function bindMilestonePointer(shape, milestone, milestoneX) {
                shape.on('mouseenter', function(evt) {
                    var hint = jQuery('<div>').text(milestone.hint || '').html();
                    showTooltip('<strong>' + hint + '</strong>', evt.evt);
                });
                shape.on('mouseleave', function() {
                    if (!tooltipLocked) hideTooltip();
                });
                shape.on('mousedown touchstart', function(evt) {
                    evt.cancelBubble = true;
                    moveScrubberToX(milestoneX, true);
                });
            }

            function placeCreatedMilestone(milestone, milestoneX, captionText) {
                var markerY = trackY + 16;
                axisLayer.add(new Konva.Line({
                    points: [milestoneX, trackY + 6, milestoneX, markerY - 5],
                    stroke: createdMarkerColour,
                    strokeWidth: 1.5,
                    listening: false
                }));
                var dot = new Konva.Circle({
                    x: milestoneX,
                    y: markerY,
                    radius: 4,
                    fill: createdMarkerColour,
                    stroke: '#ffffff',
                    strokeWidth: 1,
                    handlesOwnTooltip: true,
                    hitFunc: function(context, shape) {
                        context.beginPath();
                        context.arc(0, 0, 12, 0, Math.PI * 2, true);
                        context.closePath();
                        context.fillStrokeShape(shape);
                    }
                });
                bindMilestonePointer(dot, milestone, milestoneX);
                axisLayer.add(dot);

                var caption = new Konva.Text({
                    text: captionText,
                    fontSize: 10,
                    fontFamily: 'Arial',
                    fill: createdMarkerColour,
                    align: 'center',
                    listening: false
                });
                var captionWidth = caption.width();
                var captionHeight = caption.height();
                function clampCaptionX(x) {
                    return Math.max(margin.left, Math.min(width - margin.right - captionWidth, x));
                }
                function overlaps(x, y) {
                    var right = x + captionWidth;
                    var bottom = y + captionHeight;
                    return placedCreatedCaptions.some(function(placed) {
                        return x < placed.right + 4 && right > placed.left - 4 && y < placed.bottom + 2 && bottom > placed.top - 2;
                    });
                }
                var captionX = clampCaptionX(milestoneX - (captionWidth / 2));
                var captionY = createdCaptionTop;
                var level = 0;
                while (overlaps(captionX, captionY) && level < 2) {
                    captionY += captionHeight + 3;
                    level += 1;
                }
                if (overlaps(captionX, captionY)) {
                    var blocker = placedCreatedCaptions.filter(function(placed) {
                        return captionY < placed.bottom + 2 && captionY + captionHeight > placed.top - 2;
                    }).sort(function(a, b) {
                        return Math.abs(a.left - captionX) - Math.abs(b.left - captionX);
                    })[0];
                    if (blocker) {
                        var shiftRight = blocker.right + 4 - captionX;
                        var shiftLeft = blocker.left - 4 - (captionX + captionWidth);
                        var candidates = [captionX + shiftRight, captionX + shiftLeft].map(clampCaptionX);
                        var bestX = null;
                        var bestDist = null;
                        candidates.forEach(function(nextX) {
                            if (milestoneX < nextX - 1 || milestoneX > nextX + captionWidth + 1) return;
                            if (overlaps(nextX, captionY)) return;
                            var dist = Math.abs((nextX + captionWidth / 2) - milestoneX);
                            if (bestDist == null || dist < bestDist) {
                                bestDist = dist;
                                bestX = nextX;
                            }
                        });
                        if (bestX != null) captionX = bestX;
                    }
                }
                caption.position({ x: captionX, y: captionY });
                placedCreatedCaptions.push({
                    left: captionX,
                    right: captionX + captionWidth,
                    top: captionY,
                    bottom: captionY + captionHeight
                });
                axisLayer.add(caption);
            }

            milestoneMarks.forEach(function(mark) {
                var milestone = mark.milestone;
                var milestoneX = mark.x;
                var captionText = mode === 'relative' ? milestone.captionRelative : milestone.captionAbsolute;
                if (isWorkMilestone(milestone)) {
                    placeCreatedMilestone(milestone, milestoneX, captionText);
                    return;
                }
                var tick = new Konva.Line({
                    points: [milestoneX, captionLaneBottom, milestoneX, trackY + 7],
                    stroke: '#adb5bd',
                    strokeWidth: 1,
                    hitStrokeWidth: 12,
                    handlesOwnTooltip: true
                });
                tick.on('mouseenter', function(evt) {
                    var hint = jQuery('<div>').text(milestone.hint || '').html();
                    showTooltip('<strong>' + hint + '</strong>', evt.evt);
                });
                tick.on('mouseleave', function() {
                    if (!tooltipLocked) hideTooltip();
                });
                tick.on('mousedown touchstart', function(evt) {
                    evt.cancelBubble = true;
                    moveScrubberToX(milestoneX, true);
                });
                axisLayer.add(tick);
                if (milestone.id === 'now') return;
                var caption = new Konva.Text({
                    text: captionText,
                    fontSize: 10,
                    fontFamily: 'Arial',
                    fill: '#868e96',
                    align: 'center',
                    listening: false
                });
                var captionWidth = caption.width();
                var captionHeight = caption.height();
                function clampCaptionX(x) {
                    return Math.max(margin.left, Math.min(width - margin.right - captionWidth, x));
                }
                function overlaps(x, y) {
                    var right = x + captionWidth;
                    var bottom = y + captionHeight;
                    return placedCaptions.some(function(placed) {
                        return x < placed.right + 4 && right > placed.left - 4 && y < placed.bottom + 2 && bottom > placed.top - 2;
                    });
                }
                var captionX = clampCaptionX(milestoneX - (captionWidth / 2));
                var captionY = captionLaneBottom - captionHeight;
                if (overlaps(captionX, captionY) && captionText.indexOf(' ') !== -1) {
                    caption.text(captionText.replace(' ', '\n'));
                    captionWidth = caption.width();
                    captionHeight = caption.height();
                    captionX = clampCaptionX(milestoneX - (captionWidth / 2));
                    captionY = captionLaneBottom - captionHeight;
                }
                var minCaptionY = axisY + 20;
                var level = 0;
                while (overlaps(captionX, captionY) && captionY - (captionHeight + 4) >= minCaptionY && level < 2) {
                    captionY -= captionHeight + 4;
                    level += 1;
                }
                if (overlaps(captionX, captionY)) {
                    var blocker = placedCaptions.filter(function(placed) {
                        return captionY < placed.bottom + 2 && captionY + captionHeight > placed.top - 2;
                    }).sort(function(a, b) {
                        return Math.abs(a.left - captionX) - Math.abs(b.left - captionX);
                    })[0];
                    if (blocker) {
                        var shiftRight = blocker.right + 4 - captionX;
                        var shiftLeft = blocker.left - 4 - (captionX + captionWidth);
                        var candidates = [captionX + shiftRight, captionX + shiftLeft].map(clampCaptionX);
                        var bestX = null;
                        var bestDist = null;
                        candidates.forEach(function(nextX) {
                            if (milestoneX < nextX - 1 || milestoneX > nextX + captionWidth + 1) return;
                            if (overlaps(nextX, captionY)) return;
                            var dist = Math.abs((nextX + captionWidth / 2) - milestoneX);
                            if (bestDist == null || dist < bestDist) {
                                bestDist = dist;
                                bestX = nextX;
                            }
                        });
                        if (bestX != null) captionX = bestX;
                    }
                }
                caption.position({ x: captionX, y: captionY });
                placedCaptions.push({
                    left: captionX,
                    right: captionX + captionWidth,
                    top: captionY,
                    bottom: captionY + captionHeight,
                    y: captionY
                });
                axisLayer.add(caption);
            });

            var nowGroup = new Konva.Group({
                x: nowX,
                y: 0,
                draggable: true,
                dragBoundFunc: function(pos) {
                    return { x: snappedScrubX(pos.x), y: 0 };
                }
            });
            nowGroup.add(new Konva.Line({
                points: [0, margin.top, 0, axisY],
                stroke: '#ffffff',
                strokeWidth: 5,
                listening: false,
                opacity: 0.95
            }));
            nowGroup.add(new Konva.Line({
                points: [0, margin.top, 0, axisY],
                stroke: '#dc3545',
                strokeWidth: 2.5,
                listening: false
            }));
            nowGroup.add(new Konva.Line({
                points: [0, axisY, 0, trackY],
                stroke: '#dc3545',
                strokeWidth: 2.5,
                hitStrokeWidth: 22,
                handlesOwnTooltip: true
            }));
            nowGroup.add(new Konva.Circle({
                x: 0,
                y: trackY,
                radius: 11,
                fill: '#dc3545',
                stroke: '#ffffff',
                strokeWidth: 2,
                shadowColor: 'rgba(220, 53, 69, 0.45)',
                shadowBlur: 4,
                shadowOffsetY: 1,
                handlesOwnTooltip: true,
                hitFunc: function(context, shape) {
                    context.beginPath();
                    context.arc(0, 0, 18, 0, Math.PI * 2, true);
                    context.closePath();
                    context.fillStrokeShape(shape);
                }
            }));
            nowGroup.add(new Konva.Line({
                points: [-3, trackY - 4, -3, trackY + 4],
                stroke: '#ffffff',
                strokeWidth: 1.5,
                lineCap: 'round',
                listening: false
            }));
            nowGroup.add(new Konva.Line({
                points: [0, trackY - 4, 0, trackY + 4],
                stroke: '#ffffff',
                strokeWidth: 1.5,
                lineCap: 'round',
                listening: false
            }));
            nowGroup.add(new Konva.Line({
                points: [3, trackY - 4, 3, trackY + 4],
                stroke: '#ffffff',
                strokeWidth: 1.5,
                lineCap: 'round',
                listening: false
            }));

            var sideLabel = new Konva.Text({
                x: 16,
                y: trackY - 6,
                text: labelForScrubValue(initialValue),
                fontSize: 12,
                fontFamily: 'Arial',
                fill: '#dc3545',
                fontStyle: 'bold',
                listening: false
            });
            nowGroup.add(sideLabel);
            axisLayer.add(nowGroup);

            function adjacentMilestone(direction) {
                var current = valueForX(nowGroup.x());
                var milestones = visibleMilestones();
                var target = null;
                var epsilon = 0.05;
                if (direction < 0) {
                    milestones.forEach(function(milestone) {
                        if (milestoneValue(milestone) < current - epsilon) target = milestone;
                    });
                } else {
                    milestones.some(function(milestone) {
                        if (milestoneValue(milestone) > current + epsilon) {
                            target = milestone;
                            return true;
                        }
                    });
                }
                return target;
            }

            function pointerInSliderBar() {
                var pointer = stage.getPointerPosition();
                if (!pointer) return false;
                return pointer.x >= margin.left && pointer.x <= width - margin.right
                    && pointer.y >= bandRectY && pointer.y <= bandRectY + bandRectHeight;
            }

            var skipArrowGap = 28;

            function makeSkipArrow(direction) {
                var group = new Konva.Group({
                    x: nowGroup.x() + (direction * skipArrowGap),
                    y: trackY,
                    visible: false,
                    handlesOwnTooltip: true
                });
                group.add(new Konva.Circle({
                    radius: 8,
                    fill: '#ffffff',
                    stroke: '#343a40',
                    strokeWidth: 1
                }));
                group.add(new Konva.Line({
                    points: direction < 0 ? [1.5, -3, -2.5, 0, 1.5, 3] : [-1.5, -3, 2.5, 0, -1.5, 3],
                    stroke: '#343a40',
                    strokeWidth: 1.5,
                    lineCap: 'round',
                    lineJoin: 'round',
                    listening: false
                }));
                group.on('mouseenter', function() { setScrubCursor('pointer'); });
                group.on('mouseleave', function() {
                    if (pointerInSliderBar()) setScrubCursor('ew-resize');
                });
                group.on('mousedown touchstart', function(evt) {
                    evt.cancelBubble = true;
                    var target = adjacentMilestone(direction);
                    if (!target) return;
                    moveScrubberToX(xForValue(milestoneValue(target)), true);
                });
                group.on('click tap', function(evt) { evt.cancelBubble = true; });
                return group;
            }

            var leftSkipArrow = makeSkipArrow(-1);
            var rightSkipArrow = makeSkipArrow(1);
            var sliderBarHover = false;
            axisLayer.add(leftSkipArrow);
            axisLayer.add(rightSkipArrow);

            function refreshSkipArrows() {
                leftSkipArrow.x(nowGroup.x() - skipArrowGap);
                rightSkipArrow.x(nowGroup.x() + skipArrowGap);
                var leftOn = sliderBarHover && !!adjacentMilestone(-1);
                var rightOn = sliderBarHover && !!adjacentMilestone(1);
                if (leftSkipArrow.visible() === leftOn && rightSkipArrow.visible() === rightOn) {
                    axisLayer.batchDraw();
                    return;
                }
                leftSkipArrow.visible(leftOn);
                rightSkipArrow.visible(rightOn);
                axisLayer.batchDraw();
            }

            function publishTimelineMarker(value) {
                if (!window.jQuery) return;
                var matched = milestoneAtValue(value);
                var natural = naturalNowValue();
                var atNow = natural != null && isFinite(natural) && Math.abs(value - natural) < 0.05;
                jQuery(document).trigger('lifespan:timeline-marker', {
                    spanId: String(spanId),
                    mode: mode,
                    value: value,
                    atNow: atNow,
                    hasPrevious: !!adjacentMilestone(-1),
                    hasNext: !!adjacentMilestone(1),
                    milestone: matched ? {
                        id: matched.id,
                        kind: matched.kind || null,
                        absolute: matched.absolute,
                        workDate: matched.workDate || null,
                        works: matched.works || [],
                        creatorName: matched.creatorName || null,
                        creatorState: matched.creatorState || null,
                        creatorType: matched.creatorType || null,
                        creatorBirth: matched.creatorBirth || null,
                        sourceSpanId: matched.sourceSpanId || null,
                        caption: mode === 'relative' ? matched.captionRelative : matched.captionAbsolute
                    } : null
                });
            }

            function milestoneStep(direction) {
                var target = adjacentMilestone(direction < 0 ? -1 : 1);
                if (!target) return false;
                moveScrubberToX(xForValue(milestoneValue(target)), true);
                return true;
            }

            jQuery(document).off('lifespan:timeline-skip.combined' + spanIdSafe).on('lifespan:timeline-skip.combined' + spanIdSafe, function(event, detail) {
                if (!detail || String(detail.spanId) !== String(spanId)) return;
                milestoneStep(detail.direction);
            });
            jQuery(document).off('keydown.timelineMilestones' + spanIdSafe).on('keydown.timelineMilestones' + spanIdSafe, function(event) {
                if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
                if (event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;
                var focused = event.target;
                var tag = focused && focused.tagName ? focused.tagName.toLowerCase() : '';
                if (tag === 'input' || tag === 'textarea' || tag === 'select' || (focused && focused.isContentEditable)) return;
                if (jQuery('.modal.show, .dropdown-menu.show').length) return;
                if (!milestoneStep(event.key === 'ArrowLeft' ? -1 : 1)) return;
                event.preventDefault();
            });
            jQuery(document).off('lifespan:timeline-now.combined' + spanIdSafe).on('lifespan:timeline-now.combined' + spanIdSafe, function(event, detail) {
                if (!detail || String(detail.spanId) !== String(spanId)) return;
                var natural = naturalNowValue();
                var value = natural != null && isFinite(natural) ? clampScrubValue(natural) : timeRange.end;
                moveScrubberToX(xForValue(value), true, true);
            });

            function updateScrubLabels(value) {
                publishTimelineMarker(value);
                var text = labelForScrubValue(value);
                sideLabel.text(text);
                sideLabel.visible(text !== '');
                if (!text) return;
                var roomRight = (width - 4) - nowGroup.x();
                var sideW = sideLabel.width();
                var labelGap = skipArrowGap + 14;
                sideLabel.x(roomRight < sideW + labelGap ? -(sideW + labelGap) : labelGap);
            }

            function placeScrubberAt(value, releaseToNatural) {
                nowScrubValue = releaseToNatural ? null : value;
                nowGroup.x(xForValue(value));
                updateScrubLabels(value);
                refreshSkipArrows();
                axisLayer.batchDraw();
            }

            function moveScrubberToX(x, animate, releaseToNatural) {
                stopScrubAnimation();
                var snappedX = snappedScrubX(x);
                var value = clampScrubValue(valueForX(snappedX));
                var targetX = xForValue(value);
                if (!animate || Math.abs(nowGroup.x() - targetX) < 1) {
                    placeScrubberAt(value, releaseToNatural);
                    return;
                }
                var distance = Math.abs(targetX - nowGroup.x());
                var duration = Math.min(0.65, Math.max(0.22, distance / 1600));
                var tween = new Konva.Tween({
                    node: nowGroup,
                    duration: duration,
                    x: targetX,
                    easing: Konva.Easings.EaseInOut,
                    onUpdate: function() {
                        var current = clampScrubValue(valueForX(nowGroup.x()));
                        nowScrubValue = current;
                        updateScrubLabels(current);
                        refreshSkipArrows();
                    },
                    onFinish: function() {
                        if (activeScrubTween !== tween) return;
                        activeScrubTween = null;
                        placeScrubberAt(value, releaseToNatural);
                    }
                });
                activeScrubTween = tween;
                tween.play();
            }

            updateScrubLabels(initialValue);

            var trackPointerDown = false;
            var trackDragOrigin = null;
            function endTrackPointer() {
                if (!trackPointerDown) return;
                var origin = trackDragOrigin;
                trackPointerDown = false;
                trackDragOrigin = null;
                setScrubCursor('crosshair');
                if (origin && !origin.dragged) {
                    moveScrubberToX(origin.x, true);
                }
                refreshSkipArrows();
            }
            if (nowScrubDocPointerUp) {
                document.removeEventListener('mouseup', nowScrubDocPointerUp);
                document.removeEventListener('touchend', nowScrubDocPointerUp);
            }
            nowScrubDocPointerUp = function() {
                endTrackPointer();
            };
            document.addEventListener('mouseup', nowScrubDocPointerUp);
            document.addEventListener('touchend', nowScrubDocPointerUp);
            trackHit.on('mousedown touchstart', function(evt) {
                evt.cancelBubble = true;
                trackPointerDown = true;
                var pointer = stage.getPointerPosition();
                trackDragOrigin = pointer ? { x: pointer.x, y: pointer.y, dragged: false } : null;
            });
            stage.on('mousemove.nowScrub touchmove.nowScrub', function() {
                if (!trackPointerDown || !trackDragOrigin) return;
                var pointer = stage.getPointerPosition();
                if (!pointer) return;
                if (!trackDragOrigin.dragged) {
                    var dx = pointer.x - trackDragOrigin.x;
                    var dy = pointer.y - trackDragOrigin.y;
                    if ((dx * dx) + (dy * dy) < 9) return;
                    trackDragOrigin.dragged = true;
                    stopScrubAnimation();
                }
                moveScrubberToX(pointer.x, false);
            });
            stage.on('mouseup.nowScrub touchend.nowScrub', function() {
                endTrackPointer();
            });
            stage.on('mousemove.skipArrows', function() {
                var inside = pointerInSliderBar();
                if (inside === sliderBarHover) return;
                sliderBarHover = inside;
                refreshSkipArrows();
            });
            stage.on('mouseleave.skipArrows', function() {
                if (!sliderBarHover) return;
                sliderBarHover = false;
                refreshSkipArrows();
            });

            function setScrubCursor(cursor) {
                if (stage && stage.container()) stage.container().style.cursor = cursor;
            }
            trackHit.on('mouseenter', function() { setScrubCursor('ew-resize'); });
            trackHit.on('mouseleave', function() {
                if (!trackPointerDown && !nowGroup.isDragging()) setScrubCursor('crosshair');
            });
            nowGroup.on('mouseenter', function() { setScrubCursor('grab'); });
            nowGroup.on('mouseleave', function() {
                if (!nowGroup.isDragging()) setScrubCursor('crosshair');
            });
            nowGroup.on('dragstart', function() {
                stopScrubAnimation();
                setScrubCursor('grabbing');
            });
            nowGroup.on('dragmove', function() {
                var value = clampScrubValue(valueForX(nowGroup.x()));
                nowScrubValue = value;
                updateScrubLabels(value);
                refreshSkipArrows();
            });
            nowGroup.on('dragend', function() {
                var value = clampScrubValue(valueForX(nowGroup.x()));
                nowScrubValue = value;
                nowGroup.x(xForValue(value));
                updateScrubLabels(value);
                setScrubCursor('grab');
                refreshSkipArrows();
                axisLayer.batchDraw();
            });
            nowGroup.on('dblclick dbltap', function(evt) {
                evt.cancelBubble = true;
                var natural = naturalNowValue();
                var value = natural != null && isFinite(natural) ? clampScrubValue(natural) : timeRange.end;
                moveScrubberToX(xForValue(value), true, true);
            });

            if (!$tooltip) {
                $tooltip = jQuery('<div></div>').css({
                    position: 'absolute',
                    background: 'rgba(0, 0, 0, 0.8)',
                    color: 'white',
                    padding: '8px',
                    'border-radius': '4px',
                    'font-size': '12px',
                    'pointer-events': 'none',
                    opacity: 0,
                    'z-index': 9999,
                    'max-width': '320px'
                }).appendTo('body');
            }

            setupModeToggle(timelineData, currentSpan, currentUserSpanId);
            updateSwimlanePanel();

            var contentBottom = bandRectY + bandRectHeight;
            placedCreatedCaptions.forEach(function(placed) {
                if (placed.bottom > contentBottom) contentBottom = placed.bottom;
            });
            var fittedHeight = Math.ceil(contentBottom + 8);
            if (fittedHeight < stage.height()) {
                stage.height(fittedHeight);
                container.style.height = fittedHeight + 'px';
            }

            backgroundLayer.draw();
            barLayer.draw();
            axisLayer.draw();
        }

        function initializeCombinedTimeline() {
            var container = document.getElementById('timeline-combined-container-' + spanId);
            var spinner = document.getElementById('timeline-combined-spinner-' + spanId);
            if (!container) return;

            var spanFallback = { span: { id: spanId, name: spanName, start_year: null, end_year: null }, connections: [] };
            var connectionsFallback = { span: { id: spanId, name: spanName, start_year: null, end_year: null }, connections: [] };

            loadCurrentSpanTimelinePayloads().then(function(results) {
                var currentSpanData = results[0];
                var objectConnectionsData = results[1];
                var subjectConnectionsData = results[2];
                var duringConnectionsData = results[3];

                if (!objectConnectionsData || !Array.isArray(objectConnectionsData.connections)) objectConnectionsData = connectionsFallback;
                if (!subjectConnectionsData || !Array.isArray(subjectConnectionsData.connections)) subjectConnectionsData = connectionsFallback;
                if (!duringConnectionsData || !Array.isArray(duringConnectionsData.connections)) duringConnectionsData = connectionsFallback;
                if (!currentSpanData || !currentSpanData.span) currentSpanData = spanFallback;

                var subjects = [];
                var seen = {};
                var combinedConnections = (objectConnectionsData.connections || []).concat(subjectConnectionsData.connections || []);
                combinedConnections.forEach(function(conn) {
                    if (conn.target_type === 'connection' || conn.target_type === 'note') return;
                    if (conn.target_type !== 'person') return;
                    if (conn.target_type === 'thing' && conn.target_metadata && (conn.target_metadata.subtype === 'photo' || conn.target_metadata.subtype === 'set')) return;
                    if (!conn.start_year) return;
                    if (!seen[conn.target_id]) {
                        seen[conn.target_id] = true;
                        subjects.push(conn.target_id);
                    }
                });

                var allSubjectIds = subjects.slice();
                var shouldIncludeUserSpan = currentUserSpanId && currentUserSpanId !== spanId;
                if (shouldIncludeUserSpan) allSubjectIds.push(currentUserSpanId);

                var personalSeed = shouldIncludeUserSpan ? loadTimelineSeedFor(currentUserSpanId) : null;
                var personalSwimlane = swimlaneFromSeed(personalSeed, currentUserSpanId, 'You', true);

                var timelineData = [];
                if (shouldIncludeUserSpan) {
                    timelineData.push(personalSwimlane || { id: currentUserSpanId, name: 'You', timeline: null, isCurrentSpan: false, isCurrentUser: true });
                }

                var roleOccupancies = (objectConnectionsData.connections || []).filter(function(c) { return c.type_id === 'has_role'; });
                timelineData.push({
                    id: spanId,
                    name: currentSpanData.span.name,
                    timeline: currentSpanData,
                    duringConnections: duringConnectionsData.connections || [],
                    roleOccupancies: roleOccupancies,
                    isCurrentSpan: true,
                    isCurrentUser: false
                });

                var subjectIdsToFetch = allSubjectIds.filter(function(id) { return id !== currentUserSpanId && id !== spanId; });
                var allIdsToFetch = shouldIncludeUserSpan && !personalSwimlane ? [currentUserSpanId].concat(subjectIdsToFetch) : subjectIdsToFetch;

                function finishRender(td) {
                    var swimlaneHeight = 20;
                    var swimlaneSpacing = 10;
                    var swimlaneBottomMargin = 30;
                    var margin = { top: 8, right: 20, bottom: 52, left: 20 };
                    var totalSwimlanes = td.length;
                    var totalHeight = totalSwimlanes * (swimlaneHeight + swimlaneSpacing) - swimlaneSpacing + swimlaneBottomMargin;
                    var adjustedHeight = totalHeight + margin.top + margin.bottom + nowScrubberBandHeight + createdCaptionReserve;

                    container.style.height = '60px';
                    if (spinner) spinner.style.display = 'none';
                    container.style.height = adjustedHeight + 'px';

                    setTimeout(function() {
                        connectionTypeFilters = {};
                        applyStoredHiddenLanes(td);
                        updateSwimlanePanel();
                        renderKonvaTimeline(td, currentSpanData.span, 'absolute', currentUserSpanId);
                        setupModeToggle(td, currentSpanData.span, currentUserSpanId);
                        restoreRememberedBands();
                    }, 50);
                }

                if (allIdsToFetch.length > 0) {
                    var BATCH_SIZE = 100;
                    var batches = [];
                    for (var i = 0; i < allIdsToFetch.length; i += BATCH_SIZE) {
                        batches.push(allIdsToFetch.slice(i, i + BATCH_SIZE));
                    }
                    var csrfToken = document.querySelector('meta[name="csrf-token"]') ? document.querySelector('meta[name="csrf-token"]').getAttribute('content') : '';

                    Promise.all(batches.map(function(batch) {
                        return $.ajax({
                            url: '/api/spans/batch-timeline',
                            method: 'POST',
                            contentType: 'application/json',
                            dataType: 'json',
                            headers: {
                                'X-CSRF-TOKEN': csrfToken
                            },
                            data: JSON.stringify({ span_ids: batch })
                        }).then(function(data) {
                            return data.results || {};
                        }, function() {
                            return {};
                        });
                    })).then(function(batchResults) {
                        var allResults = {};
                        batchResults.forEach(function(br) { Object.assign(allResults, br); });

                        allIdsToFetch.forEach(function(sid) {
                            var result = allResults[sid];
                            if (!result) return;
                            var spanDatesPresent = result.span && (result.span.start_year || result.span.end_year);
                            if (!spanDatesPresent) return;
                            var isUser = sid === currentUserSpanId;
                            var conn = combinedConnections.find(function(c) { return c.target_id === sid; });
                            var name = isUser ? 'You' : (conn ? conn.target_name : (result.span ? result.span.name : 'Unknown'));
                            var entry = {
                                id: sid,
                                name: name,
                                timeline: { span: result.span, connections: result.connections || [] },
                                duringConnections: result.during_connections || [],
                                isCurrentSpan: false,
                                isCurrentUser: isUser
                            };
                            if (sid === currentUserSpanId && timelineData[0] && timelineData[0].isCurrentUser) {
                                timelineData[0] = entry;
                            } else if (sid !== spanId) {
                                timelineData.push(entry);
                            }
                        });

                        timelineData.forEach(function(t) {
                            if (t.timeline && t.timeline.connections) {
                                t.timeline.connections.forEach(function(c) {
                                    if (c.nested_connections) {
                                        if (!t.duringConnections) t.duringConnections = [];
                                        t.duringConnections = t.duringConnections.concat(c.nested_connections);
                                    }
                                });
                            }
                        });

                        finishRender(timelineData);
                    }).catch(function() {
                        finishRender(timelineData);
                    });
                } else {
                    finishRender(timelineData);
                }
            }).catch(function(err) {
                console.error('Error loading combined timeline data:', err);
                if (container) {
                    container.innerHTML = '<div class="text-danger text-center py-4">Error loading combined timeline data</div>';
                }
            });
        }

        $(function() {
            bindTimelineResize();
            setTimeout(initializeCombinedTimeline, 100);
        });
    })();
    </script>
@endpush
