@extends('layouts.app')

@section('title', $span->name)

@section('page_title')
    @php
        $breadcrumbItems = [
            [
                'text' => 'Places',
                'url' => route('places.index'),
                'icon' => 'geo-alt',
                'icon_category' => 'bootstrap'
            ],
            [
                'text' => $span->name,
                'icon' => 'moon-stars',
                'icon_category' => 'bootstrap'
            ]
        ];
    @endphp
    <x-breadcrumb :items="$breadcrumbItems" />
@endsection

@section('page_tools')
    <x-spans.span-tools
        :span="$span"
        idPrefix="span"
        label="place" />
@endsection

@section('content')
<div class="celestial-stage" data-celestial-stage>
    <div class="celestial-sky" aria-hidden="true"></div>

    <div class="celestial-photo" data-celestial-photo>
        <x-spans.partials.image-gallery :span="$span" />
    </div>

    <div class="places-panel places-panel--left">
        <div class="places-panel-surface">
            <div class="places-panel-scroll">
                <x-spans.partials.story :span="$span" />
                <x-spans.cards.description-card :span="$span" />

                <div class="card mb-4" data-celestial-journeys>
                    <div class="card-header">
                        <h6 class="card-title mb-0">
                            <i class="bi bi-signpost-split me-2"></i>
                            Journeys
                        </h6>
                    </div>
                    <div class="card-body p-2">
                        @if($visits->isEmpty())
                            <p class="mb-0 text-muted small px-2 py-1">No journeys have travelled here yet.</p>
                        @else
                            <div class="list-group list-group-flush">
                                @foreach($visits as $visit)
                                    @php
                                        $journey = $visit['journey'];
                                        $dateText = $journey->formatted_date_range;
                                        $subtype = $journey->metadata['subtype'] ?? $journey->subtype ?? null;
                                        $typeLabel = $subtype
                                            ? ucfirst(str_replace('_', ' ', (string) $subtype))
                                            : 'Journey';
                                    @endphp
                                    <div class="list-group-item px-2 py-2 border-0 border-bottom"
                                         data-celestial-journey
                                         data-journey-id="{{ $journey->id }}">
                                        <div class="d-flex align-items-start">
                                            <div class="me-2 flex-shrink-0 text-muted">
                                                <x-icon :span="$journey" />
                                            </div>
                                            <div class="flex-grow-1">
                                                <div class="d-flex align-items-center flex-wrap gap-2">
                                                    <x-span-link :span="$journey" class="text-decoration-none fw-semibold" />
                                                    <span class="badge bg-light text-dark border">{{ $typeLabel }}</span>
                                                </div>
                                                @if($dateText)
                                                    <div class="text-muted small">{{ $dateText }}</div>
                                                @endif
                                                @if($visit['crew']->isNotEmpty())
                                                    <div class="small mt-1">
                                                        @foreach($visit['crew'] as $person)
                                                            <x-span-link :span="$person" class="text-decoration-none" />@if(!$loop->last)<span class="text-muted">, </span>@endif
                                                        @endforeach
                                                    </div>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>

                <x-spans.cards.note-spans-card :span="$span" />
            </div>
        </div>
    </div>

    <div class="places-panel places-panel--right">
        <div class="places-panel-surface">
            <div class="places-panel-scroll">
                <div class="card mb-3" data-celestial-crew-card>
                    <div class="card-header">
                        <h6 class="card-title mb-0">
                            <i class="bi bi-people me-2"></i>
                            Crew
                        </h6>
                    </div>
                    <div class="card-body p-2">
                        @if($crew->isEmpty())
                            <p class="mb-0 text-muted small px-2 py-1">No crew recorded yet.</p>
                        @else
                            <div class="list-group list-group-flush">
                                @foreach($crew as $member)
                                    @php
                                        $person = $member['person'];
                                        $journeyIds = $member['journeys']->pluck('id')->implode(' ');
                                    @endphp
                                    <div class="list-group-item px-2 py-2 border-0 border-bottom celestial-crew-member"
                                         data-celestial-crew
                                         data-journey-ids="{{ $journeyIds }}">
                                        <div class="d-flex align-items-start">
                                            <div class="me-2 flex-shrink-0 text-muted">
                                                <x-icon :span="$person" />
                                            </div>
                                            <div class="flex-grow-1">
                                                <x-span-link :span="$person" class="text-decoration-none fw-semibold" />
                                                <div class="text-muted small">
                                                    @foreach($member['journeys'] as $journey)
                                                        <x-span-link :span="$journey" class="text-decoration-none" />@if(!$loop->last)<span>, </span>@endif
                                                    @endforeach
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>

                <div class="mb-3">
                    <x-spans.partials.status :span="$span" />
                </div>

                <x-spans.partials.sources :span="$span" />
            </div>
        </div>
    </div>
</div>
@endsection
