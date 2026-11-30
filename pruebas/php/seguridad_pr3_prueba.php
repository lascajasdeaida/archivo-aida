<?php
declare(strict_types=1);

/**
 * Regresión de los cuatro casos de la revisión de Omar del PR #3 (30/11/2026):
 *   1. un 1 numérico en PRIVADO no puede quedar público;
 *   2. un cambio de correo no puede cruzarse con la emisión de un enlace al destinatario anterior;
 *   3. los límites por IP (y de ingreso) no se superan con pedidos simultáneos;
 *   4. un borrador que nunca se publicó y se da de baja responde 404, no 410.
 */

use Aida\Archivos\Disco;
use Aida\Correccion;
use Aida\Historial;
use Aida\Importador;
use Aida\Intentos;
use Aida\Reporte;
use Aida\Sitio;
use Aida\Texto;
use Aida\Usuarios;

// ---------------------------------------------------------------------
// 1 · PRIVADO numérico
// ---------------------------------------------------------------------

/** @return array{0:string,1:?string} */
function pr3_resolverAcceso(mixed $privado, mixed $nivel = null): array
{
    $imp = new Importador(Pruebas::db());
    $ref = new \ReflectionClass($imp);
    $ref->getProperty('rep')->setValue($imp, Reporte::iniciar('importacion', 'prueba', true));
    $m = $ref->getMethod('resolverAcceso');
    return $m->invoke($imp, 1, 1, ['privado' => $privado, 'nivel_acceso' => $nivel]);
}

function prueba_privado_numerico_1_no_queda_publico(): void
{
    Pruebas::igual('restringido', pr3_resolverAcceso(1)[0], 'PRIVADO = 1 (int)');
    Pruebas::igual('restringido', pr3_resolverAcceso(1.0)[0], 'PRIVADO = 1.0 (float)');
    Pruebas::igual('restringido', pr3_resolverAcceso('1')[0], 'PRIVADO = "1" (texto)');
    Pruebas::igual('1', pr3_resolverAcceso(1)[1], 'valor crudo guardado de PRIVADO = 1');
}

function prueba_privado_numerico_otros_valores(): void
{
    Pruebas::igual('publico', pr3_resolverAcceso(0)[0], 'PRIVADO = 0');
    Pruebas::igual('publico', pr3_resolverAcceso(null)[0], 'PRIVADO vacío');
    Pruebas::igual('restringido', pr3_resolverAcceso(true)[0], 'PRIVADO = VERDADERO (booleano)');
    Pruebas::igual('publico', pr3_resolverAcceso(false)[0], 'PRIVADO = FALSO (booleano)');
    Pruebas::igual('a_revisar', pr3_resolverAcceso(2)[0], 'PRIVADO = 2: número desconocido');
    Pruebas::igual('a_revisar', pr3_resolverAcceso(1.5)[0], 'PRIVADO = 1,5: número desconocido');
    Pruebas::igual('restringido', pr3_resolverAcceso(0, 'Restringido')[0], 'Nivel de acceso tiene prioridad');
}

function prueba_privado_numerico_marca_y_correccion(): void
{
    Pruebas::verdadero(Texto::marcaPrivada('1'), 'marcaPrivada("1")');
    Pruebas::verdadero(Texto::marcaPrivada(1), 'marcaPrivada(1)');
    Pruebas::verdadero(Texto::marcaPrivada(1.0), 'marcaPrivada(1.0)');
    Pruebas::verdadero(!Texto::marcaPrivada(0), 'marcaPrivada(0)');
    Pruebas::verdadero(!Texto::marcaPrivada(null), 'marcaPrivada(null)');
    Pruebas::igual('restringido', Correccion::acceso('1'), 'corrección masiva con 1');
    Pruebas::igual('publico', Correccion::acceso('0'), 'corrección masiva con 0');
}

// ---------------------------------------------------------------------
// 2 · Cambio de correo y emisión de enlaces
// ---------------------------------------------------------------------

function pr3_usuario(Usuarios $us, string $email): int
{
    return $us->crear(['email' => $email, 'nombre' => 'Prueba', 'rol' => 'editor', 'activo' => 1]);
}

function prueba_enlace_normal_sigue_valiendo(): void
{
    $us = new Usuarios(Pruebas::db());
    $id = pr3_usuario($us, 'ana@ejemplo.com');
    $valor = $us->crearEnlace($id, 'restablecer', 'ana@ejemplo.com');
    Pruebas::verdadero($valor !== null, 'se emite el enlace');
    Pruebas::verdadero($us->enlaceVigente($valor) !== null, 'el enlace vale');
}

/**
 * «Olvidé mi contraseña» lee el usuario con el correo anterior; un administrador cambia el correo (y anula los
 * pendientes) antes de que se cree el enlace. El enlace no se emite.
 */
function prueba_enlace_no_se_emite_si_el_correo_cambio(): void
{
    $us = new Usuarios(Pruebas::db());
    $id = pr3_usuario($us, 'viejo@ejemplo.com');
    $leido = $us->porEmail('viejo@ejemplo.com');
    $us->actualizar($id, ['email' => 'nuevo@ejemplo.com', 'nombre' => 'Prueba', 'rol' => 'editor', 'activo' => 1]);
    $valor = $us->crearEnlace($id, 'restablecer', (string)$leido['email']);
    Pruebas::igual(null, $valor, 'enlace para el correo anterior');
    $n = (int)Pruebas::db()->query("SELECT COUNT(*) FROM usuario_token WHERE usado_en IS NULL")->fetchColumn();
    Pruebas::igual(0, $n, 'enlaces pendientes');
}

/** Orden inverso: el enlace se emite al correo anterior y después cambia el correo. Ese enlace ya no vale. */
function prueba_enlace_al_correo_anterior_no_vale(): void
{
    $us = new Usuarios(Pruebas::db());
    $id = pr3_usuario($us, 'viejo@ejemplo.com');
    $valor = $us->crearEnlace($id, 'restablecer', 'viejo@ejemplo.com');
    // Simula el peor caso: el cambio de correo no llega a anular el enlace (lo corre otro proceso sin anular)
    Pruebas::db()->prepare('UPDATE usuario SET email = ? WHERE id = ?')->execute(['nuevo@ejemplo.com', $id]);
    Pruebas::igual(null, $us->enlaceVigente($valor), 'enlace mandado al correo anterior');
    Pruebas::verdadero(!$us->usarEnlace($valor, 'una-clave-larga-123'), 'no permite fijar la contraseña');
}

/** Enlaces pendientes de antes de la migración 011 (sin correo) no valen. */
function prueba_enlace_sin_correo_no_vale(): void
{
    $us = new Usuarios(Pruebas::db());
    $id = pr3_usuario($us, 'ana@ejemplo.com');
    $valor = $us->crearEnlace($id, 'alta', 'ana@ejemplo.com');
    Pruebas::db()->exec('UPDATE usuario_token SET email = NULL');
    Pruebas::igual(null, $us->enlaceVigente($valor), 'enlace sin correo');
}

// ---------------------------------------------------------------------
// 3 · Límites con pedidos simultáneos
// ---------------------------------------------------------------------

/**
 * Lanza $n procesos que arrancan a la vez y corren $fn con su propia conexión. Devuelve cuántos devolvieron true.
 * @param callable(\PDO):bool $fn
 */
function pr3_simultaneos(int $n, callable $fn): int
{
    if (!function_exists('pcntl_fork')) {
        throw new \RuntimeException('Esta prueba necesita la extensión pcntl (php-cli en Linux o macOS).');
    }
    Pruebas::soltar(); // los hijos no heredan la conexión del proceso principal
    $largada = microtime(true) + 0.5;
    $hijos = [];
    for ($i = 0; $i < $n; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                $db = Pruebas::conectar();
                $db->query('SELECT 1');
                time_nanosleep(0, max(0, (int)(($largada - microtime(true)) * 1e9)));
                $ok = $fn($db);
            } catch (\Throwable $t) {
                fwrite(STDERR, '        (proceso hijo) ' . $t->getMessage() . "\n");
                $ok = false;
            }
            exit($ok ? 0 : 1);
        }
        $hijos[] = $pid;
    }
    $pasaron = 0;
    foreach ($hijos as $pid) {
        pcntl_waitpid($pid, $estado);
        if (pcntl_wifexited($estado) && pcntl_wexitstatus($estado) === 0) {
            $pasaron++;
        }
    }
    return $pasaron;
}

function prueba_limite_por_ip_con_pedidos_simultaneos(): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    for ($vuelta = 0; $vuelta < 3; $vuelta++) {
        Pruebas::db()->exec('DELETE FROM intento');
        $pasaron = pr3_simultaneos(20, fn(\PDO $db) => !(new Intentos($db))->excedeIp('muestra_ip', 5, 60));
        Pruebas::verdadero($pasaron <= 5, "pasaron $pasaron de 20 pedidos simultáneos con un límite de 5");
        $n = (int)Pruebas::db()->query("SELECT COUNT(*) FROM intento WHERE tipo = 'muestra_ip'")->fetchColumn();
        Pruebas::igual($pasaron, $n, 'quedan contados solo los pedidos que pasaron');
    }
}

function prueba_limite_por_ip_secuencial(): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.8';
    $i = new Intentos(Pruebas::db());
    for ($k = 1; $k <= 5; $k++) {
        Pruebas::verdadero(!$i->excedeIp('olvide_ip', 5, 60), "pedido $k pasa");
    }
    Pruebas::verdadero($i->excedeIp('olvide_ip', 5, 60), 'el sexto no pasa');
    Pruebas::verdadero($i->excedeIp('olvide_ip', 5, 60), 'el séptimo tampoco');
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    Pruebas::verdadero(!$i->excedeIp('olvide_ip', 5, 60), 'otra IP sí pasa');
}

function prueba_ingreso_con_intentos_simultaneos(): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    $pasaron = pr3_simultaneos(20, fn(\PDO $db) => (new Intentos($db))->reservarLogin('ana@ejemplo.com') !== null);
    Pruebas::verdadero($pasaron <= 5, "se probaron $pasaron contraseñas a la vez con un límite de 5 por correo");
}

function prueba_ingreso_correcto_no_cuenta(): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.11';
    $i = new Intentos(Pruebas::db());
    for ($k = 1; $k <= 4; $k++) {
        Pruebas::verdadero($i->reservarLogin('ana@ejemplo.com') !== null, "fallido $k");
    }
    $r = $i->reservarLogin('ana@ejemplo.com');
    Pruebas::verdadero($r !== null, 'quinto intento');
    $i->loginCorrecto($r);
    $n = (int)Pruebas::db()->query('SELECT COUNT(*) FROM intento')->fetchColumn();
    Pruebas::igual(4, $n, 'el ingreso correcto limpia el correo y no suma a la IP (quedan los 4 fallidos de la IP)');
    Pruebas::verdadero($i->reservarLogin('ana@ejemplo.com') !== null, 'después de ingresar bien, el correo arranca de cero');
}

// ---------------------------------------------------------------------
// 4 · 404 / 410
// ---------------------------------------------------------------------

/** Caja 1 publicada y un registro C1R1 creado por el backoffice con el valor de publicado indicado. */
function pr3_registro(int $publicado): array
{
    $db = Pruebas::db();
    $db->exec("INSERT INTO caja (numero, nombre, publicada) VALUES (1, 'Caja de prueba', 1)");
    $cajaId = (int)$db->lastInsertId();
    $h = new Historial($db);
    $id = $h->crear('registro', ['caja_id' => $cajaId, 'numero' => 1, 'codigo' => 'C1R1', 'titulo' => 'Prueba',
                                 'acceso' => 'publico', 'publicado' => $publicado]);
    return [$h, $id, new Sitio($db, false, new Disco(sys_get_temp_dir()))];
}

function prueba_borrador_dado_de_baja_responde_404(): void
{
    [$h, $id, $sitio] = pr3_registro(0);
    Pruebas::igual('oculto', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'borrador');
    $h->darDeBaja('registro', $id);
    Pruebas::igual('oculto', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'borrador dado de baja (404)');
}

function prueba_borrador_despublicado_de_nuevo_responde_404(): void
{
    [$h, $id, $sitio] = pr3_registro(0);
    $h->actualizar('registro', $id, ['titulo' => 'Otro título']);
    $h->actualizar('registro', $id, ['publicado' => 0]);
    Pruebas::igual('oculto', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'borrador nunca publicado');
}

function prueba_publicado_dado_de_baja_responde_410(): void
{
    [$h, $id, $sitio] = pr3_registro(1);
    Pruebas::igual('visible', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'publicado');
    $h->darDeBaja('registro', $id);
    Pruebas::igual('retirado', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'publicado y dado de baja (410)');
}

function prueba_borrador_publicado_y_despublicado_responde_410(): void
{
    [$h, $id, $sitio] = pr3_registro(0);
    $h->actualizar('registro', $id, ['publicado' => 1]);
    $h->actualizar('registro', $id, ['publicado' => 0]);
    Pruebas::igual('retirado', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'estuvo publicado y se despublicó (410)');
}

function prueba_importado_dado_de_baja_responde_410(): void
{
    // Las altas de la importación no anotan «publicado»: nacen con el valor por defecto (publicado)
    $db = Pruebas::db();
    $db->exec("INSERT INTO caja (numero, nombre, publicada) VALUES (1, 'Caja de prueba', 1)");
    $db->exec("INSERT INTO registro (caja_id, numero, codigo, origen, titulo, acceso) VALUES (LAST_INSERT_ID(), 1, 'C1R1', 'excel', 'Prueba', 'publico')");
    $id = (int)$db->lastInsertId();
    $h = new Historial($db, null, 'importacion');
    $h->registrar('registro', $id, 'alta', [], ['codigo' => 'C1R1', 'titulo' => 'Prueba', 'acceso' => 'publico']);
    (new Historial($db))->darDeBaja('registro', $id);
    $sitio = new Sitio($db, false, new Disco(sys_get_temp_dir()));
    Pruebas::igual('retirado', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'importado y dado de baja (410)');
}
