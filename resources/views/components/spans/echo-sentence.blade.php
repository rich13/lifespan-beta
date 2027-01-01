@props(['parts' => null, 'echo' => null, 'dated' => false])

@php
    if ($echo) {
        $parts = $dated
            ? ($echo['list_sentence_parts'] ?? [])
            : ($echo['sentence_parts'] ?? []);
    }

    $parts = $parts ?? [];

    if ($dated && $echo) {
        $echoMin = $echo['echo_min'] ?? null;
        $echoMax = $echo['echo_max'] ?? null;
        $approximate = !empty($echo['approximate']);
        $exactDay = $echoMin && $echoMax && ! $approximate && $echoMin->equalTo($echoMax);
        $monthLevel = $echoMin && $echoMax && ! $exactDay && $echoMin->diffInDays($echoMax) <= 31;
        $dateSlug = null;
        if ($echoMin) {
            $dateSlug = $exactDay
                ? $echoMin->format('Y-m-d')
                : ($monthLevel ? $echoMin->format('Y-m') : $echoMin->format('Y'));
        }
        $dateUrl = $dateSlug ? route('date.explore', ['date' => $dateSlug]) : null;

        if ($dateUrl && isset($parts[0]['text'])) {
            $when = $parts[0]['text'];
            if (str_starts_with($when, 'On ')) {
                array_splice($parts, 0, 1, [
                    ['text' => 'On ', 'span' => null],
                    ['text' => substr($when, 3), 'span' => null, 'url' => $dateUrl],
                ]);
            } elseif (str_starts_with($when, 'Around ')) {
                array_splice($parts, 0, 1, [
                    ['text' => 'Around ', 'span' => null],
                    ['text' => substr($when, 7), 'span' => null, 'url' => $dateUrl],
                ]);
            } elseif (str_starts_with($when, 'In ')) {
                array_splice($parts, 0, 1, [
                    ['text' => 'In ', 'span' => null],
                    ['text' => substr($when, 3), 'span' => null, 'url' => $dateUrl],
                ]);
            } else {
                $parts[0]['url'] = $dateUrl;
            }
        }
    }
@endphp
@foreach($parts as $part)@if(!empty($part['url']))<a href="{{ $part['url'] }}">{{ $part['text'] }}</a>@elseif(!empty($part['span']))<a href="{{ route('spans.show', $part['span']) }}" class="{{ \App\Support\SpanLink::classes($part['span']) }}">{{ $part['text'] }}</a>@else{{ $part['text'] }}@endif@endforeach
