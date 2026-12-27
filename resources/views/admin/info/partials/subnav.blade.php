<nav class="admin-info-nav" aria-label="Info">
    <a href="{{ route('admin.info.statistics') }}"
       class="admin-info-nav-link {{ request()->routeIs('admin.info.statistics') ? 'active' : '' }}"
       @if(request()->routeIs('admin.info.statistics')) aria-current="page" @endif>
        <i class="bi bi-bar-chart me-1"></i> Statistics
    </a>
    <a href="{{ route('admin.info.ontology') }}"
       class="admin-info-nav-link {{ request()->routeIs('admin.info.ontology') ? 'active' : '' }}"
       @if(request()->routeIs('admin.info.ontology')) aria-current="page" @endif>
        <i class="bi bi-diagram-3 me-1"></i> Ontology
    </a>
</nav>
