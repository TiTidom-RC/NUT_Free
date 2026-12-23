<?php

/*
 * Faux Jeedom pour le démon, servi par « php -S » : la clé API des tests est acceptée dans l'en-tête X-Api-Key, une autre refusée, comme un GET.
 */
if (($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'CleApiDesTests0000') {
    http_response_code(403);
} elseif ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
}
echo '{"status":"ok"}';
