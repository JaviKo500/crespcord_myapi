<?php

/**
 * @file
 * Creates an empty placeholder for every file_managed row with no file on disk.
 *
 * Usage (inside the web container, as www-data):
 *   drush php-script seed-missing-files.php
 *
 * LOCAL ONLY. The local database is production's, but sites/default/files and
 * the private directory are not pulled, so almost every row of file_managed
 * names a file that is not there. That breaks uploads: file_save_upload()
 * resolves a name collision with file_destination(), which only looks at the
 * DISK. A name that is free on disk but taken in file_managed (unique key on
 * uri) is accepted, and the INSERT then dies with "Duplicate entry ... for key
 * 'uri'" — a 500 on POST /api/v1/payments, on claims, on service requests and
 * on any back-office upload that repeats a file name production already has.
 *
 * An empty file at each missing uri makes disk and table agree again, so
 * FILE_EXISTS_RENAME does its job (name.pdf -> name_0.pdf). Idempotent: files
 * that exist are never touched.
 */

$connection = Database::getConnectionInfo();
if ($connection['default']['host'] !== 'db') {
  echo "Refusing to run: this is not the local docker database.\n";
  exit(1);
}

$created = 0;
$failed = 0;
$uris = db_query("SELECT uri FROM {file_managed} WHERE uri LIKE 'private://%' OR uri LIKE 'public://%'")->fetchCol();
foreach ($uris as $uri) {
  if (file_exists($uri)) {
    continue;
  }
  $directory = drupal_dirname($uri);
  if (file_prepare_directory($directory, FILE_CREATE_DIRECTORY) && @file_put_contents($uri, '') !== FALSE) {
    $created++;
  }
  else {
    $failed++;
    echo "Could not create $uri\n";
  }
}

echo "Placeholders created: $created, failed: $failed, rows checked: " . count($uris) . ".\n";
if ($failed) {
  exit(1);
}
