@php
    $echoUrl = !empty($hero['short_id']) ? route('echoes.show', $hero['short_id']) : null;
    $dateLabel = $hero['echo_date_label'] ?? '';
@endphp
<div class="row mb-4" data-echo-hero>
    <div class="col-12">
        <div class="card shadow-sm">
            <div class="card-body p-4 p-md-5 text-center">
                <p class="display-6 mb-3">
                    @if($echoUrl)
                        <a href="{{ $echoUrl }}"
                           class="text-decoration-none me-2"
                           aria-label="{{ $dateLabel }}">
                            <i class="bi bi-soundwave" aria-hidden="true"></i>
                        </a>
                    @endif
                    <x-spans.echo-sentence :echo="$hero" :dated="true" />
                </p>
                @if($hero['age_label'])
                    <p class="text-muted mb-0">{{ $hero['age_label'] }}</p>
                @endif
            </div>
        </div>
    </div>
</div>
