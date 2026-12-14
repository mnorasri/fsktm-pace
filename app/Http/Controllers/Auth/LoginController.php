<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DefaultPasswords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function show(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route(
                Auth::user()->must_change_password ? 'password.change' : Auth::user()->dashboardRoute()
            );
        }

        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if ($request->routeIs('admin.login.store')) {
            $credentials['role'] = User::ROLE_ADMIN;
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        $user = Auth::user();

        if ($user->status !== 'active') {
            Auth::logout();

            throw ValidationException::withMessages([
                'email' => 'This account has been deactivated. Please contact the administrator.',
            ]);
        }

        $request->session()->regenerate();

        // Signing in with a shared default password means this account has not
        // chosen its own yet — every role, administrators included, is asked
        // for a new one before the portal opens. This also catches accounts
        // whose flag was never set (e.g. created by an older seed).
        if (DefaultPasswords::matches((string) $request->input('password')) && ! $user->must_change_password) {
            $user->forceFill(['must_change_password' => true])->save();
        }

        // A default password is a first sign-in: choose a new one before the
        // rest of the portal opens.
        if ($user->must_change_password) {
            return redirect()->route('password.change')
                ->with('status', 'Welcome, '.str($user->name)->before(' ').'! Please choose a new password.');
        }

        return redirect()->intended(route($user->dashboardRoute()))
            ->with('status', 'Welcome back, '.str($user->name)->before(' ').'!');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'You have been signed out.');
    }
}
