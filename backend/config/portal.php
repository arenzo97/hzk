<?php

return [

    /*
    | The members' portal lives on its own host, next to the admin panel.
    */
    'url' => env('PORTAL_URL', 'http://portal.localhost'),

    /*
    | The public website, where attached pages are linked to.
    */
    'site_url' => env('SITE_URL', 'http://localhost'),

    /*
    | The timezone "today" and "past" are judged in for rotas. Empty or unset
    | means the app timezone, which PortalTime resolves at call time.
    */
    'timezone' => env('PORTAL_TIMEZONE'),

];
