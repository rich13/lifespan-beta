@if($echoes->isNotEmpty())
    <ul class="list-unstyled mb-0" data-date-echoes-list>
        @foreach($echoes as $echo)
            <x-spans.echo-card-item :echo="$echo" :dated="!empty($dated)" />
        @endforeach
    </ul>
@endif
