<li class="list-group-item">
    <x-spans.echo-sentence :parts="$echo['sentence_parts']" />
    <div class="small text-muted mt-1">
        @if(!empty($echo['short_id']))
            <a href="{{ route('echoes.show', $echo['short_id']) }}">{{ $echo['echo_date_label'] }}</a>
        @else
            {{ $echo['echo_date_label'] }}
        @endif
    </div>
    <div class="small mt-1">
        <a href="{{ route('spans.show', $echo['now']) }}">{{ $echo['now']->name }}</a>
        ·
        <a href="{{ route('spans.show', $echo['then']) }}">{{ $echo['then']->name }}</a>
        @if($echo['event_span'])
            ·
            <a href="{{ route('spans.show', $echo['event_span']) }}">{{ $echo['event_span']->name }}</a>
        @endif
    </div>
</li>
