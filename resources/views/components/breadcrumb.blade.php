@props(['items'])

<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-0">
        @foreach($items as $index => $item)
            @php
                $isLast = $index === count($items) - 1;
                $linkLastItem = $isLast && !empty($item['link']) && isset($item['url']);
            @endphp
            @if($isLast && !$linkLastItem)
                {{-- Last item (current page) --}}
                <li class="breadcrumb-item active" aria-current="page">
                    {{ $item['text'] }}
                </li>
            @else
                {{-- Navigation items --}}
                <li class="breadcrumb-item">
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
    </ol>
</nav> 