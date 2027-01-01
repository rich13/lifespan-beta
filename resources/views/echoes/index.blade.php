@extends('layouts.app')

@section('title', 'Echoes')

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Echoes',
            'icon' => 'soundwave',
            'icon_category' => 'bootstrap',
            'url' => route('echoes.index')
        ]
    ]" />
@endsection

@section('content')
@php
    $echoGroups = [
        'now' => ['title' => 'Now', 'empty' => 'No echoes just now.'],
        'coming_up' => ['title' => 'Coming up', 'empty' => 'Nothing coming up.'],
        'just_gone' => ['title' => 'Just gone', 'empty' => 'Nothing just gone.'],
    ];
    $furtherGroups = [
        'later' => ['title' => 'Later', 'empty' => 'Nothing later.'],
        'earlier' => ['title' => 'Earlier', 'empty' => 'Nothing earlier.'],
    ];
@endphp
<div class="container-fluid py-3 explore-echo-page"
     data-echo-slice-url="{{ url('/echoes/slice') }}"
     data-echo-questions-url="{{ route('echoes.questions') }}"
     data-echo-concurrent-url="{{ url('/echoes/concurrent') }}"
     data-echo-standing-at="{{ $personalSpan->id }}">
    <div class="row">
        <div class="col-12">
            <div class="text-center mb-3">
                <div class="btn-group" role="group" aria-label="Group echoes">
                    <input type="radio" class="btn-check" name="echo-group" id="echo-group-chronological" value="chronological" autocomplete="off" checked>
                    <label class="btn btn-outline-primary" for="echo-group-chronological">
                        <i class="bi bi-clock-history me-1"></i>Chronological
                    </label>

                    <input type="radio" class="btn-check" name="echo-group" id="echo-group-person" value="person" autocomplete="off">
                    <label class="btn btn-outline-primary" for="echo-group-person">
                        <i class="bi bi-people me-1"></i>By person
                    </label>

                    <input type="radio" class="btn-check" name="echo-group" id="echo-group-family" value="family" autocomplete="off">
                    <label class="btn btn-outline-primary" for="echo-group-family">
                        <i class="bi bi-diagram-3 me-1"></i>By family
                    </label>
                </div>
            </div>
        </div>
    </div>

    <p class="text-muted text-center" data-echo-loading>Listening for echoes…</p>

    <div data-echo-hero-slot></div>
    <div data-echo-concurrent-slot></div>

    <div class="row g-4 mb-4" data-echo-group="chronological">
        @foreach($echoGroups as $key => $group)
            <div class="col-md-6 col-lg-4">
                <h2 class="h5 text-uppercase text-muted mb-3">{{ $group['title'] }}</h2>
                <ul class="list-group d-none" data-echo-list="{{ $key }}"></ul>
                <p class="text-muted mb-0" data-echo-empty="{{ $key }}">{{ $group['empty'] }}</p>
            </div>
        @endforeach
    </div>

    <div class="row g-4 mb-4 d-none" data-echo-group="chronological" data-echo-further>
        @foreach($furtherGroups as $key => $group)
            <div class="col-md-6 col-lg-4 d-none" data-echo-further-group="{{ $key }}">
                <h2 class="h5 text-uppercase text-muted mb-3">{{ $group['title'] }}</h2>
                <ul class="list-group" data-echo-list="{{ $key }}"></ul>
            </div>
        @endforeach
    </div>

    <div class="row g-4 mb-4 d-none" data-echo-group="person"></div>

    <div class="row g-4 mb-4 d-none" data-echo-group="family">
        @foreach($familyGroups as $group)
            <div class="col-md-6 col-lg-4{{ $group['title'] === 'Others' ? ' d-none' : '' }}" data-echo-family-group="{{ $group['title'] }}" data-echo-family-members="{{ implode(',', $group['member_ids']) }}">
                <h2 class="h5 mb-3">{{ $group['title'] }}</h2>
                <ul class="list-group" data-echo-family-list></ul>
            </div>
        @endforeach
    </div>

    <div data-echo-questions-slot></div>

    <div class="row d-none" data-echo-none>
        <div class="col-12">
            <div class="card shadow-sm">
                <div class="card-body text-center">
                    <p class="mb-0 text-muted">There are no echoes to hear yet.</p>
                </div>
            </div>
        </div>
    </div>

    <ul class="d-none" data-echo-people>
        @foreach($people as $person)
            <li data-echo-person-id="{{ $person->id }}"
                data-echo-person-slug="{{ $person->slug }}"
                data-echo-person-name="{{ $person->name }}"
                data-echo-person-url="{{ route('spans.show', $person) }}"
                data-echo-person-you="{{ $person->id === $personalSpan->id ? '1' : '0' }}"
                data-echo-person-photo="{{ $personPhotoUrls->get($person->id) }}"></li>
        @endforeach
    </ul>
</div>
@endsection
