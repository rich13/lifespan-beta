@props(['parts'])

@foreach($parts as $part)@if(!empty($part['span']))<a href="{{ route('spans.show', $part['span']) }}">{{ $part['text'] }}</a>@else{{ $part['text'] }}@endif@endforeach
