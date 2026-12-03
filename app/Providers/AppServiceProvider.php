<?php

namespace App\Providers;

use App\Services\SpotifyService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $loader = AliasLoader::getInstance();

        // Register aliases
        $loader->alias('Carbon', Carbon::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::unguard();

        // Share one player across all application pages.
        View::composer('partials.player', fn ($view) => $view->with('playbackEnabled', app(SpotifyService::class)->hasPlaybackAccess()));

        // Force HTTPS scheme
        if (! app()->environment('local')) {
            URL::forceScheme('https');
            request()->headers->set('X-Forwarded-Proto', 'https');
        }
    }
}
