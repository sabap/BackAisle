<?php
declare(strict_types=1);

/** Build the samples indexes outside the web request, then exit. */
const BA_SAMPLE_INDEX_BUILD = true;

require __DIR__ . '/bootstrap.php';
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
require __DIR__ . '/db.php';
require __DIR__ . '/diag.php';

@ini_set('max_execution_time', '0');
@set_time_limit(0);
@ignore_user_abort(true);

ba_diag_boot();
ba_diag_route('/sample-index');
try {
    ba_db();
} catch (Throwable $e) {
    ba_sample_index_mark_fail();
}
