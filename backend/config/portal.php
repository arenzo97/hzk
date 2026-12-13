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

];
