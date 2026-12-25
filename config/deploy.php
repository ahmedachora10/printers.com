<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Web deployment key
    |--------------------------------------------------------------------------
    |
    | The /deploy route is dead unless this key is set, so the deployment door
    | is not opened by mistake. It is passed in the X-Deploy-Token header or in
    | ?token= and compared in constant time. Generate it once with enough
    | randomness, for example:
    |
    |   php artisan tinker --execute="echo Str::random(48);"
    |
    */

    'token' => env('DEPLOY_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | PHP interpreter
    |--------------------------------------------------------------------------
    |
    | The name `php` on the path on cPanel may be an older version than the one
    | the site runs on, and an alias in ~/.bashrc is not read by cron. So the
    | path is pinned here, for example:
    |
    |   DEPLOY_PHP_BINARY=/opt/cpanel/ea-php83/root/usr/bin/php
    |
    | If left empty, the application looks for ea-php83 in its known locations,
    | otherwise it uses the interpreter it is running on now.
    |
    */

    'php_binary' => env('DEPLOY_PHP_BINARY'),

    /*
    |--------------------------------------------------------------------------
    | Off switch
    |--------------------------------------------------------------------------
    |
    | Closes the route without deleting the key — useful during long maintenance.
    |
    */

    'enabled' => (bool) env('DEPLOY_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Concurrency lock
    |--------------------------------------------------------------------------
    |
    | The seconds the lock is held for, so two deployments do not overlap on the
    | same repository. Make it longer than the longest expected deployment; the
    | lock is released in any case when the request ends.
    |
    */

    'lock_seconds' => (int) env('DEPLOY_LOCK_SECONDS', 1800),

    /*
    |--------------------------------------------------------------------------
    | Remote server
    |--------------------------------------------------------------------------
    |
    | What the app:deploy-remote command needs to launch the deployment from the
    | developer's machine: the site's address and its key. The key here is the
    | DEPLOY_TOKEN set there, not this copy's key, hence a separate name that
    | keeps the two environments from being confused.
    |
    */

    'remote' => [
        'url' => env('DEPLOY_REMOTE_URL'),
        'token' => env('DEPLOY_REMOTE_TOKEN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | In-app deployment screen
    |--------------------------------------------------------------------------
    |
    | /deployment is a screen for choosing the deployment steps and following
    | their output. It is opened by the super admin by their role, or by whoever
    | has the DEPLOY_TOKEN above even without an account.
    |
    | It does not exist — 404 — unless this flag is raised, for both of them, so
    | it can be left off on the client's copy and raised on yours alone.
    |
    */

    'ui' => [
        'enabled' => (bool) env('DEPLOY_UI_ENABLED', false),

        /*
        | The idle time after which the unlock by key closes, in minutes. The
        | unlock used to last as long as the session, so whoever unlocked on a
        | shared browser and left kept the door open behind them. Every
        | authorized request renews the period, so no ongoing work is cut off.
        | Zero disables expiry. The super admin is not affected by this period.
        */
        'unlock_ttl' => (int) env('DEPLOY_UNLOCK_TTL', 30),

        /*
        | Alerts the super admins after this many wrong attempts within a window
        | in minutes. Attempts are already throttled to five per minute, but
        | throttling refuses without telling, so persistent knocking stays
        | invisible until the activity log is read.
        */
        'unlock_alert_threshold' => (int) env('DEPLOY_UNLOCK_ALERT_THRESHOLD', 3),
        'unlock_alert_window' => (int) env('DEPLOY_UNLOCK_ALERT_WINDOW', 15),
    ],

];
