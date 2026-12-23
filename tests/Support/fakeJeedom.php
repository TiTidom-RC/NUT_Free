<?php

/*
 * Faux Jeedom pour le démon, servi par « php -S » : la clé API des tests est acceptée, une autre refusée.
 */
if (($_GET['apikey'] ?? '') !== 'CleApiDesTests0000') {
    http_response_code(403);
}
echo '{"status":"ok"}';
