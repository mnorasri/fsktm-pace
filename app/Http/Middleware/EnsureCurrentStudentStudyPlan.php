<?php

namespace App\Http\Middleware;

use App\Services\StudentStudyPlanSyncService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCurrentStudentStudyPlan
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isStudent()) {
            app(StudentStudyPlanSyncService::class)->synchronize($request->user());
        }

        return $next($request);
    }
}
