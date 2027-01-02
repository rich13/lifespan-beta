<form method="GET" action="{{ $photosFormAction }}" id="photos-filter-form" class="photos-subnav-filters">
    <input type="text" class="form-control form-control-sm photos-subnav-search" id="search" name="search"
           value="{{ request('search') }}" placeholder="Search photos…">
    <div class="btn-group btn-group-sm photos-filter-btn-group" role="group" aria-label="Filter by state">
        <input type="radio" class="btn-check photos-filter-radio" name="state" id="state_all" value="" {{ request('state') === '' || !request()->has('state') ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="state_all">All</label>
        <input type="radio" class="btn-check photos-filter-radio" name="state" id="state_placeholder" value="placeholder" {{ request('state') === 'placeholder' ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="state_placeholder">Placeholder</label>
        <input type="radio" class="btn-check photos-filter-radio" name="state" id="state_draft" value="draft" {{ request('state') === 'draft' ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="state_draft">Draft</label>
        <input type="radio" class="btn-check photos-filter-radio" name="state" id="state_complete" value="complete" {{ request('state') === 'complete' ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="state_complete">Complete</label>
    </div>
    @if($showMyPhotosTab)
        <div class="btn-group btn-group-sm photos-filter-btn-group" role="group" aria-label="Filter by scope">
            <input type="radio" class="btn-check photos-filter-radio" name="photos_filter" id="photos_filter_my" value="my" {{ ($photosFilter ?? 'all') === 'my' ? 'checked' : '' }} autocomplete="off">
            <label class="btn btn-outline-secondary" for="photos_filter_my">My</label>
            <input type="radio" class="btn-check photos-filter-radio" name="photos_filter" id="photos_filter_public" value="public" {{ ($photosFilter ?? 'all') === 'public' ? 'checked' : '' }} autocomplete="off">
            <label class="btn btn-outline-secondary" for="photos_filter_public">Public</label>
            <input type="radio" class="btn-check photos-filter-radio" name="photos_filter" id="photos_filter_all" value="all" {{ ($photosFilter ?? 'all') === 'all' ? 'checked' : '' }} autocomplete="off">
            <label class="btn btn-outline-secondary" for="photos_filter_all">All</label>
        </div>
    @endif
    <div class="btn-group btn-group-sm photos-filter-btn-group" role="group" aria-label="Filter by access">
        <input type="radio" class="btn-check photos-filter-radio" name="access_level" id="access_level_all" value="" {{ (strtolower((string) request('access_level')) === '') ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="access_level_all">All</label>
        <input type="radio" class="btn-check photos-filter-radio" name="access_level" id="access_level_public" value="public" {{ request('access_level') === 'public' ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="access_level_public">Public</label>
        <input type="radio" class="btn-check photos-filter-radio" name="access_level" id="access_level_shared" value="shared" {{ request('access_level') === 'shared' ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="access_level_shared">Shared</label>
        <input type="radio" class="btn-check photos-filter-radio" name="access_level" id="access_level_private" value="private" {{ request('access_level') === 'private' ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="access_level_private">Private</label>
    </div>
    <div class="btn-group btn-group-sm photos-filter-btn-group" role="group" aria-label="Filter by date">
        <input type="radio" class="btn-check photos-filter-radio" name="dated" id="dated_all" value="" {{ ! in_array(request('dated'), ['with', 'without'], true) ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="dated_all">All</label>
        <input type="radio" class="btn-check photos-filter-radio" name="dated" id="dated_with" value="with" {{ request('dated') === 'with' ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="dated_with">Dated</label>
        <input type="radio" class="btn-check photos-filter-radio" name="dated" id="dated_without" value="without" {{ request('dated') === 'without' ? 'checked' : '' }} autocomplete="off">
        <label class="btn btn-outline-secondary" for="dated_without">Undated</label>
    </div>
    @if($filterOfSpan)
        <a href="{{ \App\Helpers\RouteHelper::photosIndexUrl(null, $filterInSpan, request()->except(['features', 'location'])) }}" class="btn btn-sm btn-outline-info text-nowrap">
            <i class="bi bi-x-circle me-1"></i>Clear “of {{ Str::limit($filterOfSpan->name, 12) }}”
        </a>
    @endif
    @if($filterInSpan)
        <a href="{{ \App\Helpers\RouteHelper::photosIndexUrl($filterOfSpan, null, request()->except(['features', 'location'])) }}" class="btn btn-sm btn-outline-info text-nowrap">
            <i class="bi bi-x-circle me-1"></i>Clear “in {{ Str::limit($filterInSpan->name, 12) }}”
        </a>
    @endif
    @if(request('from_date') || request('to_date'))
        @php
            $clearDateUrl = \App\Helpers\RouteHelper::photosIndexUrl($filterOfSpan, $filterInSpan);
        @endphp
        <a href="{{ $clearDateUrl }}" class="btn btn-sm btn-outline-secondary text-nowrap" title="Clear date filter">
            <i class="bi bi-calendar-x me-1"></i>
            @if(request('from_date') && request('to_date'))
                {{ request('from_date') }}–{{ request('to_date') }}
            @else
                from {{ request('from_date') ?? request('to_date') }}
            @endif
        </a>
    @endif
</form>
