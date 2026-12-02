<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Contests\ContestProgress;
use Illuminate\Http\Request;

/** «Contest»: i bonus temporanei con l'avanzamento dell'incaricato. */
class AreaContestController extends Controller
{
    public function index(Request $request, ContestProgress $progress)
    {
        $c = $request->user()->consultant;
        abort_if($c === null || $c->status === 'terminated', 404);

        return view('site.area.contests', ['items' => $progress->for($c)]);
    }
}
