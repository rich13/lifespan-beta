@props(['span'])

<a href="{{ route('spans.show', $span) }}" 
   class="{{ \App\Support\SpanLink::classes($span, 'text-decoration-none d-inline-flex align-items-center gap-1') }}"
   style="font-size: inherit;">
    <x-icon :span="$span" style="font-size: 0.8rem; width: 0.875rem; height: 0.875rem;" />
    <span style="font-size: inherit; line-height: 1.3;">{{ $span->name }}</span>
</a> 