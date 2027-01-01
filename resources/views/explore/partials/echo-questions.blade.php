@if($questions->isNotEmpty())
    <div class="row mb-4" data-echo-questions>
        <div class="col-12">
            <x-spans.cards.echo-questions-card :questions="$questions" />
        </div>
    </div>
@endif
