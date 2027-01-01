@props(['items' => []])

@php
    $hasTrailingSlot = trim($slot) !== '';
@endphp

<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-0">
        @foreach($items as $index => $item)
            @php
                $isLast = ! $hasTrailingSlot && $index === count($items) - 1;
                $linkLastItem = $isLast && !empty($item['link']) && isset($item['url']);
                $itemClass = 'breadcrumb-item';
                if (! empty($item['class'])) {
                    $itemClass .= ' '.$item['class'];
                }
            @endphp
            @if($isLast && !$linkLastItem)
                {{-- Last item (current page) --}}
                <li class="{{ $itemClass }} active" aria-current="page">
                    {{ $item['text'] }}
                </li>
            @else
                {{-- Navigation items --}}
                <li class="{{ $itemClass }}">
                    @if(isset($item['url']))
                        @php
                            $breadcrumbClass = 'text-decoration-none';
                            if (!empty($item['span'])) {
                                $breadcrumbClass = \App\Support\SpanLink::classes($item['span'], $breadcrumbClass);
                            } elseif (!empty($item['state'])) {
                                $breadcrumbClass = \App\Support\SpanLink::classes($item['state'], $breadcrumbClass);
                            }
                        @endphp
                        <a href="{{ $item['url'] }}" class="{{ $breadcrumbClass }}">
                            {{ $item['text'] }}
                        </a>
                    @else
                        {{ $item['text'] }}
                    @endif
                </li>
            @endif
        @endforeach
        @if($hasTrailingSlot)
            <li class="breadcrumb-item active" aria-current="page">
                {{ $slot }}
            </li>
        @endif
    </ol>
</nav> 