<?php
declare(strict_types=1);

/**
 * Carga la etapa de cada caja desde un CSV (columnas: caja, nombre, etapa, observaciones).
 *
 *   php bin/etapas.php docs/datos/etapas-cajas.csv [--simular]
 *
 * Crea las etapas que falten en `periodo` y deja a cada caja del CSV con la etapa indicada. Se puede correr las veces que
 * haga falta. No borra ni crea cajas: las del CSV que no están en la base se informan y se saltean, y una fila sin etapa
 * no toca lo que la caja tenga cargado. Una etapa desconocida corta la carga completa. Queda un proceso con el resumen.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use Aida\Correccion;

const ETAPAS = [ // nombre => [orden, desde, hasta]; “Sobre Aída” no es una etapa, es la biografía (cliente, 27/11/2026)
    'Inicios' => [1, 1963, 1976],
    'Exilio' => [2, 1976, 1979],
    'Regreso' => [3, 1979, 2013],
    'Caos Creativo' => [4, 1963, 2009],
];

$args = array_slice($argv, 1);
$simular = in_array('--simular', $args, true);
$rutas = array_values(array_diff($args, ['--simular']));
if (count($rutas) !== 1 || !is_readable($rutas[0])) {
    fwrite(STDERR, "Uso: php bin/etapas.php archivo.csv [--simular]\n");
    exit(1);
}

$f = fopen($rutas[0], 'r');
fgetcsv($f, null, ',', '"', '');
$pedido = [];
$sinEtapa = [];
while (($fila = fgetcsv($f, null, ',', '"', '')) !== false) {
    $numero = (int)($fila[0] ?? 0);
    $etapa = trim((string)($fila[2] ?? ''));
    if ($numero < 1) {
        continue;
    }
    if ($etapa === '') {
        $sinEtapa[] = $numero;
    } elseif (!isset(ETAPAS[$etapa]) || isset($pedido[$numero])) {
        fwrite(STDERR, "Caja $numero: " . (isset($pedido[$numero]) ? 'está repetida' : "etapa desconocida “{$etapa}”") . ". No se cargó nada.\n");
        exit(1);
    } else {
        $pedido[$numero] = $etapa;
    }
}
fclose($f);

$db = aida_db();
$db->beginTransaction();
try {
    $ids = [];
    $alta = $db->prepare('INSERT INTO periodo (nombre, orden, anio_desde, anio_hasta) VALUES (?,?,?,?)');
    $busca = $db->prepare('SELECT id FROM periodo WHERE nombre = ?');
    foreach (ETAPAS as $nombre => $datos) {
        $busca->execute([$nombre]);
        $id = $busca->fetchColumn();
        if ($id === false) {
            $alta->execute([$nombre, ...$datos]);
            $id = $db->lastInsertId();
        }
        $ids[$nombre] = (int)$id;
    }
    $cajas = $db->query('SELECT numero, id FROM caja WHERE eliminado_en IS NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
    $lee = $db->prepare('SELECT periodo_id FROM caja_periodo WHERE caja_id = ? ORDER BY periodo_id');
    $quita = $db->prepare('DELETE FROM caja_periodo WHERE caja_id = ?');
    $pone = $db->prepare('INSERT INTO caja_periodo (caja_id, periodo_id) VALUES (?,?)');
    $cambios = 0;
    $faltan = [];
    foreach ($pedido as $numero => $etapa) {
        if (!isset($cajas[$numero])) {
            $faltan[] = $numero;
            continue;
        }
        $lee->execute([$cajas[$numero]]);
        if (array_map('intval', $lee->fetchAll(PDO::FETCH_COLUMN)) === [$ids[$etapa]]) {
            continue;
        }
        $quita->execute([$cajas[$numero]]);
        $pone->execute([$cajas[$numero], $ids[$etapa]]);
        $cambios++;
    }
    if ($cambios) {
        $cor = new Correccion($db);
        $cor->cerrarProceso($cor->abrirProceso('Etapas de las cajas (bin/etapas.php)'),
            array_filter(['cajas con etapa cargada' => $cambios, 'cajas del CSV que no están en la base' => count($faltan)]));
    }
    $simular ? $db->rollBack() : $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
echo ($simular ? 'SIMULACIÓN (no se guardó nada). ' : '') . "$cambios cajas con etapa cargada."
   . ($faltan ? ' No están en la base: ' . implode(', ', $faltan) . '.' : '')
   . ($sinEtapa ? ' Sin etapa en el CSV: ' . implode(', ', $sinEtapa) . '.' : '') . "\n";
