<?php
// Copy OUTSIDE the document root. Never put real credentials in this example.
return [
    'enabled' => false,
    'portal' => 'latitudo.bitrix24.ru',
    'app_code' => '', // CODE from app.info, shown by the installation page
    'public_url' => 'https://latitudo.ru/local/apps/deal-sms',
    'api_key' => '',
    'api_url' => 'https://api.httpsms.com', // httpSMS API; set your own HTTPS address for a self-hosted instance
    'from' => '', // SIM number, E.164: +7...
    'allowed_users' => [], // Explicit Bitrix24 employee IDs; empty = deny everyone
    'access_mode' => 'all_employees', // all_employees requires user scope; missing key preserves old allowlist mode
    'templates' => null, // null = approved templates.php; [] = no templates; or custom title/text pairs
    'test_numbers' => [], // Initially only the agreed test number; empty = unrestricted
    'database' => '/var/www/u0916578/data/deal-sms/messages.sqlite',
    'hourly_limit' => 30, // Per employee, includes failed/uncertain attempts
];
