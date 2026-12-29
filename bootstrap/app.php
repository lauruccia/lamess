<?php

use App\Http\Middleware\ApplyLocale;
use App\Http\Middleware\BlockSuspendedAccounts;
use App\Http\Middleware\BlockWhileImpersonating;
use App\Http\Middleware\FeatureGate;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ShopLoginRequired;
use App\Http\Middleware\SiteClosed;
use App\Http\Middleware\StripLocalePrefix;
use App\Http\Middleware\ThrottlePerRoute;
use App\Http\Middleware\TrackVisit;
use App\Support\Errors\ErrorExplainer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // il cookie referral contiene solo un codice pubblico: non serve cifrarlo
        $middleware->encryptCookies(except: ['lm_ref', 'lm_lang']);
        // «/en/negozio» → «/negozio» prima del routing; la lingua si sceglie poi, dopo la sessione (ApplyLocale)
        $middleware->prepend(StripLocalePrefix::class);
        // utenti già autenticati che aprono /registrazione o /accedi vanno all'area riservata (non a «/», che rimanda a /registrazione: loop)
        $middleware->redirectUsersTo('/area');
        $middleware->append(SecurityHeaders::class);
        // dopo la sessione, così sa chi è collegato: il sito resta chiuso ai visitatori finché non si apre da Impostazioni
        $middleware->web(append: [ApplyLocale::class, SiteClosed::class, BlockSuspendedAccounts::class, TrackVisit::class]);
        // e prima del controllo di accesso: anche /area deve mostrare «Lamèss apre presto», non il rinvio al login
        $middleware->appendToPriorityList(after: StartSession::class, append: ApplyLocale::class);
        $middleware->appendToPriorityList(after: ApplyLocale::class, append: SiteClosed::class);
        $middleware->alias(['impersonation.safe' => BlockWhileImpersonating::class, 'shop.login' => ShopLoginRequired::class, 'feature' => FeatureGate::class, 'throttle' => ThrottlePerRoute::class]);
        $middleware->validateCsrfTokens(except: ['webhooks/*', 'csp-segnalazioni']); // server-to-server, autenticate dalla firma; segnalazioni automatiche del browser (scrivono solo nel log)
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Errori del server: niente «500» generico. Ogni errore ha un codice di riferimento, scritto nel log e mostrato sulla pagina
        // che spiega che cosa è successo e che cosa ne è stato dell'ordine (App\Support\Errors\ErrorExplainer).
        $exceptions->context(fn (): array => app()->runningInConsole() && ! app()->runningUnitTests() ? [] : ['rif' => ErrorExplainer::reference(request()), 'url' => request()->method().' '.request()->path()]);
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request): Response => ErrorExplainer::respond($response, $e, $request));
    })->create();
