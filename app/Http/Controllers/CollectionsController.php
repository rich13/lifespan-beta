<?php

namespace App\Http\Controllers;

use App\Models\Span;
use App\Models\Connection;
use App\Support\StoredImageUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CollectionsController extends Controller
{
    /**
     * Display a listing of all collections (public)
     */
    public function index(Request $request)
    {
        $collections = Span::where('type_id', 'collection')
            ->where('access_level', 'public')
            ->orderBy('name')
            ->get();

        return view('collections.index', compact('collections'));
    }

    /**
     * Display the specified collection (public)
     */
    public function show(\App\Models\Span $collection)
    {
        // Ensure this is a collection
        if (!$collection->isCollection()) {
            abort(404);
        }

        // Collections are public, so anyone can view them
        $contents = $collection->getCollectionContents();

        $coverPhotoSpan = $collection->coverPhotoSpan();

        return view('collections.show', compact('collection', 'contents', 'coverPhotoSpan'));
    }

    /**
     * Search public photos that can be used as a collection cover (admin only)
     */
    public function searchCoverPhotos(Request $request, Span $collection)
    {
        if (! Auth::check() || ! Auth::user()->is_admin) {
            abort(403, 'Only administrators can modify collections.');
        }

        if (! $collection->isCollection()) {
            abort(403);
        }

        $term = trim((string) $request->query('q', ''));
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);

        $photosQuery = Span::query()
            ->where('type_id', 'thing')
            ->whereJsonContains('metadata->subtype', 'photo')
            ->where('access_level', 'public');

        if ($term !== '') {
            $photosQuery->whereRaw('name ILIKE ? ESCAPE ?', ['%'.$escaped.'%', '\\'])
                ->orderBy('name');
        } else {
            $photosQuery->orderByDesc('updated_at');
        }

        $photos = $photosQuery
            ->limit(40)
            ->get()
            ->map(function (Span $photo) {
                $thumbnailUrl = StoredImageUrl::forSpan($photo, 'thumbnail');
                if (! $thumbnailUrl) {
                    return null;
                }

                return [
                    'id' => $photo->id,
                    'name' => $photo->name,
                    'thumbnail_url' => $thumbnailUrl,
                ];
            })
            ->filter()
            ->take(12)
            ->values();

        return response()->json([
            'success' => true,
            'photos' => $photos,
        ]);
    }

    /**
     * Set or replace a collection cover photo (admin only)
     */
    public function setCoverPhoto(Request $request, Span $collection)
    {
        if (! Auth::check() || ! Auth::user()->is_admin) {
            abort(403, 'Only administrators can modify collections.');
        }

        if (! $collection->isCollection()) {
            abort(403);
        }

        $validated = $request->validate([
            'photo_id' => 'required|exists:spans,id',
        ]);

        $photo = Span::findOrFail($validated['photo_id']);

        if (! $photo->isPhoto()) {
            return response()->json([
                'success' => false,
                'message' => 'Please choose a photo.',
            ], 422);
        }

        if ($photo->access_level !== 'public') {
            return response()->json([
                'success' => false,
                'message' => 'Cover photos must be public.',
            ], 422);
        }

        if (! StoredImageUrl::forSpan($photo, 'large')) {
            return response()->json([
                'success' => false,
                'message' => 'That photo has no image to use as a cover.',
            ], 422);
        }

        if (! $collection->setCoverPhoto($photo)) {
            return response()->json([
                'success' => false,
                'message' => 'Could not set that cover photo.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Cover photo updated successfully.',
        ]);
    }

    /**
     * Remove a collection cover photo (admin only)
     */
    public function removeCoverPhoto(Request $request, Span $collection)
    {
        if (! Auth::check() || ! Auth::user()->is_admin) {
            abort(403, 'Only administrators can modify collections.');
        }

        if (! $collection->isCollection()) {
            abort(403);
        }

        if (! $collection->removeCoverPhoto()) {
            return response()->json([
                'success' => false,
                'message' => 'This collection has no cover photo.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Cover photo removed successfully.',
        ]);
    }

    /**
     * Store a newly created collection (admin only)
     */
    public function store(Request $request)
    {
        // Check if user is admin
        if (!Auth::check() || !Auth::user()->is_admin) {
            abort(403, 'Only administrators can create collections.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $collection = Span::create([
            'name' => $validated['name'],
            'type_id' => 'collection',
            'description' => $validated['description'] ?? null,
            'owner_id' => Auth::id(),
            'updater_id' => Auth::id(),
            'state' => 'complete',
            'access_level' => 'public'
        ]);

        return redirect()->route('collections.show', $collection->slug)
            ->with('success', 'Collection created successfully.');
    }

    /**
     * Add an item to a collection (admin only)
     */
    public function addItem(Request $request, Span $collection)
    {
        // Check if user is admin
        if (!Auth::check() || !Auth::user()->is_admin) {
            abort(403, 'Only administrators can modify collections.');
        }

        // Ensure this is a collection
        if (!$collection->isCollection()) {
            abort(403);
        }

        $validated = $request->validate([
            'item_id' => 'required|exists:spans,id',
        ]);

        $item = Span::findOrFail($validated['item_id']);

        if ($collection->addToCollection($item)) {
            return response()->json([
                'success' => true,
                'message' => 'Item added to collection successfully.'
            ]);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Item is already in this collection.'
            ], 422);
        }
    }

    /**
     * Remove an item from a collection (admin only)
     */
    public function removeItem(Request $request, Span $collection)
    {
        // Check if user is admin
        if (!Auth::check() || !Auth::user()->is_admin) {
            abort(403, 'Only administrators can modify collections.');
        }

        // Ensure this is a collection
        if (!$collection->isCollection()) {
            abort(403);
        }

        $validated = $request->validate([
            'item_id' => 'required_without:connection_id|nullable|exists:spans,id',
            'connection_id' => 'required_without:item_id|nullable|exists:connections,id',
        ]);

        if (! empty($validated['connection_id'])) {
            $connection = Connection::query()->findOrFail($validated['connection_id']);
            $removed = $collection->removeContainsConnection($connection);
        } else {
            $item = Span::findOrFail($validated['item_id']);
            $removed = $collection->removeFromCollection($item);
        }

        if ($removed) {
            return response()->json([
                'success' => true,
                'message' => 'Item removed from collection successfully.'
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Item was not in this collection.'
        ], 422);
    }

    /**
     * Remove several collection entries (admin only)
     */
    public function removeItems(Request $request, Span $collection)
    {
        if (!Auth::check() || !Auth::user()->is_admin) {
            abort(403, 'Only administrators can modify collections.');
        }

        if (!$collection->isCollection()) {
            abort(403);
        }

        $validated = $request->validate([
            'connection_ids' => 'required|array|min:1',
            'connection_ids.*' => 'required|exists:connections,id',
        ]);

        $removed = 0;
        foreach ($validated['connection_ids'] as $connectionId) {
            $connection = Connection::query()->find($connectionId);
            if ($connection && $collection->removeContainsConnection($connection)) {
                $removed++;
            }
        }

        if ($removed === 0) {
            return response()->json([
                'success' => false,
                'message' => 'None of those items were in this collection.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'removed' => $removed,
            'message' => $removed === 1
                ? 'Item removed from collection successfully.'
                : $removed.' items removed from collection successfully.',
        ]);
    }

    /**
     * Get collections containing a specific item (public)
     */
    public function getContainingCollections(Span $item)
    {
        $collections = $item->getContainingCollections();

        return response()->json([
            'success' => true,
            'collections' => $collections->map(function ($collection) {
                return [
                    'id' => $collection->id,
                    'name' => $collection->name,
                    'description' => $collection->description,
                    'slug' => $collection->slug
                ];
            })
        ]);
    }

    /**
     * Add or remove an item from a collection (admin only)
     */
    public function toggleItem(Request $request, Span $collection)
    {
        // Check if user is admin
        if (!Auth::check() || !Auth::user()->is_admin) {
            abort(403, 'Only administrators can modify collections.');
        }

        // Ensure this is a collection
        if (!$collection->isCollection()) {
            abort(403);
        }

        $validated = $request->validate([
            'action' => 'required|in:add,remove',
            'model_id' => 'required',
            'model_class' => 'required|in:App\Models\Span,App\Models\Connection'
        ]);

        $action = $validated['action'];
        $modelId = $validated['model_id'];
        $modelClass = $validated['model_class'];

        // Get the model instance
        $model = null;
        if ($modelClass === 'App\\Models\\Span' || $modelClass === 'App\Models\Span') {
            $model = Span::find($modelId);
        } elseif ($modelClass === 'App\\Models\\Connection' || $modelClass === 'App\Models\Connection') {
            $model = Connection::find($modelId);
        }

        if (!$model) {
            abort(404);
        }

        $success = false;
        $message = '';

        if ($action === 'add') {
            if ($model instanceof Span) {
                $success = $collection->addToCollection($model);
                $message = $success ? 'Item added to collection successfully.' : 'Item is already in this collection.';
            } elseif ($model instanceof Connection && $model->connectionSpan) {
                $success = $collection->addToCollection($model->connectionSpan);
                $message = $success ? 'Item added to collection successfully.' : 'Item is already in this collection.';
            }
        } else {
            if ($model instanceof Span) {
                $success = $collection->removeFromCollection($model);
                $message = $success ? 'Item removed from collection successfully.' : 'Item was not in this collection.';
            } elseif ($model instanceof Connection && $model->connectionSpan) {
                $success = $collection->removeFromCollection($model->connectionSpan);
                $message = $success ? 'Item removed from collection successfully.' : 'Item was not in this collection.';
            }
        }

        return response()->json([
            'success' => $success,
            'message' => $message
        ]);
    }
}

