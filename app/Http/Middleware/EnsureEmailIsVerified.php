<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified as Middleware;
use Illuminate\Http\Request;

class EnsureEmailIsVerified extends Middleware
{
    /**
     * Skip email verification while an admin is impersonating via the user switcher.
     *
     * Unverified users cannot sign in themselves, but the switcher can still
     * authenticate as them. Without this skip, verified routes (including
     * logout and switch-back) trap the session on /email/verify.
     */
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        if ($this->isImpersonatingViaUserSwitcher($request)) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute);
    }

    private function isImpersonatingViaUserSwitcher(Request $request): bool
    {
        return config('features.user_switcher_enabled')
            && $request->user()
            && $request->session()->has('admin_user_id');
    }
}
