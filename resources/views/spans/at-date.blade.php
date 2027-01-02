@extends('layouts.app')

@section('page_title')
    @php
        $breadcrumbItems = [
            [
                'text' => $span->getDisplayTitle(),
                'url' => route('spans.show', $span),
                'icon' => $span->type_id,
                'icon_category' => 'span',
                'span' => $span,
            ],
            [
                'text' => $displayDate,
                'url' => route('spans.at-date', ['span' => $span, 'date' => $date]),
                'icon' => 'calendar',
                'icon_category' => 'action'
            ]
        ];
    @endphp

    <x-breadcrumb :items="$breadcrumbItems" />
@endsection

@section('page_tools')
    <x-spans.span-tools
        :span="$span"
        idPrefix="span-at-date"
        label="span">
        @if($span->type_id === 'role')
            <x-slot name="extraButtons">
                <a href="{{ route('new.person-role-org', ['role_id' => $span->id, 'role_name' => $span->name]) }}"
                   class="btn btn-sm btn-outline-success">
                    <i class="bi bi-person-plus-fill me-1"></i> Add to Role
                </a>
            </x-slot>
        @endif
    </x-spans.span-tools>
@endsection

@section('content')
    <div data-span-id="{{ $span->id }}" data-span-slug="{{ $span->slug }}" class="container-fluid">
        <div class="row mb-4">
            <div class="col-12">
                <x-spans.timeline-combined-group-konva
                    :span="$span"
                    :time-travel-date="$date"
                    :timelineSeed="$timelineSeed ?? null"
                    :personalTimelineSeed="$personalTimelineSeed ?? null"
                />
            </div>
        </div>

        <div class="row mb-4">
            <div class="col-12">
                <div class="card">
                    <div class="card-body d-flex justify-content-between align-items-start gap-3">
                        <div>
                            <h5 class="card-title mb-1">{{ $displayDate }}</h5>
                            <p class="mb-0">
                                {{ $span->getDisplayTitle() }}
                                @if($span->type_id === 'person')
                                    {{ $ageInfo['message'] }}
                                @endif
                            </p>
                        </div>
                        <a href="{{ route('spans.show', $span) }}" class="btn btn-sm btn-outline-secondary flex-shrink-0">
                            {{ $span->type_id === 'person' ? 'Whole life' : 'Whole span' }}
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-md-4">
                <x-spans.cards.moments-at-date-card :moments="$moments" :displayDate="$displayDate" :span="$span" />
            </div>

            <div class="col-md-4">
                <x-spans.cards.connections-at-date-card
                    :span="$span"
                    :displayDate="$displayDate"
                    :ongoingConnections="$ongoingConnections"
                />
            </div>

            <div class="col-md-4">
                @auth
                    <x-spans.display.marker-reflection-card :span="$span" />
                @endauth

                <x-spans.cards.nearby-moments-card :moments="$moments" />
            </div>
        </div>
    </div>
@endsection
