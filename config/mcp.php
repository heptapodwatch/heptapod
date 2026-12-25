<?php

declare(strict_types=1);

return [
    // Where an app may receive its answer: any HTTPS address, or plain HTTP on the user's own machine (any port).
    'redirect_domains' => ['https://', 'http://localhost', 'http://127.0.0.1', 'http://[::1]'],
    // Editors that receive it through their own URL scheme (RFC 8252).
    'custom_schemes' => ['cursor', 'vscode'],
    // This instance's own address, from APP_URL.
    'authorization_server' => null,
    'clients' => [],
];
