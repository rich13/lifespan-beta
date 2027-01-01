@props(['date'])

@auth
    @if(auth()->user()->personalSpan)
        <div class="card mb-4"
             id="date-echoes-card"
             data-date-echoes-url="{{ route('date.echoes', ['date' => $date]) }}">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-soundwave me-2"></i>
                    Echoes
                </h5>
            </div>
            <div class="card-body" id="date-echoes-content">
                <div class="text-center py-3">
                    <div class="spinner-border spinner-border-sm text-primary" role="status">
                        <span class="visually-hidden">Loading...</span>
                    </div>
                    <p class="text-muted small mt-2 mb-0">Loading echoes...</p>
                </div>
            </div>
        </div>
    @endif
@endauth
