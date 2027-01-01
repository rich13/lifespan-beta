@php
    $momentId = 'echolocationMoment'.$index;
    $placeNameId = $momentId.'PlaceName';
    $placeIdField = $momentId.'PlaceId';
    $placeResultsId = $momentId.'PlaceResults';
    $otherLineName = $bounce['kind'] === 'same_age'
        ? ($bounce['person_name'] ?: $bounce['label'])
        : $bounce['event_date_label'];
    $showPlaceError = old('moment_key') === $bounce['key'];
    $landing = number_format($bounce['line_percent'], 2, '.', '');
@endphp
<div class="card shadow-sm h-100 echolocation-moment">
    <div class="card-body">
        <div class="echolocation-lines echolocation-lines-compact" role="img" aria-label="{{ $bounce['sentence'] }} {{ $bounce['when_label'] }}">
            <div class="echolocation-compact-caption">{{ $otherLineName }}</div>
            <div class="echolocation-line-track"></div>
            <div class="echolocation-drop" data-landing="{{ $landing }}">
                <span class="echolocation-drop-label">{{ $bounce['label'] }}</span>
            </div>
            <div class="echolocation-compact-caption">You</div>
            <div class="echolocation-line-track echolocation-line-you-track">
                <span class="echolocation-landing-mark" data-landing="{{ $landing }}"></span>
            </div>
            <div class="echolocation-line-ends">
                <span>Born {{ $birth->format('j F Y') }}</span>
                <span>Today</span>
            </div>
        </div>

        <p class="echolocation-moment-sentence mt-3 mb-1">{{ $bounce['sentence'] }}</p>
        <p class="text-muted small mb-3">{{ $bounce['when_label'] }}</p>

        <form method="POST" action="{{ route('explore.echolocation.answer') }}" class="echolocation-answer-form mt-auto">
            @csrf
            <input type="hidden" name="moment_key" value="{{ $bounce['key'] }}">
            <input type="hidden" name="place_id" id="{{ $placeIdField }}" class="echolocation-place-id" value="{{ $showPlaceError ? old('place_id') : '' }}">

            <label for="{{ $placeNameId }}" class="form-label">Where were you living?</label>
            <div class="position-relative">
                <input
                    type="text"
                    class="form-control echolocation-place-name @if($showPlaceError) @error('place_name') is-invalid @enderror @endif"
                    id="{{ $placeNameId }}"
                    name="place_name"
                    value="{{ $showPlaceError ? old('place_name') : '' }}"
                    autocomplete="off"
                    required
                >
                <div id="{{ $placeResultsId }}" class="list-group echolocation-place-results d-none"></div>
            </div>
            @if($showPlaceError)
                @error('place_name')
                    <div class="invalid-feedback d-block">{{ $message }}</div>
                @enderror
            @endif

            <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                <button type="submit" class="btn btn-primary btn-sm">Save this place</button>
            </div>
        </form>

        <form method="POST" action="{{ route('explore.echolocation.skip') }}" class="mt-2">
            @csrf
            <input type="hidden" name="moment_key" value="{{ $bounce['key'] }}">
            <button type="submit" class="btn btn-link btn-sm px-0">Skip this moment</button>
        </form>
    </div>
</div>
