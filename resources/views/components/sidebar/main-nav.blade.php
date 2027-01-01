<!-- Brand/Title -->
<div class="p-3 border-bottom border-white bg-primary sidebar-brand-bar">
    <a class="text-decoration-none" href="{{ route('home') }}">
        <h5 class="mb-0 text-white sidebar-brand">
            <i class="bi bi-bar-chart-steps me-1"></i> <span>Lifespan</span>
        </h5>
    </a>
</div>

<!-- Main Navigation Links -->
<ul class="nav flex-column text-light mb-auto">
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('home') ? 'active' : '' }}" href="{{ route('home') }}" data-tour="main-menu-home">
            <i class="bi bi-house-fill me-1"></i> <span>Home</span>
        </a>
    </li>
    @if(auth()->user()->personalSpan)
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs('spans.show') && request()->route('span') && request()->route('span')->id === auth()->user()->personalSpan->id ? 'active' : '' }}" 
               href="{{ route('spans.show', auth()->user()->personalSpan) }}" data-tour="main-menu-personal">
                <i class="bi bi-person-circle me-1"></i> <span>{{ auth()->user()->personalSpan->name }}</span>
            </a>
        </li>
    @endif

    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('plaques.*') ? 'active' : '' }}" href="{{ route('plaques.index') }}" data-tour="main-menu-plaques">
            <i class="bi bi-circle-fill me-1"></i> <span>Plaques</span>
        </a>
    </li>

    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('photos.*') ? 'active' : '' }}" href="{{ route('photos.index') }}" data-tour="main-menu-photos">
            <i class="bi bi-images me-1"></i> <span>Photos</span>
        </a>
    </li>
        
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('notes.*') ? 'active' : '' }}" href="{{ route('notes.index') }}" data-tour="main-menu-notes">
            <i class="bi bi-sticky me-1"></i> <span>Notes</span>
        </a>
    </li>

    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('sets.*') ? 'active' : '' }}" href="{{ route('sets.index') }}" data-tour="main-menu-sets">
            <i class="bi bi-archive me-1"></i> <span>Sets</span>
        </a>
    </li>

    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('collections.*') ? 'active' : '' }}" href="{{ route('collections.index') }}" data-tour="main-menu-collections">
            <i class="bi bi-grid-3x3-gap me-1"></i> <span>Collections</span>
        </a>
    </li>

    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('stories.*') ? 'active' : '' }}" href="{{ route('stories.index') }}" data-tour="main-menu-stories">
            <i class="bi bi-book me-1"></i> <span>Stories</span>
        </a>
    </li>

    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('places.*') ? 'active' : '' }}" href="{{ route('places.index') }}" data-tour="main-menu-places">
            <i class="bi bi-geo-alt me-1"></i> <span>Places</span>
        </a>
    </li>

    <!--<li class="nav-item">
        <a class="nav-link {{ request()->routeIs('viewer.*') ? 'active' : '' }}" href="{{ route('viewer.index') }}">
            <i class="bi bi-body-text me-1"></i> <span>Timeline</span>
        </a>
    </li>-->

    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs(
            'spans.types',
            'spans.types.show',
            'spans.types.subtypes.show',
            'spans.types.explorer.span',
            'spans.types.subtype-options',
        ) ? 'active' : '' }}" href="{{ route('spans.types') }}" data-tour="main-menu-browse">
            <i class="bi bi-columns-gap me-1"></i> <span>Browse</span>
        </a>
    </li>
    
    @if(auth()->user()->personalSpan)
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs('echoes.*') ? 'active' : '' }}" href="{{ route('echoes.listen', ['listen' => 'family']) }}" data-tour="main-menu-echoes">
                <i class="bi bi-soundwave me-1"></i> <span>Echoes</span>
            </a>
        </li>
    @endif

    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('explore.*') ? 'active' : '' }}" href="{{ route('explore.index') }}" data-tour="main-menu-explore">
            <i class="bi bi-compass me-1"></i> <span>Explore</span>
        </a>
    </li>

    <li class="nav-item">
        <button type="button" class="nav-link sidebar-tour-button" data-tour="main-menu-tour" data-tour-start="welcome">
            <i class="bi bi-signpost-2 me-1"></i> <span>Tour</span>
        </button>
    </li>

</ul> 