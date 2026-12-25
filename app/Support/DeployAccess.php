<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Who is allowed on the deployment screen: the super admin by virtue of their role, or whoever
 * unlocked it with the key.
 *
 * The key is the same DEPLOY_TOKEN that opens the /deploy route, so there is no new authority here
 * — whoever has it can already deploy — only an easier door to it for someone who is not a super
 * admin, like a developer making an urgent fix. The unlock is stored in the session rather than in
 * a link, so the key stays neither in the browser history nor in intermediaries' logs.
 *
 * The DEPLOY_UI_ENABLED flag is above all this: if it is off, the route does not exist for anyone,
 * key holder and super admin alike.
 */
class DeployAccess
{
    public const SESSION_KEY = 'deploy_unlocked';

    /** The stamp of the unlock's last use, by which the idle time is measured. */
    public const SESSION_TOUCHED_KEY = 'deploy_unlocked_at';

    public static function granted(Request $request): bool
    {
        return self::isSuperAdmin($request) || self::unlockedBySession($request);
    }

    public static function isSuperAdmin(Request $request): bool
    {
        return (bool) $request->user()?->hasRole('super-admin');
    }

    /**
     * The unlock by key does not last as long as the session: whoever unlocked on a shared browser
     * and left used to leave the server's door open behind them for as long as the session lived.
     * So idleness is measured, and every authorized request renews the stamp, so no one's ongoing
     * work is cut off and no abandoned session stays open.
     *
     * The super admin is outside all this: their permission is their role, not a key.
     */
    public static function unlockedBySession(Request $request): bool
    {
        if ($request->session()->get(self::SESSION_KEY) !== true) {
            return false;
        }

        if (self::idleTooLong($request)) {
            self::lock($request);

            return false;
        }

        $request->session()->put(self::SESSION_TOUCHED_KEY, now()->getTimestamp());

        return true;
    }

    /**
     * No key configured = no unlocking by key. Without this condition hash_equals would match empty
     * with empty, opening the door to someone who was given nothing.
     */
    public static function configured(): bool
    {
        return (string) config('deploy.token') !== '';
    }

    /**
     * Is it revealed to whoever knocks that the server has no key at all? Revealing it helps the
     * manager diagnose their setup, and to someone probing doors it is useful news. So it is
     * limited to those signed in, and an anonymous visitor is always shown the key form as if there
     * were a key.
     */
    public static function revealsConfiguration(Request $request): bool
    {
        return $request->user() !== null;
    }

    public static function matches(string $provided): bool
    {
        return self::configured() && hash_equals((string) config('deploy.token'), $provided);
    }

    public static function unlock(Request $request): void
    {
        $request->session()->put(self::SESSION_KEY, true);
        $request->session()->put(self::SESSION_TOUCHED_KEY, now()->getTimestamp());

        // A privilege upgrade within an existing session deserves a new id.
        $request->session()->regenerate();
    }

    public static function lock(Request $request): void
    {
        $request->session()->forget([self::SESSION_KEY, self::SESSION_TOUCHED_KEY]);
    }

    /**
     * An unlock without a timestamp — a session from before this condition — counts as expired:
     * safety lies in asking again, not in assuming it is recent.
     */
    private static function idleTooLong(Request $request): bool
    {
        $minutes = (int) config('deploy.ui.unlock_ttl');

        if ($minutes <= 0) {
            return false;
        }

        $touched = $request->session()->get(self::SESSION_TOUCHED_KEY);

        if (! is_int($touched)) {
            return true;
        }

        return (now()->getTimestamp() - $touched) > $minutes * 60;
    }
}
