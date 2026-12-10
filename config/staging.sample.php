<?php
/**
 * Staging: where Settings > "Load production copy" copies FROM and TO.
 *
 * ON THE STAGING SITE ONLY: copy this file to config/staging.php and fill it
 * in. config/staging.php holds the live database's password, so it is never
 * committed to git and never uploaded to the live portal.
 *
 * The copy only runs on a site whose config/app.php says
 * define('APP_ENV', 'staging'), and From and To must be different databases.
 *
 * "host" may carry a port: 'localhost;port=3307'.
 */
return [
    // FROM: the live portal's database. It is only read, never written.
    // Safest: a MySQL user that can only read the live database
    // (cPanel > MySQL Databases: create a user and add it to the live
    // database with just SELECT and SHOW VIEW).
    'from' => [
        'host'     => 'localhost',
        'dbName'   => 'mandari1_portal',
        'username' => '',
        'password' => '',
    ],

    // TO: the staging database that is emptied and refilled with the copy.
    // Leave dbName empty to use this staging site's own database
    // (the one in config/database.php), which is what you normally want.
    'to' => [
        'host'     => 'localhost',
        'dbName'   => '',
        'username' => '',
        'password' => '',
    ],
];
