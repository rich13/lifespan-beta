<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\EcholocationStarterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EcholocationStarterController extends Controller
{
    public function __construct(private EcholocationStarterService $starter)
    {
    }

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $collection = $this->starter->collection($request->user());

        return view('admin.tools.echolocation-starter', [
            'collection' => $collection,
            'candidates' => $this->starter->paginatedCandidates($filters),
            'counts' => $this->starter->counts($filters),
            'filters' => $filters,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:add,remove'],
            'keys' => ['required', 'array', 'min:1'],
            'keys.*' => ['required', 'string', 'max:80'],
        ]);

        $keys = array_values($validated['keys']);
        $filters = $this->filters($request);

        if ($validated['action'] === 'add') {
            $changed = $this->starter->addKeys($keys, $request->user());
            $status = $changed === 1
                ? 'Added 1 moment to the starter collection.'
                : 'Added '.$changed.' moments to the starter collection.';
        } else {
            $changed = $this->starter->removeKeys($keys);
            $status = $changed === 1
                ? 'Removed 1 moment from the starter collection.'
                : 'Removed '.$changed.' moments from the starter collection.';
        }

        return redirect()
            ->route('admin.tools.echolocation-starter', $filters)
            ->with('status', $status);
    }

    /**
     * @return array{q: string, kind: string, status: string}
     */
    private function filters(Request $request): array
    {
        return [
            'q' => trim((string) $request->input('q', '')),
            'kind' => (string) $request->input('kind', ''),
            'status' => (string) $request->input('status', ''),
        ];
    }
}
