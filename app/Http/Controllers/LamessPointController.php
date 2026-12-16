<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Features\Feature;
use App\Domain\Points\Countries;
use App\Domain\Points\PointRequestService;
use App\Models\LamessPoint;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Pagina pubblica «Lamèss Point»: mappa dei locali dove si acquista sul posto e modulo «Diventa Lamèss Point». */
class LamessPointController extends Controller
{
    private const MESSAGES = [
        'required' => 'Compila questo campo.', 'email' => 'Inserisci un indirizzo email valido.', 'max' => 'Testo troppo lungo.',
        'in' => 'Scelta non valida.', 'accepted' => 'Per inviare la richiesta devi acconsentire al trattamento dei dati.',
    ];

    public function index(): View
    {
        $points = LamessPoint::onMap()->orderBy('sort_order')->orderBy('name')->get()->map(fn (LamessPoint $p) => [
            'id' => $p->id, 'name' => $p->name, 'description' => $p->description,
            'address' => $p->fullAddress(), 'city' => $p->city, 'postcode' => $p->postcode, 'province' => $p->province,
            'country' => $p->country, 'countryName' => Countries::name($p->country),
            'lat' => $p->latitude, 'lng' => $p->longitude,
            'phone' => $p->phone, 'email' => $p->email, 'website' => $p->website, 'instagram' => $p->instagram, 'facebook' => $p->facebook,
            'hours' => $p->opening_hours, 'photo' => $p->photoUrl(),
        ])->values();

        return view('site.front.lamess-point', [
            'points' => $points,
            'countries' => $points->pluck('countryName', 'country')->sort()->all(),
            'requestOpen' => Feature::enabled('site.front.point_request'),
            'requestCountries' => Countries::options(),
        ]);
    }

    public function store(Request $request, PointRequestService $requests): RedirectResponse
    {
        abort_unless(Feature::enabled('site.front.point_request'), 404);
        // trappola per i robot: un campo nascosto che una persona non compila
        if ($request->filled('website')) {
            return redirect('/lamess-point#diventa')->with('point_request_sent', true);
        }
        $data = $request->validate([
            'business_name' => 'required|string|max:150', 'contact_name' => 'required|string|max:150',
            'email' => 'required|email:rfc|max:190', 'phone' => 'required|string|max:40',
            'city' => 'required|string|max:100', 'country' => 'required|in:'.implode(',', array_keys(Countries::options())),
            'message' => 'nullable|string|max:2000', 'privacy' => 'accepted',
        ], self::MESSAGES, [
            'business_name' => 'nome del locale', 'contact_name' => 'nome e cognome', 'phone' => 'telefono', 'city' => 'città', 'country' => 'paese', 'message' => 'messaggio',
        ]);
        if (! $requests->hasPending($data['email'])) {
            $requests->submit($data, $request->ip());
        }

        return redirect('/lamess-point#diventa')->with('point_request_sent', true);
    }
}
