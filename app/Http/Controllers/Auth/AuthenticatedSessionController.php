<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        // ダッシュボードが閲覧可能メニューからOFFにされている管理者は、
        // メニュー表示順で一番上にあるON済みページへログイン後に飛ばす
        $admin = Auth::guard('web')->user();
        $fallback = route('admin.dashboard', absolute: false);
        if ($admin && !$admin->canAccessMenu('dashboard')) {
            $firstRoute = $admin->firstAccessibleRoute();
            if ($firstRoute) {
                $fallback = route($firstRoute, absolute: false);
            }
        }

        return redirect()->intended($fallback);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
