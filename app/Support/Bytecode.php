<?php

namespace App\Support;

/**
 * Invalidating the compiled bytecode (opcache).
 *
 * On shared hosting — cPanel and LiteSpeed in particular — opcache.validate_timestamps is set to
 * zero or to a long revalidation period, so the compiled copy of a given file stays in the server's
 * memory even if the file is rewritten. The most dangerous thing this affects is
 * bootstrap/cache/routes.php: `optimize` builds it from new code, and the server keeps serving the
 * old route table — so a route just added answers 404 as if it had not been deployed, while the new
 * frontend assets work because they are static files, not code.
 *
 * Deployment here runs inside a web request (the /deploy route and the deployment screen), so
 * invalidating from here hits the memory of the server that serves visitors. From the command line,
 * though, each process has its own separate memory, and invalidating is then no substitute for
 * restarting PHP.
 */
class Bytecode
{
    public static function flush(): bool
    {
        if (! function_exists('opcache_reset') || ! ini_get('opcache.enable')) {
            return false;
        }

        // opcache.restrict_api may block the call, raising a warning rather than an exception.
        return @opcache_reset() === true;
    }
}
