<?php

use App\Http\Middleware\AddNoIndexHeader;
use App\Http\Middleware\BlockWritesInReadOnlyMode;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\Locales;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
        $middleware->append(AddNoIndexHeader::class);
        // Deploy window: refuse writes (503 + Retry-After) while storage/framework/readonly exists.
        $middleware->append(BlockWritesInReadOnlyMode::class);
        // Rathalos puts the app in maintenance mode for the whole rollout (Argo CD PreSync `artisan down`, PostSync
        // `artisan up`). The pod's readiness probe is /status, which must keep answering or the new pod never turns Ready.
        $middleware->preventRequestsDuringMaintenance(except: ['status']);
        // LanguageSwitcher.vue writes this cookie directly via
        // document.cookie (plain, unencrypted) before its own navigation
        // click proceeds, specifically so an explicit switch to the
        // no-prefix English route beats a stale preference
        // ShareLinkController::resolvePreferredLocale() would otherwise
        // re-derive from this same cookie. Without this exception, every
        // incoming request's default EncryptCookies middleware tries to
        // decrypt that plaintext value, fails, and silently nulls the
        // cookie out — resolvePreferredLocale() then never sees the
        // client's own explicit choice at all and falls through to
        // Accept-Language, bouncing the visitor straight back to whatever
        // locale their browser prefers. A locale code is never sensitive
        // (validated server-side against Locales::isValid() before use
        // either way), so plaintext is fine here.
        $middleware->encryptCookies(except: ['wtf-locale']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // `php artisan down` throws a plain 503 HttpException from
        // PreventRequestsDuringMaintenance — well before the 'web'
        // middleware group (HandleInertiaRequests, StartSession) ever
        // runs, so none of the usual shared Inertia props (auth,
        // colorPalette, ...) exist here. Render a self-contained page with
        // only what it needs, passed explicitly, using its own root Blade
        // view (maintenance.blade.php) since app.blade.php's csrf_token()
        // call would throw without a started session. Any other
        // HttpException subclass (404, 419, throttling, ...) also has
        // status !== 503 and falls through to Laravel's default handling
        // via the `return null`.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 503 || $request->expectsJson()) {
                return null;
            }

            $locale = Locales::DEFAULT;
            $firstSegment = $request->segment(1);
            if ($firstSegment !== null && Locales::isValid($firstSegment)) {
                $locale = $firstSegment;
            }

            $response = Inertia::render('Errors/Maintenance', [
                'appName' => config('app.name'),
                'locale' => $locale,
                'locales' => Locales::forFrontend(),
            ])
                ->rootView('maintenance')
                ->toResponse($request)
                ->setStatusCode(503);

            // Keeps Retry-After from BlockWritesInReadOnlyMode (or `artisan down --retry`), which the client's
            // automatic retry (resources/js/readOnlyRetry.ts) keys off.
            $response->headers->add($e->getHeaders());

            return $response;
        });
    })->create();
