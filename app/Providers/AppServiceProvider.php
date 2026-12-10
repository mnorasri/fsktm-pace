<?php

namespace App\Providers;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('partials.app-version', function (\Illuminate\View\View $view): void {
            $view->with('appVersion', Schema::hasTable('settings')
                ? Setting::get('app_version', config('app.version'))
                : config('app.version'));
        });
    }
}
