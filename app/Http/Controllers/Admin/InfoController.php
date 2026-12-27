<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\OntologyGraph;
use App\Services\Admin\SystemStatistics;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class InfoController extends Controller
{
    private const STATISTICS_CACHE_KEY = 'admin.info.statistics';

    private const STATISTICS_CACHE_SECONDS = 600;

    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }

    public function index(): RedirectResponse
    {
        return redirect()->route('admin.info.statistics');
    }

    public function statistics(Request $request, SystemStatistics $statistics): View
    {
        if ($request->boolean('refresh')) {
            Cache::forget(self::STATISTICS_CACHE_KEY);
        }

        $report = Cache::remember(
            self::STATISTICS_CACHE_KEY,
            self::STATISTICS_CACHE_SECONDS,
            fn () => $statistics->gather()
        );

        return view('admin.info.statistics', [
            'report' => $report,
        ]);
    }

    public function ontology(OntologyGraph $ontology): View
    {
        return view('admin.info.ontology', [
            'graph' => $ontology->build(),
        ]);
    }
}
