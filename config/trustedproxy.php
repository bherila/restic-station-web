<?php

return [
    // Addresses of the reverse proxies in front of this app, with commas. Without them every visitor
    // seems to come from the proxy, and all of them share one limit on how often they may try things.
    'proxies' => env('TRUSTED_PROXIES'),
];
