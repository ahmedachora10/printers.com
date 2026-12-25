<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 228: a branch whose subscription and grace period have ended becomes "read-only" for all its
 * users — they view, print and export but write nothing. One place for all write requests instead
 * of a condition in every controller.
 *
 * Always allowed: reading, logging out, notifications, profile and password, an impersonating super
 * admin (to fix what is needed), and the agent (their portal is read-only and serves more than one
 * branch). The refusal is a validation error rather than a 403 page: the form keeps its contents,
 * and the banner at the top of the page explains why.
 */
class EnsureBranchSubscriptionActive
{
    private const ALWAYS_ALLOWED = ['logout', 'impersonate.leave', 'notifications.*', 'profile.*', 'password.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            $user === null
            || $request->isMethodSafe()
            || $request->routeIs(...self::ALWAYS_ALLOWED)
            || $request->session()->has('impersonator_id')
            || $user->roleName?->isAgent()
            || $user->workBranch()?->subscriptionState() !== 'expired'
        ) {
            return $next($request);
        }

        throw ValidationException::withMessages([
            'subscription' => 'انتهى اشتراك الفرع — النظام في وضع القراءة فقط، راجع الإدارة',
        ]);
    }
}
