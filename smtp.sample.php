<?php
// Zkopíruj jako smtp.php (mimo veřejnou složku public, vedle ní). Schránka, ze které odcházejí faktury.
return [
    'host'   => 'smtp.priklad.cz',          // server odchozí pošty
    'port'   => 587,                        // 587 = STARTTLS, 465 = SMTPS
    'secure' => 'tls',                      // 'tls' (STARTTLS), 'ssl' (SMTPS) nebo 'none'
    'user'   => 'fakturace@priklad.cz',
    'pass'   => 'HESLO_SCHRANKY',
    'from'   => 'fakturace@priklad.cz',
];
