@extends('layouts.app')

@section('title', 'Echoes')

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Echoes',
            'icon' => 'soundwave',
            'icon_category' => 'bootstrap',
            'url' => route('echoes.listen', ['listen' => 'family'])
        ]
    ]" />
@endsection

@section('content')
<div class="container-fluid py-3 explore-echo-page"
     data-echo-slice-url="{{ url('/echoes/slice') }}"
     data-echo-questions-url="{{ route('echoes.questions') }}"
     data-echo-concurrent-url="{{ url('/echoes/concurrent') }}"
     data-echo-standing-at="{{ $personalSpan->id }}"
     data-echo-listen="{{ $listen }}">
    <div class="row">
        <div class="col-12">
            <div class="text-center mb-3">
                <div class="btn-group me-2 mb-2" role="group" aria-label="Listen to echoes">
                    <a href="{{ route('echoes.listen', ['listen' => 'family']) }}"
                       class="btn btn-outline-primary{{ $listen === 'family' ? ' active' : '' }}">
                        Family
                    </a>
                    <a href="{{ route('echoes.listen', ['listen' => 'personal']) }}"
                       class="btn btn-outline-primary{{ $listen === 'personal' ? ' active' : '' }}">
                        Personal
                    </a>
                    <a href="{{ route('echoes.listen', ['listen' => 'public']) }}"
                       class="btn btn-outline-primary{{ $listen === 'public' ? ' active' : '' }}">
                        Public
                    </a>
                </div>
            </div>
        </div>
    </div>

    <p class="text-muted text-center" data-echo-loading>Listening for echoes…</p>

    <div data-echo-hero-slot></div>
    <div data-echo-concurrent-slot></div>

    <div class="row g-4 mb-4" data-echo-person-board></div>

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
                data-echo-person-url="{{ route('spans.echoes', $person) }}"
                data-echo-person-you="{{ $person->id === $personalSpan->id ? '1' : '0' }}"
                data-echo-person-photo="{{ $personPhotoUrls->get($person->id) }}"></li>
        @endforeach
    </ul>
</div>
@endsection
