@props(['span', 'precomputedConnections' => null])

@php
    if ($span->type_id !== 'band') {
        return;
    }

    if ($precomputedConnections instanceof \App\Support\PrecomputedSpanConnections) {
        $membershipConnections = $precomputedConnections->getChildByType('membership')
            ->filter(fn ($connection) => $connection->parent && $connection->parent->type_id === 'person');
    } else {
        $membershipConnections = \App\Models\Connection::where('type_id', 'membership')
            ->where('child_id', $span->id)
            ->whereHas('parent', function ($q) { $q->where('type_id', 'person'); })
            ->with(['parent', 'connectionSpan'])
            ->get();
    }

    $personIds = $membershipConnections->pluck('parent_id')->filter()->unique()->all();
    $photoUrls = \App\Support\SpanShowLookups::firstFeaturedPhotoUrlBySpanId($personIds);

    $allMembers = collect();

    foreach ($membershipConnections as $connection) {
        if ($connection->parent && $connection->parent->type_id === 'person') {
            $person = $connection->parent;
            $dates = $connection->connectionSpan;
            $dateText = $dates ? $dates->formatted_date_range : null;

            $allMembers->push([
                'person' => $person,
                'connection' => $connection,
                'photo_url' => $photoUrls->get($person->id),
                'date_text' => $dateText,
                'dates' => $dates,
            ]);
        }
    }

    // Sort by membership start date (earliest first), then by name. Keep one row per person.
    $allMembers = $allMembers->sortBy(function ($item) {
        $dates = $item['dates'];
        if (!$dates) {
            return [9999, 12, 31, $item['person']->name];
        }

        return [
            $dates->start_year ?? 9999,
            $dates->start_month ?? 12,
            $dates->start_day ?? 31,
            $item['person']->name,
        ];
    })->unique(fn ($item) => $item['person']->id)->values();

    if ($allMembers->isEmpty()) {
        return;
    }
@endphp

<div class="card mb-4" data-band-members-card>
    <div class="card-header d-flex justify-content-between align-items-center">
        <h6 class="card-title mb-0">
            <i class="bi bi-people me-2"></i>
            <a href="{{ url('/spans/' . $span->id . '/member-of') }}" class="text-decoration-none">
                Members
            </a>
        </h6>
    </div>
    <div class="card-body p-2">
        <div class="list-group list-group-flush">
            @foreach($allMembers as $member)
                <div class="list-group-item px-0 py-2 border-0 border-bottom" data-band-member-id="{{ $member['person']->id }}">
                    <div class="d-flex align-items-center">
                        <div class="me-3 flex-shrink-0">
                            @php
                                $person = $member['person'];
                                $isAccessible = $person->isAccessibleBy(auth()->user());
                            @endphp
                            @if($member['photo_url'] && $isAccessible)
                                <a href="{{ route('spans.show', $person) }}">
                                    <img src="{{ $member['photo_url'] }}"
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
                            <x-span-link :span="$member['person']" class="text-decoration-none fw-semibold" />
                            @if($member['date_text'])
                                <div class="text-muted small">
                                    <i class="bi bi-calendar me-1"></i>{{ $member['date_text'] }}
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>
