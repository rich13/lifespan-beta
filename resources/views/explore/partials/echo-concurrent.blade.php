@if($concurrent->isNotEmpty())
    <div class="row mb-4" data-echo-concurrent>
        <div class="col-12">
            <h2 class="h5 mb-3">What else was going on for {{ $hero['then']->id === $personalSpan->id ? 'you' : $hero['then']->name }} then</h2>
            <ul class="list-group">
                @foreach($concurrent as $item)
                    <li class="list-group-item">
                        @if($item['answer'] === 'possibly')
                            Possibly
                        @endif
                        @if(!empty($item['url']))
                            <a href="{{ $item['url'] }}">{{ $item['label'] }}</a>
                        @else
                            {{ $item['label'] }}
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
@endif
