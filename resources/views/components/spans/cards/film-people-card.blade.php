@props(['span', 'precomputedConnections' => null])

@php
    // Inverse of the person films card: [film][features][person]
    if ($span->type_id !== 'thing' || ($span->metadata['subtype'] ?? null) !== 'film') {
        return;
    }

    if ($precomputedConnections instanceof \App\Support\PrecomputedSpanConnections) {
        $actorConnections = $precomputedConnections->getParentByType('features');
    } else {
        $actorConnections = $span->connectionsAsSubjectWithAccess(auth()->user())
            ->where('type_id', 'features')
            ->whereHas('child', function ($query) {
                $query->where('type_id', 'person');
            })
            ->with(['child'])
            ->get();
    }

    $actorConnections = $actorConnections
        ->filter(fn ($connection) => $connection->child && $connection->child->type_id === 'person')
        ->sortBy(function ($connection) {
            $created = $connection->created_at;
            $timestamp = $created instanceof \Carbon\CarbonInterface ? $created->getTimestamp() : PHP_INT_MAX;

            return sprintf('%010d-%s', $timestamp, $connection->child->name ?? '');
        })
        ->unique(fn ($connection) => $connection->child_id)
        ->values();

    if ($actorConnections->isEmpty()) {
        return;
    }

    $photoUrls = \App\Support\SpanShowLookups::firstFeaturedPhotoUrlBySpanId(
        $actorConnections->pluck('child_id')->filter()->unique()->all()
    );
@endphp

<div class="card mb-4" data-film-people-card>
    <div class="card-header d-flex justify-content-between align-items-center">
        <h6 class="card-title mb-0">
            <i class="bi bi-people me-2"></i>
            People
        </h6>
    </div>
    <div class="card-body p-2">
        <div class="list-group list-group-flush">
            @foreach($actorConnections as $connection)
                @php
                    $person = $connection->child;
                    $isAccessible = $person->isAccessibleBy(auth()->user());
                    $photoUrl = $photoUrls->get($person->id);
                    $ageLabel = $person->ageOnLabel($span->start_year, $span->start_month, $span->start_day);
                @endphp
                <div class="list-group-item px-0 py-2 border-0 border-bottom" data-film-person-id="{{ $person->id }}">
                    <div class="d-flex align-items-center">
                        <div class="me-3 flex-shrink-0">
                            @if($photoUrl && $isAccessible)
                                <a href="{{ route('spans.show', $person) }}">
                                    <img src="{{ $photoUrl }}"
                                         alt="{{ $person->name }}"
                                         class="rounded"
                                         style="width: 50px; height: 50px; object-fit: cover;"
                                         loading="lazy">
                                </a>
                            @elseif($isAccessible)
                                <a href="{{ route('spans.show', $person) }}"
                                   class="d-flex align-items-center justify-content-center bg-light rounded text-muted text-decoration-none"
                                   style="width: 50px; height: 50px;">
                                    <i class="bi bi-person"></i>
                                </a>
                            @else
                                <div class="d-flex align-items-center justify-content-center bg-light rounded text-muted"
                                     style="width: 50px; height: 50px;">
                                    <i class="bi bi-person"></i>
                                </div>
                            @endif
                        </div>
                        <div class="flex-grow-1">
                            <x-span-link :span="$person" class="text-decoration-none fw-semibold" />
                            @if($ageLabel)
                                <div class="text-muted small">{{ $ageLabel }}</div>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>
