<?php
declare(strict_types=1);

/**
 * Pruebas de regresión en PHP, sin dependencias. Usan una base MySQL/MariaDB **vacía y exclusiva para pruebas**:
 * la recrean desde db/schema.sql en cada corrida.
 *
 *   AIDA_PRUEBAS_DB=aida_pruebas AIDA_PRUEBAS_USER=aida AIDA_PRUEBAS_PASS=... php pruebas/php/correr.php
 *
 * Variables: AIDA_PRUEBAS_HOST (127.0.0.1), AIDA_PRUEBAS_PORT (3306), AIDA_PRUEBAS_DB, AIDA_PRUEBAS_USER, AIDA_PRUEBAS_PASS.
 * Por seguridad, el nombre de la base tiene que contener «prueba» o «test». No lee config/config.php.
 * Corre todos los archivos pruebas/php/*_prueba.php (cada uno define funciones prueba_*).
 */

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require __DIR__ . '/base.php';

$archivos = glob(__DIR__ . '/*_prueba.php') ?: [];
foreach ($archivos as $f) {
    require $f;
}

$fallas = 0;
$total = 0;
foreach (get_defined_functions()['user'] as $fn) {
    if (!str_starts_with($fn, 'prueba_')) {
        continue;
    }
    $total++;
    Pruebas::recrearBase();
    try {
        $fn();
        echo "  ok    $fn\n";
    } catch (\Throwable $t) {
        $fallas++;
        echo "  FALLA $fn\n        " . $t->getMessage() . "\n";
    }
}
echo "\n$total pruebas, " . ($total - $fallas) . " ok, $fallas con falla\n";
exit($fallas ? 1 : 0);
