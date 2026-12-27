<?php

namespace App\Http\Controllers;

use App\Models\Connection;
use App\Models\Span;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StoriesController extends Controller
{
    /**
     * List public stories.
     */
    public function index()
    {
        $stories = Span::query()
            ->where('type_id', 'story')
            ->where('access_level', 'public')
            ->withCount(['connectionsAsSubject as featured_count' => function ($query) {
                $query->where('type_id', 'features');
            }])
            ->orderBy('name')
            ->get();

        return view('stories.index', compact('stories'));
    }

    /**
     * Show one story and the spans it features.
     */
    public function show(Request $request, Span $span)
    {
        if ($span->type_id !== 'story') {
            abort(404);
        }

        $routeParam = $request->segment(2);
        if (Str::isUuid($routeParam) && $span->slug) {
            return redirect()->route('stories.show', ['span' => $span->slug], 301);
        }

        if (!$span->isAccessibleBy(Auth::user())) {
            abort(403);
        }

        return $this->storyView($span, false);
    }

    /**
     * Edit the steps in a story.
     */
    public function edit(Request $request, Span $span)
    {
        if ($span->type_id !== 'story') {
            abort(404);
        }

        $routeParam = $request->segment(2);
        if (Str::isUuid($routeParam) && $span->slug) {
            return redirect()->route('stories.edit', ['span' => $span->slug], 301);
        }

        if (!$span->isEditableBy(Auth::user())) {
            abort(403);
        }

        return $this->storyView($span, true);
    }

    /**
     * Live search for spans and connections that can be featured in this story.
     */
    public function search(Request $request, Span $span)
    {
        $this->ensureEditableStory($span);

        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['results' => []]);
        }

        $user = Auth::user();
        $featuredIds = $this->featuredIds($span);
        $like = '%'.$term.'%';

        $spans = Span::query()
            ->viewableBy($user)
            ->where('type_id', '!=', 'connection')
            ->where('id', '!=', $span->id)
            ->when($featuredIds->isNotEmpty(), fn ($query) => $query->whereNotIn('id', $featuredIds))
            ->where('name', 'ilike', $like)
            ->with('type')
            ->orderBy('name')
            ->limit(8)
            ->get()
            ->map(fn (Span $result) => [
                'kind' => 'span',
                'id' => $result->id,
                'name' => $result->name,
                'type_name' => $result->type->name ?? ucfirst($result->type_id),
            ]);

        $connections = Connection::query()
            ->whereHas('connectionSpan', fn ($query) => $query->viewableBy($user))
            ->where(function ($query) use ($span) {
                $query->where('parent_id', '!=', $span->id)
                    ->orWhere('type_id', '!=', 'features');
            })
            ->when($featuredIds->isNotEmpty(), fn ($query) => $query->whereNotIn('connection_span_id', $featuredIds))
            ->where(function ($query) use ($like, $user) {
                $query->whereHas('connectionSpan', function ($spanQuery) use ($like, $user) {
                    $spanQuery->viewableBy($user)->where('name', 'ilike', $like);
                })->orWhereHas('parent', function ($spanQuery) use ($like, $user) {
                    $spanQuery->viewableBy($user)->where('name', 'ilike', $like);
                })->orWhereHas('child', function ($spanQuery) use ($like, $user) {
                    $spanQuery->viewableBy($user)->where('name', 'ilike', $like);
                });
            })
            ->with(['connectionSpan', 'type'])
            ->limit(8)
            ->get()
            ->map(function (Connection $connection) {
                $name = $connection->connectionSpan?->name;
                if (!$name) {
                    return null;
                }

                return [
                    'kind' => 'connection',
                    'id' => $connection->id,
                    'name' => $name,
                    'type_name' => 'Connection',
                ];
            })
            ->filter()
            ->values();

        return response()->json([
            'results' => $spans->concat($connections)->values(),
        ]);
    }

    /**
     * Feature a span or a connection in this story.
     */
    public function addFeature(Request $request, Span $span)
    {
        $this->ensureEditableStory($span);

        $validated = $request->validate([
            'kind' => 'required|in:span,connection',
            'id' => 'required|uuid',
        ]);

        $target = $this->featureTarget($validated['kind'], $validated['id']);
        if (!$target || !$target->isAccessibleBy(Auth::user())) {
            abort(404);
        }

        if ($target->id === $span->id || $this->featuredIds($span)->contains($target->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Already in this story.',
            ], 422);
        }

        $connection = DB::transaction(function () use ($span, $target) {
            $existing = $this->storyFeatures($span);
            if ($existing->isNotEmpty()) {
                $this->writeStepOrder($existing);
            }
            $position = $existing->count() + 1;

            $connectionSpan = Span::create([
                'name' => Str::limit($span->name.' features '.$target->name, 255, ''),
                'type_id' => 'connection',
                'owner_id' => Auth::id(),
                'updater_id' => Auth::id(),
                'state' => 'complete',
                'access_level' => 'public',
                'metadata' => [
                    'timeless' => true,
                    'position' => $position,
                ],
            ]);

            $created = Connection::create([
                'parent_id' => $span->id,
                'child_id' => $target->id,
                'type_id' => 'features',
                'connection_span_id' => $connectionSpan->id,
            ]);
            $created->setRelation('connectionSpan', $connectionSpan);
            $created->story_position = $position;

            return $created;
        });

        $connection->load('child.type');

        return response()->json([
            'success' => true,
            'card' => view('stories.partials.featured-card', [
                'connection' => $connection,
                'story' => $span,
                'canEdit' => true,
            ])->render(),
            'steps' => $this->stepPositions($span),
        ]);
    }

    /**
     * Save the description and position of one story step.
     */
    public function updateFeature(Request $request, Span $span, Connection $connection)
    {
        $this->ensureEditableStory($span);

        if ($connection->parent_id !== $span->id || $connection->type_id !== 'features') {
            abort(404);
        }

        $validated = $request->validate([
            'description' => 'sometimes|nullable|string',
            'position' => 'required|integer|min:1',
        ]);

        $description = null;
        if ($request->exists('description')) {
            $description = trim((string) ($validated['description'] ?? ''));
            $description = $description === '' ? null : $description;
        }

        $ordered = $this->storyFeatures($span)
            ->reject(fn (Connection $item) => $item->id === $connection->id)
            ->values();
        $index = min((int) $validated['position'], $ordered->count() + 1) - 1;
        $ordered->splice(max($index, 0), 0, [$connection]);

        return response()->json([
            'success' => true,
            'steps' => $this->writeStepOrder(
                $ordered,
                $connection->id,
                $description,
                $request->exists('description')
            ),
        ]);
    }

    /**
     * Create a public story. Administrators only, matching collections.
     */
    public function store(Request $request)
    {
        if (!Auth::check() || !Auth::user()->is_admin) {
            abort(403, 'Only administrators can create stories.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $story = Span::create([
            'name' => $validated['name'],
            'type_id' => 'story',
            'description' => $validated['description'] ?? null,
            'owner_id' => Auth::id(),
            'updater_id' => Auth::id(),
            'state' => 'complete',
            'access_level' => 'public',
        ]);

        return redirect()->route('stories.show', $story)
            ->with('success', 'Story created successfully.');
    }

    private function storyView(Span $span, bool $editing)
    {
        return view('stories.show', [
            'story' => $span,
            'featured' => $this->featuredSteps($span),
            'canEdit' => $span->isEditableBy(Auth::user()),
            'editing' => $editing,
        ]);
    }

    private function ensureEditableStory(Span $span): void
    {
        if ($span->type_id !== 'story') {
            abort(404);
        }

        if (!$span->isEditableBy(Auth::user())) {
            abort(403);
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function featuredIds(Span $story)
    {
        return $story->connectionsAsSubject()
            ->where('type_id', 'features')
            ->pluck('child_id');
    }

    private function storyFeatures(Span $story)
    {
        return $story->connectionsAsSubject()
            ->where('type_id', 'features')
            ->with(['child.type', 'connectionSpan'])
            ->get()
            ->sortBy(function (Connection $connection) {
                $position = $connection->connectionSpan?->getMeta('position');
                $positionKey = is_numeric($position) ? (int) $position : 1000000;
                $created = $connection->created_at?->format('Y-m-d H:i:s.u') ?? '';

                return sprintf('%010d-%s-%s', $positionKey, $created, $connection->id);
            })
            ->values();
    }

    private function featuredSteps(Span $story)
    {
        return $this->storyFeatures($story)
            ->filter(fn (Connection $connection) => $connection->child && $connection->child->isAccessibleBy(Auth::user()))
            ->values()
            ->each(function (Connection $connection, int $index) {
                $stored = $connection->connectionSpan?->getMeta('position');
                $connection->story_position = is_numeric($stored) ? (int) $stored : $index + 1;
            });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Connection>  $connections
     * @return array<int, array{id: string, position: int}>
     */
    private function writeStepOrder($connections, ?string $editedId = null, ?string $description = null, bool $saveDescription = false): array
    {
        $steps = [];

        foreach ($connections->values() as $index => $connection) {
            $connectionSpan = $connection->connectionSpan;
            if (!$connectionSpan) {
                continue;
            }

            $position = $index + 1;
            $connectionSpan->setMeta('position', $position);
            if ($saveDescription && $editedId !== null && $connection->id === $editedId) {
                $connectionSpan->description = $description;
                $connectionSpan->updater_id = Auth::id();
            }
            $connectionSpan->save();
            $steps[] = [
                'id' => $connection->id,
                'position' => $position,
            ];
        }

        return $steps;
    }

    /**
     * @return array<int, array{id: string, position: int}>
     */
    private function stepPositions(Span $story): array
    {
        return $this->storyFeatures($story)
            ->map(function (Connection $connection) {
                $position = $connection->connectionSpan?->getMeta('position');

                return [
                    'id' => $connection->id,
                    'position' => is_numeric($position) ? (int) $position : null,
                ];
            })
            ->filter(fn (array $step) => $step['position'] !== null)
            ->values()
            ->all();
    }

    private function featureTarget(string $kind, string $id): ?Span
    {
        if ($kind === 'connection') {
            $connection = Connection::with('connectionSpan')->find($id);

            return $connection?->connectionSpan;
        }

        return Span::find($id);
    }
}
