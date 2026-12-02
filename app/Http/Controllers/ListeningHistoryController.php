<?php

namespace App\Http\Controllers;

use App\Models\ListeningEvent;
use App\Services\ListeningHistoryImportService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ListeningHistoryController extends Controller
{
    public function index(): View
    {
        return view('history', [
            'error' => null,
            'listens' => ListeningEvent::count(),
            'tracks' => ListeningEvent::distinct()->count('spotify_id'),
            'firstPlayed' => ListeningEvent::min('played_at'),
            'lastPlayed' => ListeningEvent::max('played_at'),
        ]);
    }

    public function store(Request $request, ListeningHistoryImportService $importer): RedirectResponse
    {
        $request->validate([
            'history' => ['required', 'file', 'mimes:zip', 'max:25600'],
        ]);
        $result = $importer->fromZip($request->file('history')->getRealPath());

        return to_route('history')->with('status', number_format($result['imported']) . ' listens imported. ' . number_format($result['duplicates']) . ' duplicates skipped. Your listening history will help shape your next suggestions.');
    }
}
