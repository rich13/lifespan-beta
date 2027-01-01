@props(['span'])

@php
    $others = \App\Support\SpanShowLookups::spansWithSameName($span);
@endphp

@if($others->isNotEmpty())
<div class="card mb-4" data-disambiguation-card>
    <div class="card-header">
        <h6 class="card-title mb-0">
            <i class="bi bi-signpost-split me-2"></i>Disambiguation
        </h6>
    </div>
    <div class="card-body">
        <p class="small text-muted mb-2">Other spans with this name</p>
        <div class="list-group list-group-flush">
            @foreach($others as $other)
                <div class="list-group-item px-0 py-2" data-disambiguation-span-id="{{ $other->id }}">
                    <x-span-link :span="$other" />
                    <span class="text-muted">
                        {{ $other->type_id }}{{ $other->subtype ? ' / '.$other->subtype : '' }}
                        @if($other->formatted_date_range)
                            {{ $other->formatted_date_range }}
                        @endif
                    </span>
                </div>
            @endforeach
        </div>
    </div>
</div>
@endif
