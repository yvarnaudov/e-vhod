<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Search\GlobalSearch;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SearchController extends Controller
{
    public function __invoke(Request $request, GlobalSearch $search): Response
    {
        $term = trim((string) $request->query('q', ''));

        return Inertia::render('Tenant/Search/Index', [
            'q' => $term,
            'too_short' => $term !== '' && mb_strlen($term) < GlobalSearch::MIN_LENGTH,
            'results' => $search->run($request->user(), $term),
        ]);
    }
}
