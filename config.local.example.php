<?php
// Copy this to config.local.php OUTSIDE the public/ document root and change credentials.
// Alternatively set APP_CONFIG_FILE to an absolute path to a private config file.
return [
    'DB_HOST' => 'localhost',
    'DB_PORT' => '3306',
    'DB_NAME' => 'mental_maths',
    'DB_USER' => 'maths_app',
    'DB_PASSWORD' => 'REPLACE_ME',
    'APP_COOKIE_SECURE' => '1', // Must be 1 when using HTTPS in production.
];
