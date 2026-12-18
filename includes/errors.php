<?php
/** A validation problem the user can fix (reported to the browser with HTTP 422). */
if (!class_exists('UserError', false)) {
    class UserError extends RuntimeException {}
}
