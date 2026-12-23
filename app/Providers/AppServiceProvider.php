<?php

namespace App\Providers;

use App\Models\User;
use App\Support\VapidKeys;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use NotificationChannels\WebPush\WebPushChannel;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Date::use(CarbonImmutable::class);

        // Em dev: erro em lazy loading (N+1), atributos inexistentes e mass assignment silencioso.
        Model::shouldBeStrict(! $this->app->isProduction());

        // Super usuário: gerencia as contas e vê o histórico de atividades (não vê as finanças de ninguém)
        Gate::define('admin', fn (User $user) => $user->isAdmin());

        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(60)->by($request->bearerToken() ?: (string) $request->ip()));
        RateLimiter::for('mcp-write', fn (Request $request) => Limit::perMinute(10)->by($request->bearerToken() ?: (string) $request->ip()));
        RateLimiter::for('oauth-register', fn (Request $request) => Limit::perMinute(20)->by((string) $request->ip()));

        if ($this->app->isProduction()) {
            URL::forceHttps();
        }

        // Web Push: garante as chaves VAPID (geradas e guardadas no storage se não houver no .env)
        $this->app->beforeResolving(WebPushChannel::class, fn () => VapidKeys::ensure());
    }
}
