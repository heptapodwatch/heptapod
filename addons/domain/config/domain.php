<?php

declare(strict_types=1);

return [
    'rdap_overrides' => [
        'de' => 'https://rdap.denic.de/',
        'ch' => 'https://rdap.nic.ch/',
        'io' => 'https://rdap.identitydigital.services/rdap/',
        'us' => 'https://rdap.nic.us/',
    ],
    'whois_only' => ['at', 'eu'],
    // DENIC and SWITCH publish no expiry date in RDAP, and their WHOIS refuses automated clients or omits it too.
    'registry_does_not_publish' => ['de', 'ch'],
];
