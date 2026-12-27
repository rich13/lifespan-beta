@props(['span' => null, 'variant' => 'desktop'])

@php
use Illuminate\Support\Facades\Auth;
use App\Services\Ai\SchemaGuidedImproveBrief;
use App\Services\AiYamlCreatorService;

$onSpanPage = $span && request()->routeIs('spans.show', 'spans.connection', 'spans.connection.by-id');
$improveUrl = null;
$improveTitle = 'Improve this span with AI data (⌘I)';
if ($onSpanPage) {
    if (AiYamlCreatorService::supportsAiImprovement($span->type_id)) {
        $improveUrl = route('spans.improve', $span);
    } elseif ($span->type_id === 'connection' && $span->offersWikipediaDescriptionImport()) {
        $improveUrl = route('spans.improve', $span);
        $improveTitle = 'Read the Wikipedia article for this connection (⌘I)';
    } elseif (SchemaGuidedImproveBrief::supports($span->type_id)) {
        $improveUrl = route('spans.improve', ['span' => $span, 'approach' => 'schema']);
        $improveTitle = 'Improve this span using the live schema (trial) (⌘I)';
    }
}
@endphp

<!-- Shared Action Buttons Component -->
@auth
    @if($variant === 'mobile')
        <div class="d-grid gap-2">
            <a href="{{ route('spans.create') }}" class="btn btn-primary"
                    data-bs-dismiss="offcanvas"
                    id="mobile-new-span-btn">
                <i class="bi bi-plus-circle me-2"></i>Create New Span
            </a>
            
            @if(request()->routeIs('spans.show') && $span)
                <a href="{{ route('research.show', $span) }}" 
                   class="btn btn-info"
                   data-bs-dismiss="offcanvas">
                    <i class="bi bi-search me-2"></i>Research This Span
                </a>
            @endif
            
            @if($improveUrl)
                <a href="{{ $improveUrl }}"
                   class="btn btn-success"
                   data-bs-dismiss="offcanvas"
                   id="mobile-improve-span-btn"
                   title="{{ $improveTitle }}">
                    <i class="bi bi-magic me-2"></i>Improve This Span
                </a>
            @endif
        </div>
    @else
        <div class="d-flex align-items-center">
            <div class="btn-group" role="group">
                <a href="{{ route('spans.create') }}" class="btn btn-sm btn-primary"
                        id="new-span-btn"
                        title="Create a new span (⌘K)">
                    <i class="bi bi-plus-circle me-1"></i>New
                </a>
                
                @if(request()->routeIs('spans.show') && $span)
                    <a href="{{ route('research.show', $span) }}" 
                       class="btn btn-sm btn-info"
                       title="Research this span">
                        <i class="bi bi-search me-1"></i>Research
                    </a>
                @endif
                
                @if($improveUrl)
                    <a href="{{ $improveUrl }}"
                       class="btn btn-sm btn-success"
                       id="improve-span-btn"
                       title="{{ $improveTitle }}">
                        <i class="bi bi-magic me-1"></i>Improve
                    </a>
                @endif
            </div>
        </div>
    @endif
@endauth
