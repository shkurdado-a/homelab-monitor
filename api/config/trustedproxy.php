<?php

return [

    /*
    | Behind a TLS-terminating reverse proxy the real scheme and client
    | address arrive in X-Forwarded-* headers. They are believed only when
    | the request comes from one of these addresses: a comma-separated list
    | of IPs or CIDR ranges, or "*" when the published port is reachable by
    | the proxy alone (bound to 127.0.0.1). Empty: the headers are ignored,
    | so a client cannot forge its address to dodge the login throttle.
    */
    'proxies' => env('TRUSTED_PROXIES'),

];
