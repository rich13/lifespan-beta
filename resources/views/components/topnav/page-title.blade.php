@props(['title' => null])

@php
    $isDateExplore = request()->routeIs('date.explore');
@endphp

<!-- Page Title Section -->
<div class="page-title d-flex align-items-center me-3">
    <div class="page-title__inner d-flex flex-column">
        @stack('page_title_prefix')

        @if($isDateExplore)
            {{-- Date explore uses dropdowns; render outside h4 so clicks work --}}
            <div class="mb-0 fw-bold date-explore-title-wrapper">
                @yield('page_title')
            </div>
        @else
            <h4 class="mb-0 fw-bold">
                @if($title)
                    {{ $title }}
                @else
                    @yield('page_title')
                @endif
            </h4>
        @endif
    </div>
</div> 