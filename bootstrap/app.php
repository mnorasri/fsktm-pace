<?php

use App\Http\Middleware\EnsureCurrentStudentStudyPlan;
use App\Http\Middleware\EnsureCurriculumManager;
use App\Http\Middleware\EnsureHod;
use App\Http\Middleware\EnsureOfferingWindowOpen;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureSystemAvailable;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [EnsureSystemAvailable::class]);
        $middleware->api(append: [EnsureSystemAvailable::class]);
        $middleware->prependToPriorityList(
            AuthenticatesRequests::class,
            EnsureSystemAvailable::class,
        );
        $middleware->alias([
            'role' => EnsureRole::class,
            'hod' => EnsureHod::class,
            'curriculum' => EnsureCurriculumManager::class,
            'password.changed' => EnsurePasswordChanged::class,
            'offering.window' => EnsureOfferingWindowOpen::class,
            'study-plan.current' => EnsureCurrentStudentStudyPlan::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if ($response->getStatusCode() !== 419 || $request->is('api/*') || $request->expectsJson()) {
                return $response;
            }

            if ($request->hasSession()) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect()->route('login', status: 303)
                ->withErrors(['session' => 'Your session has expired. Please sign in again.']);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
