@extends('layouts.app')

{{-- 
    Basic span view template
    This will evolve to handle different span types differently,
    but for now it just shows the basic information
--}}

@section('page_title')
    @php
        $breadcrumbItems = [];
        // breadcrumb item for spans index
        //[
        //        'text' => 'Spans',
        //        'url' => route('spans.index'),
        //        'icon' => 'view',
        //        'icon_category' => 'action'
        //]
        
        
        // If we have connection context from the controller, use it
        if (isset($connectionType) && isset($subject) && isset($object)) {
            // Use the predicate from the URL when present (so inverse URLs show "was home to" not "lived in")
            $breadcrumbPredicate = isset($predicate) ? str_replace('-', ' ', $predicate) : $connectionType->forward_predicate;
            $breadcrumbPredicateForUrl = isset($predicate) ? $predicate : str_replace(' ', '-', $connectionType->forward_predicate);

            // Add subject to breadcrumb
            $breadcrumbItems[] = [
                'text' => $subject->getDisplayTitle(),
                'url' => route('spans.show', $subject),
                'icon' => $subject->type_id,
                'icon_category' => 'span',
                'span' => $subject,
            ];

            // Add predicate to breadcrumb
            $breadcrumbItems[] = [
                'text' => $breadcrumbPredicate,
                'url' => route('spans.connections', ['subject' => $subject, 'predicate' => $breadcrumbPredicateForUrl]),
                'icon' => $connectionType->type_id,
                'icon_category' => 'connection'
            ];

            // Add object to breadcrumb
            $breadcrumbItems[] = [
                'text' => $object->getDisplayTitle(),
                'url' => route('spans.show', $object),
                'icon' => $object->type_id,
                'icon_category' => 'span',
                'link' => true,
                'span' => $object,
            ];
        } elseif ($span->type_id === 'connection') {
            // This is a connection span - derive context from the connection (use shared connectionForSpan when provided by controller)
            $connection = $connectionForSpan ?? \App\Models\Connection::where('connection_span_id', $span->id)->with(['parent', 'child', 'type'])->first();
            
            if ($connection) {
                // Add subject to breadcrumb
                $breadcrumbItems[] = [
                    'text' => $connection->subject->getDisplayTitle(),
                    'url' => route('spans.show', $connection->subject),
                    'icon' => $connection->subject->type_id,
                    'icon_category' => 'span',
                    'span' => $connection->subject,
                ];
                
                // Add predicate to breadcrumb
                $breadcrumbItems[] = [
                    'text' => $connection->type->forward_predicate,
                    'url' => route('spans.connections', ['subject' => $connection->subject, 'predicate' => str_replace(' ', '-', $connection->type->forward_predicate)]),
                    'icon' => $connection->type->type_id,
                    'icon_category' => 'connection'
                ];
                
                // Add object to breadcrumb
                $breadcrumbItems[] = [
                    'text' => $connection->object->getDisplayTitle(),
                    'url' => route('spans.show', $connection->object),
                    'icon' => $connection->object->type_id,
                    'icon_category' => 'span',
                    'link' => true,
                    'span' => $connection->object,
                ];
            } else {
                // Fallback for connection spans without a connection record
                $breadcrumbItems[] = [
                    'text' => $span->getDisplayTitle(),
                    'url' => route('spans.show', $span),
                    'icon' => $span->type_id,
                    'icon_category' => 'span',
                    'span' => $span,
                ];
            }
        } else {
            // Regular span - just add the span itself
            $breadcrumbItems[] = [
                'text' => $span->getDisplayTitle(),
                'url' => route('spans.show', $span),
                'icon' => $span->type_id,
                'icon_category' => 'span',
                'span' => $span,
            ];
        }
        // Current page (last breadcrumb item).
        // Connection pages already read as a sentence (subject / predicate / object),
        // so the last crumb stays as the object name. Other spans show the display name.
        $hasConnectionSentenceBreadcrumb = count($breadcrumbItems) === 3
            && (
                (isset($connectionType) && isset($subject) && isset($object))
                || $span->type_id === 'connection'
            );
        if (! $hasConnectionSentenceBreadcrumb) {
            $breadcrumbItems[count($breadcrumbItems) - 1]['text'] = $span->getDisplayTitle();
        }
    @endphp
    
    <x-breadcrumb :items="$breadcrumbItems" />
@endsection

@section('page_tools')
    <x-spans.span-tools 
        :span="$span" 
        idPrefix="span" 
        label="span">
        @if($span->type_id === 'role')
            <x-slot name="extraButtons">
                <a href="{{ route('new.person-role-org', ['role_id' => $span->id, 'role_name' => $span->name]) }}"
                   class="btn btn-sm btn-outline-success">
                    <i class="bi bi-person-plus-fill me-1"></i> Add to Role
                </a>
            </x-slot>
        @endif
    </x-spans.span-tools>
@endsection

@section('content')
    <div data-span-id="{{ $span->id }}" data-span-slug="{{ $span->slug }}" class="container-fluid">

        <!-- Timeline Cards -->
        @php
            $showOriginalTimeline = false;
            $showCombinedTimeline = true;
            $showGroupTimeline = false;
            $isVideoSpan = $span->type_id === 'thing' && ($span->metadata['subtype'] ?? null) === 'video';
        @endphp

        @unless($isVideoSpan)
        @if($showOriginalTimeline)
        <div class="row mb-4">
            <div class="col-12">
                <x-spans.timeline :span="$span" />
            </div>
        </div>
        @endif
        
        @if($showCombinedTimeline)
        <div class="row mb-4">
            <div class="col-12">
                <x-spans.timeline-combined-group-konva :span="$span" :timelineSeed="$timelineSeed ?? null" :personalTimelineSeed="$personalTimelineSeed ?? null" />
            </div>
        </div>
        @endif
        
        @if($showGroupTimeline)
        <div class="row mb-4">
            <div class="col-12">
                <x-spans.timeline-object-group :span="$span" />
            </div>
        </div>
        @endif
        @endunless

        @if($isVideoSpan)
        <div class="row">
            <div class="col-lg-8">
                <x-spans.display.video-embed :span="$span" />

                <x-spans.partials.connections :span="$span" :parentConnections="$parentConnections ?? null" :childConnections="$childConnections ?? null" :connectionForSpan="$connectionForSpan ?? null" />
            </div>
            <div class="col-lg-4">
                <x-spans.partials.story :span="$span" :story="$story ?? null" />

                <x-spans.display.video-card :span="$span" />

                <x-spans.cards.description-card :span="$span" :connectionForSpan="$connectionForSpan ?? null" />

                <x-spans.cards.note-spans-card :span="$span" :annotatingNotes="$annotatingNotes ?? null" />

                <x-spans.cards.collections-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />

                @auth
                    <x-spans.display.marker-reflection-card :span="$span" />
                @endauth

                <x-spans.cards.echo-card :span="$span" />

                <x-spans.cards.echo-questions-card :span="$span" />

                <x-spans.cards.user-connection-card :span="$span" />

                <x-spans.cards.unified-location-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />

                <x-spans.partials.image-gallery :span="$span" :precomputedConnections="$precomputedConnections ?? null" />

                <x-spans.cards.part-of-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />

                <x-spans.cards.aka-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />

                <x-spans.cards.disambiguation-card :span="$span" />

                <x-spans.cards.blue-plaque-card :span="$span" :bluePlaqueCardData="$bluePlaqueCardData ?? null" />

                <x-spans.partials.sources :span="$span" :connectionForSpan="$connectionForSpan ?? null" />
            </div>
        </div>
        @else
        <div class="row">
            <div class="col-md-4">
                <!-- Story Card -->
                <div class="row">
                    <div class="col-12">
                        <x-spans.partials.story :span="$span" :story="$story ?? null" />
                    </div>
                </div>
                
                <!-- Description Card - Hidden for private individuals -->
                @if(!($span->type_id === 'person' && $span->getMeta('subtype') === 'private_individual'))
                    <x-spans.cards.description-card :span="$span" :connectionForSpan="$connectionForSpan ?? null" />
                @endif
                
                <!-- Related Connections Card - Show other connections between same subject/object (only for connection spans) -->
                @if($span->type_id === 'connection')
                    <x-spans.cards.related-connections-card :span="$span" :connectionForSpan="$connectionForSpan ?? null" />
                @endif
                
                <!-- Annotations Card - Show notes that annotate this span -->
                <x-spans.cards.note-spans-card :span="$span" :annotatingNotes="$annotatingNotes ?? null" />
                
                <!-- Collections Card - Show collections that contain this span -->
                <x-spans.cards.collections-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                
                <x-spans.partials.connections :span="$span" :parentConnections="$parentConnections ?? null" :childConnections="$childConnections ?? null" :connectionForSpan="$connectionForSpan ?? null" />
            </div>

            <div class="col-md-4">
                @if($span->type_id === 'geometry')
                    <x-spans.cards.geometry-map-card :span="$span" />
                @endif

                <!-- Legacy Album Cover (only for albums) -->
                @if($span->type_id === 'thing' && $span->subtype === 'album' && ($span->has_cover_art || $span->needsCoverArtFetch()))
                    <div class="card mb-4">
                        <div class="card-header">
                            <h6 class="card-title mb-0">
                                <i class="bi bi-music-note me-2"></i>Album Cover
                            </h6>
                        </div>
                        <div class="card-body">
                            <div class="text-center">
                                <div class="ratio ratio-1x1 cover-art-frame">
                                    <x-spans.cover-art :album="$span" size="medium" variant="hero" :alt="$span->getDisplayTitle() . ' album cover'" />
                                </div>
                            </div>
                        </div>
                    </div>
                @endif
                
                <!-- Image Gallery -->
                <x-spans.partials.image-gallery :span="$span" :precomputedConnections="$precomputedConnections ?? null" />

                <!-- Band members card (inverse of person membership) -->
                @if($span->type_id === 'band')
                    <x-spans.cards.band-members-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Episodes list for programme spans -->
                @if($span->type_id === 'thing' && in_array($span->metadata['subtype'] ?? null, ['programme', 'series'], true))
                    <x-spans.cards.programme-episodes-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif

                <!-- Parts of a project: journeys, nested projects, and events -->
                @if($span->type_id === 'project')
                    <x-spans.cards.project-parts-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif

                <!-- Inverse of parts: the projects or journeys this span was part of -->
                <x-spans.cards.part-of-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                
                <!-- Featured person for plaque spans (sits under image gallery) -->
                @if($span->type_id === 'thing' && isset($span->metadata['subtype']) && $span->metadata['subtype'] === 'plaque')
                    <x-spans.cards.plaque-featured-subject-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- AKA Card - Show alternative names if they exist -->
                <x-spans.cards.aka-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />

                <x-spans.cards.disambiguation-card :span="$span" />
                
                <!-- Plaque card when this span is featured on a blue plaque -->
                <x-spans.cards.blue-plaque-card :span="$span" :bluePlaqueCardData="$bluePlaqueCardData ?? null" />
                
                <!-- Education Card (for people) - uses educationCardData derived from precomputedConnections -->
                @if($span->type_id === 'person')
                    <x-spans.cards.education-card :span="$span" :educationCardData="$educationCardData ?? null" />
                @endif
                
                <!-- Employment Card (for people) - slices from precomputedConnections when present -->
                @if($span->type_id === 'person')
                    <x-spans.cards.employment-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Places Lived Card (for people) - slices from precomputedConnections when present -->
                @if($span->type_id === 'person')
                    <x-spans.cards.places-lived-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Film Card (for people) - films that feature them -->
                @if($span->type_id === 'person')
                    <x-spans.cards.film-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" :directorConnectionsByFilmId="$directorConnectionsByFilmId ?? null" />
                @endif
                
                <!-- Works Card (for people) - books, films, albums and other things they created -->
                @if($span->type_id === 'person')
                    <x-spans.cards.works-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif

                <!-- Journeys Card (for people) - missions and other journeys they took part in -->
                @if($span->type_id === 'person')
                    <x-spans.cards.person-journeys-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Employee Card (for organisations) - placed under employment card -->
                @if($span->type_id === 'organisation')
                    <x-spans.cards.employee-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Student Card (for organisations) - placed under employee card -->
                @if($span->type_id === 'organisation')
                    <x-spans.cards.student-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Lived Here Card (for places) - placed after student card -->
                @if($span->type_id === 'place')
                    <x-spans.cards.lived-here-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Film Poster (only for films) -->
                @if($span->type_id === 'thing' && isset($span->metadata['subtype']) && $span->metadata['subtype'] === 'film')
                    @php
                        $metadata = $span->metadata ?? [];
                        $posterUrl = $metadata['thumbnail_url'] ?? $metadata['image_url'] ?? null;
                    @endphp
                    @if($posterUrl)
                        <div class="card mb-4">
                            <div class="card-header">
                                <h6 class="card-title mb-0">
                                    <i class="bi bi-film me-2"></i>Film Poster
                                </h6>
                            </div>
                            <div class="card-body">
                                <div class="text-center">
                                    <a href="{{ $posterUrl }}" target="_blank" rel="noopener noreferrer" class="text-decoration-none">
                                        <img src="{{ $posterUrl }}" 
                                             alt="{{ $span->getDisplayTitle() }} poster" 
                                             class="img-fluid rounded shadow-sm" 
                                             style="max-width: 100%; height: auto;"
                                             loading="lazy">
                                    </a>
                                    @if($metadata['image_url'] && $metadata['image_url'] !== $posterUrl)
                                        <div class="mt-2">
                                            <small class="text-muted">
                                                <a href="{{ $metadata['image_url'] }}" target="_blank" rel="noopener noreferrer" class="text-decoration-none">
                                                    <i class="bi bi-box-arrow-up-right me-1"></i>View on Wikimedia Commons
                                                </a>
                                            </small>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endif
                @endif

                <!-- People in this film (inverse of the person films card) -->
                @if($span->type_id === 'thing' && isset($span->metadata['subtype']) && $span->metadata['subtype'] === 'film')
                    <x-spans.cards.film-people-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
            </div>

            <div class="col-md-4">
                <!-- Sidebar Content -->

                @auth
                    <x-spans.display.marker-reflection-card :span="$span" />
                @endauth

                <x-spans.cards.echo-card :span="$span" />

                <x-spans.cards.echo-questions-card :span="$span" />

                @if($span->type_id === 'connection')
                    <x-spans.temporal-relations :span="$span" :connectionForSpan="$connectionForSpan ?? null" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Album Tracks Card (only for albums) -->
                @if($span->type_id === 'thing' && $span->subtype === 'album')
                    <x-spans.cards.album-tracks-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif

                @if($span->type_id === 'thing' && $span->subtype === 'track')
                    <x-spans.cards.track-album-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- User Connection Card -->
                <x-spans.cards.user-connection-card :span="$span" />
                
                <!-- Place Map Card - slices from precomputedConnections when present -->
                <x-spans.cards.unified-location-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                
                
                <!-- Band Discography Card -->
                @if($span->type_id === 'band')
                    <x-spans.cards.band-discography :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Musician Discography Card -->
                @if($span->type_id === 'person')
                    <x-spans.cards.musician-discography :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif
                
                <!-- Photo Display Card -->
                @if($span->type_id === 'thing' && isset($span->metadata['subtype']) && $span->metadata['subtype'] === 'photo')
                    <x-spans.display.photo-card :span="$span" />
                @endif

                <!-- Connection place map (located/travelled/residence) - simple map only -->
                <x-spans.cards.connection-place-map-card :span="$span" :connectionForSpan="$connectionForSpan ?? null" />

                <!-- Related Films Card (only for films) -->
                @if($span->type_id === 'thing' && isset($span->metadata['subtype']) && $span->metadata['subtype'] === 'film')
                    <x-spans.cards.related-films-card :span="$span" :precomputedConnections="$precomputedConnections ?? null" />
                @endif

                @auth
                    @if($span->type_id === 'person')
                        <x-spans.display.compare-card :span="$span" :personalTimelineSeed="$personalTimelineSeed ?? null" />
                    @endif
                @endauth
                @if($span->type_id === 'person')
                    <x-spans.partials.family-relationships :span="$span" :familyData="$familyData ?? null" />
                    <x-spans.partials.desert-island-discs-tracks-card :span="$span" :desertIslandDiscsSet="$desertIslandDiscsSet" :desertIslandDiscsTracks="$desertIslandDiscsTracks ?? null" />
                    
                    <!-- Guardian Articles about this person (only for public persons and admin users) -->
                    @if($span->access_level === 'public' && $span->getMeta('subtype') !== 'private_individual' && auth()->check() && auth()->user()->getEffectiveAdminStatus())
                        <x-guardian-about-person :personName="$span->getDisplayTitle()" />
                    @endif
                @endif
                <x-spans.partials.sources :span="$span" :connectionForSpan="$connectionForSpan ?? null" />
                {{-- <x-spans.partials.notes :span="$span" /> --}}

            </div>
        </div>
        @endif
    </div>
@endsection
