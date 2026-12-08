<?php

namespace App\Providers;

use App\Auth\JwtGuard;
use App\Models\User;
use App\Services\Fiscal\FiscalProvider;
use App\Services\Fiscal\NoopFiscalProvider;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // FBR provision: swap for the real provider when integrating (§5 of PLAN.md).
        $this->app->bind(FiscalProvider::class, NoopFiscalProvider::class);
        // Docs live under /api/docs instead of Scramble's /docs/api (see boot()).
        Scramble::ignoreDefaultRoutes();
    }

    public function boot(): void
    {
        // Bearer JWT access tokens (config/auth.php → guards.api).
        Auth::viaRequest('jwt', new JwtGuard);

        // super-admin passes every permission check.
        Gate::before(fn (User $user) => $user->hasRole(User::SUPER_ADMIN) ? true : null);

        // Resources return the object itself, not { data: … } (same as mess_soft's API).
        JsonResource::withoutWrapping();

        // Sign-in, refresh and password change: 10/min per IP (off in tests).
        RateLimiter::for('auth', fn (Request $request) => app()->environment('testing')
            ? Limit::none()
            : Limit::perMinute(10)->by($request->ip()));

        // OpenAPI docs at /api/docs (JSON: /api/docs.json) — local environment only by default.
        Scramble::registerUiRoute('api/docs');
        Scramble::registerJsonSpecificationRoute('api/docs.json');
        Scramble::configure()
            ->withDocumentTransformers(function (OpenApi $openApi) {
                $openApi->secure(SecurityScheme::http('bearer', 'JWT'));
            });
    }
}
