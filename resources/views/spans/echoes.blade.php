@extends('layouts.app')

@section('title', 'Echoes with '.$span->name.' - Lifespan')

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => $span->getDisplayTitle(),
            'url' => route('spans.show', $span),
            'icon' => $span->type_id,
            'icon_category' => 'span',
            'span' => $span,
        ],
        [
            'text' => 'Echoes',
            'icon' => 'soundwave',
            'icon_category' => 'bootstrap',
        ],
    ]" />
@endsection

@section('content')
<div class="container-fluid py-3 span-echoes-page">
    @if(($page['sections'] ?? collect())->isNotEmpty())
        @foreach($page['sections'] as $section)
            <h2 class="h5 mb-3">{{ $section['title'] }}</h2>
            <div class="row g-4 mb-4">
                @foreach($section['cards'] as $card)
                    <div class="col-12 col-md-6 col-xl-4">
                        <div class="card">
                            <div class="card-header">
                                <h3 class="card-title h6 mb-0">{{ $card['title'] }}</h3>
                            </div>
                            <div class="card-body">
                                <ul class="list-unstyled mb-0">
                                    @foreach($card['items'] as $echo)
                                        <x-spans.echo-card-item :echo="$echo" />
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endforeach
    @else
        <div class="card shadow-sm">
            <div class="card-body text-center">
                <p class="mb-0 text-muted">There are no echoes to hear with {{ $span->name }} yet.</p>
            </div>
        </div>
    @endif
</div>
@endsection
