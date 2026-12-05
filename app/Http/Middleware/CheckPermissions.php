<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Roles and permissions: a page turned off for the user's role is refused; view only refuses saving. */
class CheckPermissions
{
    public function handle(Request $request, Closure $next)
    {
        if (config('app.role') === 'control' || !Auth::check()) return $next($request);
        Permissions::forget();   // roles change while the app runs (queue workers, tests)
        $route = optional($request->route())->getName();
        if (Permissions::allows($route, $request->method())) return $next($request);

        $msg = Permissions::level((string) Permissions::keyFor($route)) === 'view' ? 'You can view this page but not make changes.' : 'You do not have access to this page.';
        if ($request->expectsJson() || $request->ajax() && !$request->header('X-Inertia')) {
            return response()->json(['ok' => false, 'msg' => $msg, 'message' => $msg], 403);
        }
        if ($request->method() !== 'GET') return redirect()->back()->with('pop_error', $msg);

        return redirect()->route('dashboard')->with('pop_error', $msg);
    }
}
