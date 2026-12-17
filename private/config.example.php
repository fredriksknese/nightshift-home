<?php
/**
 * Site configuration. Copy to private/config.php and fill in.
 * config.php holds secrets: it is git-ignored and blocked from the web by private/.htaccess.
 */

if (!defined('APP_RUNNING')) {
    http_response_code(403);
    exit('Forbidden');
}

return [
    'db' => [
        'host'    => 'localhost',
        'port'    => 3306,
        'name'    => 'nightshift',
        'user'    => 'nightshift',
        'pass'    => 'change-me',
        'charset' => 'utf8mb4',
    ],

    'mail' => [
        'smtp' => [
            'host'       => 'smtp.example.com',
            'port'       => 587,            // 587 = STARTTLS, 465 = SSL/TLS
            'encryption' => 'tls',          // tls (STARTTLS) or ssl
            'user'       => 'janitor@example.com',
            'pass'       => 'change-me',
            'from_email' => 'janitor@example.com',
            'from_name'  => 'Nightshift',
            'reply_to'   => '',
        ],
    ],

    'tokens' => [
        // Long random string. Signs unsubscribe links and salts IP hashes. Generate with:
        //   php -r 'echo bin2hex(random_bytes(32));'
        'app_secret'   => 'change-me',
        // Optional read-only GitHub token owned by the site (raises the API rate limit from 60/h):
        'github_token' => '',
        // Optional read-only tokens for GitLab.com and Codeberg (raise their rate limits; each is sent only to its own host):
        'gitlab_token'   => '',
        'codeberg_token' => '',
    ],

    'app' => [
        'name'     => 'Nightshift',
        'base_url' => '',      // e.g. https://nightshift-home.com once HTTPS works; empty = from the request
        'debug'    => false,
    ],
];
