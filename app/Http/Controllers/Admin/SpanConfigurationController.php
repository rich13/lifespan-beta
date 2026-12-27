<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\SpanConfiguration;
use Illuminate\View\View;

class SpanConfigurationController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }

    public function index(SpanConfiguration $configuration): View
    {
        return view('admin.span-configuration.index', $configuration->build());
    }
}
