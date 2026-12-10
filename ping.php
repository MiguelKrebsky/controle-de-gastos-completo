<?php
declare(strict_types=1);

http_response_code(204);
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex');
exit;
