<?php
declare(strict_types=1);

use LinkMeta\ApiError;
use function LinkMeta\handleRequest;
use function LinkMeta\sendJsonResponse;

ini_set('display_errors', '0');
require_once __DIR__ . '/src/Api.php';

try {
    sendJsonResponse(handleRequest($_SERVER, $_GET, (string) getenv('LINKMETA_API_KEYS')));
} catch (ApiError $error) {
    if ($error->status === 401) {
        header('WWW-Authenticate: Bearer');
    } elseif ($error->status === 405) {
        header('Allow: GET');
    }
    sendJsonResponse(['error' => $error->getMessage(), 'code' => $error->errorCode], $error->status);
} catch (Throwable $error) {
    error_log(sprintf('LinkMeta: %s in %s:%d', $error::class, basename($error->getFile()), $error->getLine()));
    sendJsonResponse(['error' => 'An internal error occurred.', 'code' => 'internal_error'], 500);
}
