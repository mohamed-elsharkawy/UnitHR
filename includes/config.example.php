<?php
/**
 * UnitHR - local deployment secrets (NOT distributed).
 *
 * This file overrides the non-secret defaults in includes/config.php and is
 * also read by api/index.php. Keep it out of every published package and
 * repository: it is already listed in .gitignore.
 *
 * Copy includes/config.example.php to includes/config.local.php and fill in
 * the values for your installation.
 */
return [
    'dbhost'      => '127.0.0.1',
    'dbport'      => 3306,
    'dbuser'      => 'root',
    'dbpass'      => 'AdminNewp@ss01',
    'dbname'      => 'unithr',
    'dbprefix'    => 'uhr_',
    // Key used by the reversible legacy encryption helpers.
    'encrypt_key' => 'UnitHR-Secret-Key-2026-Change-In-Production',
    // HMAC secret for short-lived API bearer tokens.
    'apisecret'   => 'CHANGE_ME_RANDOM_64_HEX',
];
