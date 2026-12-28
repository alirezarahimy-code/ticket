<?php
// Compatibility entry point for schedules left by older packages.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
fwrite(STDERR, "The experimental deployment queue is disabled. Use the documented Agent installer.\n");
exit(2);
