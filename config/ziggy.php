<?php

return [

    /*
     * The route() helper ships in the JavaScript bundle (resources/js/app.ts). @routes prints the
     * route list only, instead of a second copy of the helper in the HTML of every page.
     */
    'skip-route-function' => true,

    // The pages never call these routes by name.
    'except' => ['api.*', 'sanctum.*', 'storage.*'],

];
