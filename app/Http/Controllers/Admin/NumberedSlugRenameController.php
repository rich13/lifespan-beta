<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\NumberedSlugRenamePreview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class NumberedSlugRenameController extends Controller
{
    public function __construct(private NumberedSlugRenamePreview $preview)
    {
    }

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $preview = $this->preview->preview($filters['q'], $filters['type']);
        $groups = $this->paginate($preview['groups'], $request);

        return view('admin.tools.numbered-slug-renames', [
            'groups' => $groups,
            'duplicates' => $preview['duplicates'],
            'counts' => $preview['counts'],
            'filters' => $filters,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'dry_run' => ['required', 'boolean'],
            'groups' => ['required', 'array', 'min:1'],
            'groups.*' => ['required', 'string', 'max:255'],
            'q' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:50'],
        ]);

        $dryRun = $request->boolean('dry_run', true);
        $result = $this->preview->apply(
            array_values($validated['groups']),
            $dryRun,
            $request->user()?->id
        );

        $slugWord = $result['renamed'] === 1 ? 'slug' : 'slugs';
        $groupWord = $result['groups'] === 1 ? 'group' : 'groups';
        $message = $dryRun
            ? "Dry run: {$result['renamed']} {$slugWord} in {$result['groups']} {$groupWord} would be renamed. No changes were saved."
            : "Renamed {$result['renamed']} {$slugWord} in {$result['groups']} {$groupWord}.";

        if ($result['skipped'] > 0) {
            $message .= " {$result['skipped']} rows were skipped.";
        }

        return redirect()
            ->route('admin.tools.numbered-slug-renames', array_filter($this->filters($request)))
            ->with('status', $message);
    }

    /**
     * @return array{q: string, type: string}
     */
    private function filters(Request $request): array
    {
        return [
            'q' => trim((string) $request->input('q', '')),
            'type' => trim((string) $request->input('type', '')),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $groups
     */
    private function paginate($groups, Request $request): LengthAwarePaginator
    {
        $page = max(1, (int) $request->input('page', 1));
        $perPage = 25;

        return new LengthAwarePaginator(
            $groups->forPage($page, $perPage)->values(),
            $groups->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );
    }
}
