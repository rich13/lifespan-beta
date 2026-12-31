<?php

namespace App\Http\Controllers;

use App\Models\Connection;
use App\Models\Span;
use App\Support\StoredImageUrl;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PhotoController extends Controller
{
    private const PHOTOS_PER_PAGE = 24;

    /** Max photos to load via infinite scroll before showing "Load more" (keeps DOM manageable) */
    private const INFINITE_SCROLL_MAX = 300;

    /**
     * Create a new controller instance.
     */
    public function __construct()
    {
        $this->middleware('span.access');
    }

    /**
     * Display a listing of photo spans.
     */
    public function index(Request $request): View|JsonResponse
    {
        $query = Span::where('type_id', 'thing')
            // Use direct JSON equality; subtype is stored as a string, not an array
            ->where('metadata->subtype', 'photo');

        // Force empty results when span doesn't exist (graceful 404 handling)
        if ($request->has('_no_results')) {
            $query->whereRaw('1 = 0');
        }

        // Exclude photos of plaques by default (photos that feature a plaque span)
        if (!$request->boolean('include_plaques')) {
            $query->whereDoesntHave('connectionsAsSubject', function ($q) {
                $q->where('type_id', 'features')
                    ->whereHas('child', function ($childQ) {
                        $childQ->where('type_id', 'thing')
                            ->where('metadata->subtype', 'plaque');
                    });
            });
        }

        // Apply access control (mirror Span::applyAccessControl logic for listing)
        $user = auth()->user();
        if (!$user) {
            // Guests: only public
            $query->where('access_level', 'public');
        } elseif (!$user->is_admin) {
            // Non-admin: public, own, user or group permissions
            $query->where(function ($q) use ($user) {
                $q->where('access_level', 'public')
                  ->orWhere('owner_id', $user->id)
                  ->orWhereHas('spanPermissions', function ($permQ) use ($user) {
                      $permQ->where('user_id', $user->id)
                            ->whereIn('permission_type', ['view', 'edit']);
                  })
                  ->orWhereHas('spanPermissions', function ($permQ) use ($user) {
                      $permQ->whereNotNull('group_id')
                            ->whereIn('permission_type', ['view', 'edit'])
                            ->whereHas('group', function ($groupQ) use ($user) {
                                $groupQ->whereHas('users', function ($userQ) use ($user) {
                                    $userQ->where('user_id', $user->id);
                                });
                            });
                  });
            });
        }

        // Apply "photos_filter" - show my photos, public (not my) photos, or all accessible photos
        // Default to "all" (show all accessible photos)
        $photosFilter = $request->filled('photos_filter') ? $request->photos_filter : 'all';
        
        if ($photosFilter === 'my' && $user && $user->personalSpan) {
            // Show only photos created by current user
            $query->whereHas('connectionsAsObject', function ($q) use ($user) {
                $q->where('type_id', 'created')
                  ->where('parent_id', $user->personalSpan->id);
            });
        } elseif ($photosFilter === 'public' && $user && $user->personalSpan) {
            // Show photos NOT created by current user (but still accessible)
            $query->whereDoesntHave('connectionsAsObject', function ($q) use ($user) {
                $q->where('type_id', 'created')
                  ->where('parent_id', $user->personalSpan->id);
            });
        }
        // If 'all', use the access control filters already applied above

        // Apply search filter: photo title or names of spans the photo features or is located in
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhereHas('connectionsAsSubject', function ($connQ) use ($search) {
                        $connQ->whereIn('type_id', ['features', 'located'])
                            ->whereHas('child', function ($childQ) use ($search) {
                                $childQ->where('name', 'ilike', "%{$search}%");
                            });
                    });
            });
        }

        // Apply access level filter
        if ($request->filled('access_level')) {
            $query->where('access_level', $request->access_level);
        }

        // Apply state filter
        if ($request->filled('state')) {
            $query->where('state', $request->state);
        }

        // Apply taken-date filter
        if ($request->input('dated') === 'with') {
            $query->whereNotNull('start_year');
        } elseif ($request->input('dated') === 'without') {
            $query->whereNull('start_year');
        }

        // Apply "of" filter (photos featuring a specific span – connection type "features" only)
        if ($request->filled('features')) {
            $featuresSpanId = $request->features;
            $query->whereHas('connectionsAsSubject', function ($q) use ($featuresSpanId) {
                $q->where('type_id', 'features')
                  ->where('child_id', $featuresSpanId);
            });
        }

        // Apply "in" filter (photos located in a place – connection type "located" only)
        if ($request->filled('location')) {
            $locationSpanId = $request->location;
            $query->whereHas('connectionsAsSubject', function ($q) use ($locationSpanId) {
                $q->where('type_id', 'located')
                  ->where('child_id', $locationSpanId);
            });
        }

        // Apply from_date / to_date filter (YYYY or YYYY-MM or YYYY-MM-DD)
        if ($request->filled('from_date') && $request->filled('to_date')) {
            // Date range: photo start date within [from_date start of period, to_date end of period]
            $fromStart = $this->parseDateStartOfPeriod($request->from_date);
            $toEnd = $this->parseDateEndOfPeriod($request->to_date);
            if ($fromStart && $toEnd) {
                $query->whereRaw(
                    '(start_year, COALESCE(start_month, 1), COALESCE(start_day, 1)) >= (?, ?, ?)',
                    [$fromStart->year, $fromStart->month, $fromStart->day]
                )->whereRaw(
                    '(start_year, COALESCE(start_month, 1), COALESCE(start_day, 1)) <= (?, ?, ?)',
                    [$toEnd->year, $toEnd->month, $toEnd->day]
                );
            }
        } elseif ($request->filled('from_date')) {
            // Single from_date: exact match (photos starting on that date)
            $fromDate = $request->from_date;
            $parts = explode('-', $fromDate);
            $query->where('start_year', (int) $parts[0]);
            if (isset($parts[1])) {
                $query->where('start_month', (int) $parts[1]);
            }
            if (isset($parts[2])) {
                $query->where('start_day', (int) $parts[2]);
            }
        }

        $photos = $query
            ->with(['connectionsAsSubject' => function ($q) {
                $q->whereHas('type', function ($t) {
                    $t->whereIn('type', ['features', 'located']);
                })->with('child');
            }])
            ->with(['connectionsAsObject' => function ($q) {
                $q->where('type_id', 'created')->with('parent');
            }])
            ->orderBy('start_year', 'desc')
            ->orderBy('start_month', 'desc')
            ->orderBy('start_day', 'desc')
            ->orderBy('name') // Secondary sort by name for photos without dates
            ->paginate(self::PHOTOS_PER_PAGE);

        // Determine if user can see my photos tab
        $showMyPhotosTab = $user && $user->personalSpan;

        // Return partial HTML for infinite scroll AJAX requests
        if ($request->boolean('partial') && $request->ajax()) {
            $loadedCount = $photos->currentPage() * self::PHOTOS_PER_PAGE;
            $hitMax = $loadedCount >= self::INFINITE_SCROLL_MAX;
            $paginatorHasMore = $photos->hasMorePages();
            $hasMore = $paginatorHasMore && !$hitMax;
            $nextPageUrl = $paginatorHasMore
                ? $photos->appends($request->query())->nextPageUrl() . '&partial=1'
                : null;

            $html = view('photos.partials.photo-cards', ['photos' => $photos])->render();

            return response()->json([
                'html' => $html,
                'hasMorePages' => $hasMore,
                'nextPageUrl' => $nextPageUrl,
                'hitMax' => $hitMax,
                'total' => $photos->total(),
            ]);
        }

        // Resolve filter spans for view (breadcrumb, clear buttons)
        $filterOfSpan = $request->filled('features')
            ? Span::find($request->features)
            : null;
        $filterInSpan = $request->filled('location')
            ? Span::find($request->location)
            : null;

        return view('photos.index', compact('photos', 'showMyPhotosTab', 'photosFilter', 'filterOfSpan', 'filterInSpan'));
    }

    /**
     * Display photos in a date range (pretty URL: /photos/from/:from/to/:to).
     * Dates may be YYYY, YYYY-MM, or YYYY-MM-DD.
     */
    public function indexFromTo(string $fromDate, string $toDate): View|JsonResponse
    {
        request()->merge([
            'from_date' => $fromDate,
            'to_date' => $toDate,
        ]);

        return $this->index(request());
    }

    /**
     * Display photos from a specific date (pretty URL: /photos/from/:date).
     * Date may be YYYY, YYYY-MM, or YYYY-MM-DD.
     */
    public function indexFrom(string $date): View|JsonResponse
    {
        request()->merge(['from_date' => $date]);

        return $this->index(request());
    }

    /**
     * Display photos during a span's date range (pretty URL: /photos/during/:slug).
     * Uses the span's start date as from_date and end date as to_date (if present).
     * If the span doesn't exist, shows empty results instead of 404.
     */
    public function indexDuring(string $slug): View|JsonResponse
    {
        $span = Span::where('slug', $slug)->first();

        // If span doesn't exist, just show empty results
        if (!$span) {
            request()->merge(['_no_results' => true]);
            return $this->index(request());
        }

        if (!$span->start_year) {
            return redirect()->route('photos.index')
                ->with('status', 'That span has no start date, so "during" filtering is not possible.');
        }

        $merge = ['from_date' => $span->start_date_link];
        $merge['to_date'] = $span->end_year
            ? $span->end_date_link
            : Carbon::today()->format('Y-m-d');
        request()->merge($merge);

        return $this->index(request());
    }

    /**
     * Display photos featuring the given span in a date range (pretty URL: /photos/of/:slug/from/:from/to/:to).
     * Dates may be YYYY, YYYY-MM, or YYYY-MM-DD.
     * If the span doesn't exist, shows empty results instead of 404.
     */
    public function indexOfFromTo(string $slug, string $fromDate, string $toDate): View|JsonResponse
    {
        $span = Span::where('slug', $slug)->first();

        // If span doesn't exist, just show empty results
        if (!$span) {
            request()->merge(['_no_results' => true]);
            return $this->index(request());
        }

        request()->merge([
            'features' => $span->id,
            'from_date' => $fromDate,
            'to_date' => $toDate,
        ]);

        return $this->index(request());
    }

    /**
     * Display photos featuring the given span from a specific date (pretty URL: /photos/of/:slug/from/:date).
     * Date may be YYYY, YYYY-MM, or YYYY-MM-DD.
     * If the span doesn't exist, shows empty results instead of 404.
     */
    public function indexOfFrom(string $slug, string $date): View|JsonResponse
    {
        $span = Span::where('slug', $slug)->first();

        // If span doesn't exist, just show empty results
        if (!$span) {
            request()->merge(['_no_results' => true]);
            return $this->index(request());
        }

        request()->merge([
            'features' => $span->id,
            'from_date' => $date,
        ]);

        return $this->index(request());
    }

    /**
     * Display photos featuring the given span (pretty URL: /photos/of/:slug).
     * If the span doesn't exist, shows empty results instead of 404.
     */
    public function indexOf(string $slug): View|JsonResponse
    {
        $span = Span::where('slug', $slug)->first();

        // If span doesn't exist, just show empty results
        if (!$span) {
            request()->merge(['_no_results' => true]);
            return $this->index(request());
        }

        request()->merge(['features' => $span->id]);

        return $this->index(request());
    }

    /**
     * Display photos located in the given span (pretty URL: /photos/in/:slug).
     * If the span doesn't exist, shows empty results instead of 404.
     */
    public function indexIn(string $slug): View|JsonResponse
    {
        $span = Span::where('slug', $slug)->first();

        if (!$span) {
            request()->merge(['_no_results' => true]);
            return $this->index(request());
        }

        request()->merge(['location' => $span->id]);

        return $this->index(request());
    }

    /**
     * Display photos featuring one span and located in another (pretty URL: /photos/of/:slug/in/:locationSlug).
     * If either span doesn't exist, shows empty results instead of 404.
     */
    public function indexOfIn(string $slug, string $locationSlug): View|JsonResponse
    {
        $span = Span::where('slug', $slug)->first();
        $locationSpan = Span::where('slug', $locationSlug)->first();

        if (!$span || !$locationSpan) {
            request()->merge(['_no_results' => true]);
            return $this->index(request());
        }

        request()->merge([
            'features' => $span->id,
            'location' => $locationSpan->id,
        ]);

        return $this->index(request());
    }

    /**
     * Display photos featuring the given span during another span's date range
     * (pretty URL: /photos/of/:slug/during/:duringSlug).
     * Combines the "features" filter with the "during" span's start/end dates.
     * If either span doesn't exist, shows empty results instead of 404.
     */
    public function indexOfDuring(string $slug, string $duringSlug): View|JsonResponse
    {
        $span = Span::where('slug', $slug)->first();
        $duringSpan = Span::where('slug', $duringSlug)->first();

        // If either span doesn't exist, just show empty results
        if (!$span || !$duringSpan) {
            request()->merge(['_no_results' => true]);
            return $this->index(request());
        }

        if (!$duringSpan->start_year) {
            return redirect()->route('photos.of', $span->slug)
                ->with('status', 'That span has no start date, so "during" filtering is not possible.');
        }

        $merge = [
            'features' => $span->id,
            'from_date' => $duringSpan->start_date_link,
        ];
        $merge['to_date'] = $duringSpan->end_year
            ? $duringSpan->end_date_link
            : Carbon::today()->format('Y-m-d');
        request()->merge($merge);

        return $this->index(request());
    }

    /**
     * Display the specified photo span.
     */
    public function show(Span $photo): View
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can access the photo
        if (!$photo->isAccessibleBy(auth()->user())) {
            abort(403, 'You do not have permission to view this photo.');
        }

        $featuredConnections = $this->featuredConnections($photo);
        $canEdit = $photo->isEditableBy(auth()->user());

        // Use dedicated photo view
        return view('photos.show', compact('photo', 'featuredConnections', 'canEdit'));
    }

    /**
     * Live search for people who can be featured in this photo.
     */
    public function searchFeaturedPeople(Request $request, Span $photo): JsonResponse
    {
        $this->ensureEditablePhoto($photo);

        $term = trim((string) $request->query('q', ''));
        if ($term === '') {
            return response()->json(['results' => []]);
        }

        $featuredIds = $this->featuredPersonIds($photo);
        $escaped = $this->escapeLike($term);
        $contains = '%'.$escaped.'%';
        $prefix = $escaped.'%';
        $laterWord = '% '.$escaped.'%';

        $results = Span::query()
            ->viewableBy(Auth::user())
            ->where('type_id', 'person')
            ->when($featuredIds->isNotEmpty(), fn ($query) => $query->whereNotIn('id', $featuredIds))
            ->whereRaw('name ILIKE ? ESCAPE ?', [$contains, '\\'])
            ->orderByRaw(
                'CASE
                    WHEN LOWER(name) = LOWER(?) THEN 0
                    WHEN name ILIKE ? ESCAPE ? THEN 1
                    WHEN name ILIKE ? ESCAPE ? THEN 2
                    ELSE 3
                END',
                [$term, $prefix, '\\', $laterWord, '\\']
            )
            ->orderBy('name')
            ->limit(8)
            ->get()
            ->map(fn (Span $person) => [
                'id' => $person->id,
                'name' => $person->name,
                'state' => $person->state,
                'is_placeholder' => $person->state === 'placeholder',
            ])
            ->values();

        $exactMatchExists = Span::query()
            ->viewableBy(Auth::user())
            ->where('type_id', 'person')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($term)])
            ->exists();

        return response()->json([
            'results' => $results,
            'can_create' => ! $exactMatchExists,
            'query' => $term,
        ]);
    }

    /**
     * Feature a person in this photo, creating a placeholder span when needed.
     */
    public function addFeaturedPerson(Request $request, Span $photo): JsonResponse
    {
        $this->ensureEditablePhoto($photo);

        $validated = $request->validate([
            'person_id' => 'nullable|uuid|exists:spans,id',
            'name' => 'nullable|string|max:255',
        ]);

        $personId = $validated['person_id'] ?? null;
        $name = trim((string) ($validated['name'] ?? ''));

        if (! $personId && $name === '') {
            return response()->json([
                'success' => false,
                'message' => 'Choose a person or enter a name.',
            ], 422);
        }

        $createdPlaceholder = false;
        $person = null;

        if ($personId) {
            $person = Span::query()->findOrFail($personId);
        } else {
            $matches = Span::query()
                ->viewableBy(Auth::user())
                ->where('type_id', 'person')
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->orderBy('name')
                ->get();

            if ($matches->count() > 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Several people share that name. Pick one from the search results.',
                    'results' => $matches->map(fn (Span $match) => [
                        'id' => $match->id,
                        'name' => $match->name,
                        'state' => $match->state,
                        'is_placeholder' => $match->state === 'placeholder',
                    ])->values(),
                ], 422);
            }

            $person = $matches->first();
        }

        if ($person && ($person->type_id !== 'person' || ! $person->isAccessibleBy(Auth::user()))) {
            abort(404);
        }

        if ($person && $this->featuredPersonIds($photo)->contains($person->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Already featured in this photo.',
            ], 422);
        }

        $person = DB::transaction(function () use ($photo, $person, $name, &$createdPlaceholder) {
            if (! $person) {
                $person = Span::create([
                    'name' => $name,
                    'type_id' => 'person',
                    'owner_id' => Auth::id(),
                    'updater_id' => Auth::id(),
                    'state' => 'placeholder',
                    'access_level' => 'private',
                ]);
                $createdPlaceholder = true;
            }

            $this->createFeaturesConnection($photo, $person);

            return $person;
        });

        $featuredConnections = $this->featuredConnections($photo);
        $overlay = StoredImageUrl::forSpan($photo, 'large') !== null;

        return response()->json([
            'success' => true,
            'created_placeholder' => $createdPlaceholder,
            'person' => [
                'id' => $person->id,
                'name' => $person->name,
            ],
            'badges' => view('photos.partials.featured-badges', [
                'photo' => $photo,
                'featuredConnections' => $featuredConnections,
                'canEdit' => true,
                'overlay' => $overlay,
            ])->render(),
        ]);
    }

    /**
     * Show the form for editing the specified photo span.
     */
    public function edit(Span $photo): View
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can edit the photo
        if (!$photo->isEditableBy(auth()->user())) {
            abort(403, 'You do not have permission to edit this photo.');
        }

        // Use dedicated photo edit view
        return view('photos.edit', compact('photo'));
    }

    /**
     * Update the specified photo span.
     */
    public function update(Request $request, Span $photo)
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can edit the photo
        if (!$photo->isEditableBy(auth()->user())) {
            abort(403, 'You do not have permission to edit this photo.');
        }

        $dateError = $this->preparePhotoDateForUpdate($request, $photo);
        if ($dateError) {
            return $dateError;
        }

        // Delegate to SpanController for the actual update logic
        $result = $this->spanController()->update($request, $photo);

        // Validation failures must come back to the form. A successful save
        // from SpanController redirects to the span editor, so send that to the photo.
        if ($result instanceof RedirectResponse) {
            $session = $result->getSession();
            if ($session && $session->has('errors')) {
                return $result;
            }

            return redirect()
                ->route('photos.show', $photo)
                ->with('status', 'Photo updated successfully');
        }

        return $result;
    }

    /**
     * Remove the specified photo span.
     */
    public function destroy(Span $photo)
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can delete the photo
        if (!$photo->isEditableBy(auth()->user())) {
            abort(403, 'You do not have permission to delete this photo.');
        }

        // Delegate to SpanController for the actual deletion logic
        $result = $this->spanController()->destroy($photo);

        // If it's a redirect response, redirect to the photos index instead of spans index
        if ($result instanceof \Illuminate\Http\RedirectResponse) {
            return redirect()->route('photos.index')->with('status', 'Photo deleted successfully');
        }

        return $result;
    }

    /**
     * Show photo connections.
     */
    public function connections(Span $photo, ?string $predicate = null): View|RedirectResponse
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can access the photo
        if (!$photo->isAccessibleBy(auth()->user())) {
            abort(403, 'You do not have permission to view this photo.');
        }

        $spanController = $this->spanController();

        if ($predicate) {
            return $spanController->listConnections(request(), $photo, $predicate);
        }

        return $spanController->allConnections(request(), $photo);
    }


    /**
     * Show photo story.
     */
    public function story(Span $photo): View
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can access the photo
        if (!$photo->isAccessibleBy(auth()->user())) {
            abort(403, 'You do not have permission to view this photo.');
        }

        // Use dedicated photo story view
        $storyGenerator = app(\App\Services\ConfigurableStoryGeneratorService::class);
        $story = $storyGenerator->generateStory($photo);

        return view('photos.story', compact('photo', 'story'));
    }

    /**
     * Show photo comparison.
     */
    public function compare(Span $photo): View|RedirectResponse
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can access the photo
        if (!$photo->isAccessibleBy(auth()->user())) {
            abort(403, 'You do not have permission to view this photo.');
        }

        // SpanController skips its photo redirect while this route is current.
        return $this->spanController()->compare($photo);
    }

    /**
     * Show all connections for a photo.
     */
    public function allConnections(Request $request, Span $photo): View
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can access the photo
        if (!$photo->isAccessibleBy(auth()->user())) {
            abort(403, 'You do not have permission to view this photo.');
        }

        return $this->spanController()->allConnections($request, $photo);
    }

    /**
     * Show connections of a specific type for a photo.
     */
    public function listConnections(Request $request, Span $photo, string $predicate): View|RedirectResponse
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can access the photo
        if (!$photo->isAccessibleBy(auth()->user())) {
            abort(403, 'You do not have permission to view this photo.');
        }

        return $this->spanController()->listConnections($request, $photo, $predicate);
    }

    /**
     * Show a specific connection for a photo.
     */
    public function showConnection(Request $request, Span $photo, string $predicate, Span $object): View|RedirectResponse
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can access the photo
        if (!$photo->isAccessibleBy(auth()->user())) {
            abort(403, 'You do not have permission to view this photo.');
        }

        return $this->spanController()->showConnection($request, $photo, $predicate, $object);
    }

    /**
     * Show photo at a specific date.
     */
    public function showAtDate(Request $request, Span $photo, string $date): \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
    {
        // Ensure this is actually a photo span
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        // Check if user can access the photo
        if (!$photo->isAccessibleBy(auth()->user())) {
            abort(403, 'You do not have permission to view this photo.');
        }

        return $this->spanController()->showAtDate($request, $photo, $date);
    }

    /**
     * Photos are a single moment. Day, month, and year are stored separately so a
     * year-only or month-only date keeps that precision, and the end date matches the start.
     */
    private function preparePhotoDateForUpdate(Request $request, Span $photo): ?RedirectResponse
    {
        if (! $request->filled('state')) {
            $request->merge(['state' => $photo->state]);
        }

        if (! $request->exists('start_year') && ! $request->exists('start_month') && ! $request->exists('start_day')) {
            return null;
        }

        $year = $request->input('start_year');
        $month = $request->input('start_month');
        $day = $request->input('start_day');

        $errors = [];
        if (($month || $day) && ! $year) {
            $errors['start_year'] = 'Enter a year before setting a month or day.';
        }
        if ($day && ! $month) {
            $errors['start_day'] = 'Enter a month before setting a day.';
        }
        if ($errors !== []) {
            return back()->withInput()->withErrors($errors);
        }

        $metadata = $request->input('metadata', []);
        if (! is_array($metadata)) {
            $metadata = [];
        }
        $metadata['year'] = $year ? (int) $year : null;
        $metadata['month'] = $month ? (int) $month : null;
        $metadata['day'] = $day ? (int) $day : null;
        $metadata['date_taken'] = $this->formatPhotoDateTaken($year, $month, $day);

        $request->merge([
            'end_year' => $year,
            'end_month' => $month,
            'end_day' => $day,
            'metadata' => $metadata,
        ]);

        return null;
    }

    private function formatPhotoDateTaken(mixed $year, mixed $month, mixed $day): ?string
    {
        if (! $year) {
            return null;
        }
        if (! $month) {
            return (string) (int) $year;
        }
        if (! $day) {
            return sprintf('%04d-%02d', (int) $year, (int) $month);
        }

        return sprintf('%04d-%02d-%02d', (int) $year, (int) $month, (int) $day);
    }

    /**
     * SpanController's constructor needs its services, so resolve it from the container.
     */
    private function spanController(): SpanController
    {
        return app(SpanController::class);
    }

    /**
     * Parse a date string (YYYY, YYYY-MM, or YYYY-MM-DD) to the start of that period.
     */
    private function parseDateStartOfPeriod(string $date): ?Carbon
    {
        try {
            $parts = explode('-', $date);
            $year = (int) $parts[0];
            $month = isset($parts[1]) ? (int) $parts[1] : 1;
            $day = isset($parts[2]) ? (int) $parts[2] : 1;

            return Carbon::createFromDate($year, $month, $day)->startOfDay();
        } catch (\Exception $e) {
            return null;
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function ensureEditablePhoto(Span $photo): void
    {
        if ($photo->type_id !== 'thing' || ($photo->metadata['subtype'] ?? null) !== 'photo') {
            abort(404, 'Photo not found');
        }

        if (! $photo->isEditableBy(Auth::user())) {
            abort(403, 'You do not have permission to edit this photo.');
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, Connection>
     */
    private function featuredConnections(Span $photo)
    {
        return Span::sortFeaturedConnectionsByAge(
            $photo->connectionsAsSubject()
                ->where('type_id', 'features')
                ->with('child')
                ->get()
                ->filter(fn (Connection $connection) => $connection->child !== null)
        );
    }

    /**
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function featuredPersonIds(Span $photo)
    {
        return $this->featuredConnections($photo)
            ->filter(fn (Connection $connection) => $connection->child?->type_id === 'person')
            ->pluck('child_id')
            ->values();
    }

    private function createFeaturesConnection(Span $photo, Span $person): Connection
    {
        $connectionSpan = Span::create([
            'name' => "{$photo->name} features {$person->name}",
            'type_id' => 'connection',
            'access_level' => $photo->access_level,
            'state' => 'complete',
            'metadata' => [
                'connection_type' => 'features',
                'timeless' => true,
            ],
            'owner_id' => Auth::id(),
            'updater_id' => Auth::id(),
        ]);

        return Connection::create([
            'parent_id' => $photo->id,
            'child_id' => $person->id,
            'type_id' => 'features',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    /**
     * Parse a date string (YYYY, YYYY-MM, or YYYY-MM-DD) to the end of that period.
     */
    private function parseDateEndOfPeriod(string $date): ?Carbon
    {
        try {
            $parts = explode('-', $date);
            $year = (int) $parts[0];
            if (!isset($parts[1])) {
                return Carbon::createFromDate($year, 12, 31)->endOfDay();
            }
            $month = (int) $parts[1];
            if (!isset($parts[2])) {
                return Carbon::createFromDate($year, $month, 1)->endOfMonth()->endOfDay();
            }
            $day = (int) $parts[2];

            return Carbon::createFromDate($year, $month, $day)->endOfDay();
        } catch (\Exception $e) {
            return null;
        }
    }
}
