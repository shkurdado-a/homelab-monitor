<?php

return [

    // Nothing is cached across processes; the framework just needs a store.
    'default' => env('CACHE_STORE', 'array'),

];
