<?php
declare(strict_types=1);

/**
 * Regresión de los cuatro casos de la revisión de Omar del PR #3 (30/11/2026):
 *   1. un 1 numérico en PRIVADO no puede quedar público;
 *   2. un cambio de correo no puede cruzarse con la emisión de un enlace al destinatario anterior;
 *   3. los límites por IP (y de ingreso) no se superan con pedidos simultáneos;
 *   4. un borrador que nunca se publicó y se da de baja responde 404, no 410.
 * Tercera revisión (01/12/2026):
 *   5. el cambio de perfil y la revocación de sesiones y enlaces van en una sola transacción;
 *   6. una ficha retirada mientras su caja estaba sin publicar responde 404 aunque la caja se publique después;
 *   7. en las pruebas de concurrencia, un error de un proceso hijo falla la prueba.
 * Cuarta revisión (01/12/2026):
 *   8. una baja y la publicación de la caja simultáneas no quedan invertidas en el historial (404, no 410);
 *   9. un cambio de perfil y un restablecimiento de contraseña simultáneos no se traban entre sí.
 * Quinta revisión (02/12/2026):
 *  10. la corrección por planilla valida la vista previa contra la base vigente al conseguir el bloqueo de sus cajas.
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
// 5 · Perfil, sesiones y enlaces en una sola transacción
// ---------------------------------------------------------------------

/** Hace fallar a la base en el medio de la operación con un disparador. */
function pr3_falla_en(string $tabla, string $momento): void
{
    Pruebas::db()->exec("CREATE TRIGGER prueba_falla BEFORE $momento ON $tabla FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'falla simulada'");
}

/** @return array{rol:string, sesion_version:int, pendientes:int} */
function pr3_estado_usuario(int $id): array
{
    $db = Pruebas::db();
    $u = $db->query("SELECT rol, sesion_version FROM usuario WHERE id = $id")->fetch();
    $p = (int)$db->query("SELECT COUNT(*) FROM usuario_token WHERE usuario_id = $id AND usado_en IS NULL")->fetchColumn();
    return ['rol' => $u['rol'], 'sesion_version' => (int)$u['sesion_version'], 'pendientes' => $p];
}

function prueba_cambio_de_perfil_falla_al_anular_enlaces_no_deja_nada_a_medias(): void
{
    $us = new Usuarios(Pruebas::db());
    $id = $us->crear(['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'admin', 'activo' => 1]);
    $us->crearEnlace($id, 'alta', 'ana@ejemplo.com');
    $antes = pr3_estado_usuario($id);
    pr3_falla_en('usuario_token', 'UPDATE'); // falla después de cambiar el rol, antes de cerrar las sesiones
    $fallo = false;
    try {
        $us->actualizar($id, ['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'data_entry', 'activo' => 1]);
    } catch (\PDOException) {
        $fallo = true;
    }
    Pruebas::verdadero($fallo, 'la falla simulada se propaga');
    Pruebas::igual($antes, pr3_estado_usuario($id), 'rol, sesiones y enlaces quedan como estaban');
    Pruebas::verdadero(!Pruebas::db()->inTransaction(), 'no queda una transacción abierta');
}

function prueba_cambio_de_perfil_falla_en_el_historial_no_deja_nada_a_medias(): void
{
    $us = new Usuarios(Pruebas::db());
    $id = $us->crear(['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'admin', 'activo' => 1]);
    $us->crearEnlace($id, 'alta', 'ana@ejemplo.com');
    $antes = pr3_estado_usuario($id);
    pr3_falla_en('auditoria', 'INSERT'); // falla al final, después de anular enlaces y cerrar sesiones
    try {
        $us->actualizar($id, ['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'editor', 'activo' => 1]);
    } catch (\PDOException) {
    }
    Pruebas::igual($antes, pr3_estado_usuario($id), 'rol, sesiones y enlaces quedan como estaban');
}

function prueba_cambio_de_perfil_completo(): void
{
    $us = new Usuarios(Pruebas::db());
    $id = $us->crear(['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'admin', 'activo' => 1]);
    $us->crearEnlace($id, 'alta', 'ana@ejemplo.com');
    $antes = pr3_estado_usuario($id);
    $us->actualizar($id, ['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'editor', 'activo' => 1]);
    Pruebas::igual(['rol' => 'editor', 'sesion_version' => $antes['sesion_version'] + 1, 'pendientes' => 0],
        pr3_estado_usuario($id), 'rol nuevo, sesiones cerradas y enlaces anulados');
}

function prueba_cambio_de_clave_en_una_transaccion(): void
{
    $us = new Usuarios(Pruebas::db());
    $id = $us->crear(['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'admin', 'activo' => 1]);
    $us->crearEnlace($id, 'alta', 'ana@ejemplo.com');
    $hash = Pruebas::db()->query("SELECT password_hash FROM usuario WHERE id = $id")->fetchColumn();
    $antes = pr3_estado_usuario($id);
    pr3_falla_en('auditoria', 'INSERT');
    try {
        $us->cambiarClave($id, 'una-clave-larga-123');
    } catch (\PDOException) {
    }
    Pruebas::igual($antes, pr3_estado_usuario($id), 'sesiones y enlaces quedan como estaban');
    Pruebas::igual($hash, Pruebas::db()->query("SELECT password_hash FROM usuario WHERE id = $id")->fetchColumn(), 'la clave no cambia');
}

/**
 * Un restablecimiento de contraseña con el enlace y un cambio de perfil al mismo tiempo. Un disparador demora la
 * marca del enlace como usado para que las dos operaciones se crucen: antes, una tomaba el enlace y después el
 * usuario, y la otra al revés, y la base abortaba una por bloqueo mutuo.
 */
function prueba_restablecimiento_y_cambio_de_perfil_simultaneos_no_se_traban(): void
{
    $db = Pruebas::db();
    $us = new Usuarios($db);
    $id = $us->crear(['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'admin', 'activo' => 1]);
    $valor = $us->crearEnlace($id, 'restablecer', 'ana@ejemplo.com');
    $db->exec('CREATE TRIGGER prueba_demora BEFORE UPDATE ON usuario_token FOR EACH ROW SET @demora = SLEEP(1)');
    [$restablecio, $cambio] = pr3_en_paralelo([
        [0.0, fn(\PDO $db): bool => (new Usuarios($db))->usarEnlace($valor, 'una-clave-larga-123')],
        [0.3, function (\PDO $db) use ($id): bool {
            (new Usuarios($db))->actualizar($id, ['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'editor', 'activo' => 1]);
            return true;
        }],
    ]);
    Pruebas::verdadero($restablecio, 'el restablecimiento se completó');
    Pruebas::verdadero($cambio, 'el cambio de perfil se completó');
    Pruebas::igual('editor', Pruebas::db()->query("SELECT rol FROM usuario WHERE id = $id")->fetchColumn(), 'rol nuevo');
    Pruebas::verdadero(password_verify('una-clave-larga-123', (string)Pruebas::db()->query("SELECT password_hash FROM usuario WHERE id = $id")->fetchColumn()),
        'contraseña nueva');
}

/** Si el cambio de perfil llega primero, anula el enlace: el restablecimiento espera y lo encuentra anulado. */
function prueba_cambio_de_perfil_antes_que_el_restablecimiento_anula_el_enlace(): void
{
    $db = Pruebas::db();
    $us = new Usuarios($db);
    $id = $us->crear(['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'admin', 'activo' => 1]);
    $valor = $us->crearEnlace($id, 'restablecer', 'ana@ejemplo.com');
    $db->exec('CREATE TRIGGER prueba_demora BEFORE UPDATE ON usuario_token FOR EACH ROW SET @demora = SLEEP(1)');
    [$cambio, $restablecio] = pr3_en_paralelo([
        [0.0, function (\PDO $db) use ($id): bool {
            (new Usuarios($db))->actualizar($id, ['email' => 'ana@ejemplo.com', 'nombre' => 'Ana', 'rol' => 'editor', 'activo' => 1]);
            return true;
        }],
        [0.3, fn(\PDO $db): bool => (new Usuarios($db))->usarEnlace($valor, 'una-clave-larga-123')],
    ]);
    Pruebas::verdadero($cambio, 'el cambio de perfil se completó');
    Pruebas::verdadero(!$restablecio, 'el enlace ya estaba anulado: no cambia la contraseña');
}

// ---------------------------------------------------------------------
// 3 · Límites con pedidos simultáneos
// ---------------------------------------------------------------------

/**
 * Lanza $n procesos que arrancan a la vez y corren $fn con su propia conexión. Devuelve cuántos devolvieron true.
 * Si algún proceso falla (excepción, error fatal o señal), la prueba falla: no cuenta como un rechazo por cupo.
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
        if ($pid === -1) {
            throw new \RuntimeException('No se pudo lanzar el proceso hijo.');
        }
        if ($pid === 0) {
            // 0 = pasó, 1 = rechazado por cupo, 2 = error
            try {
                $db = Pruebas::conectar();
                $db->query('SELECT 1');
                time_nanosleep(0, max(0, (int)(($largada - microtime(true)) * 1e9)));
                $codigo = $fn($db) ? 0 : 1;
            } catch (\Throwable $t) {
                fwrite(STDERR, '        (proceso hijo) ' . $t->getMessage() . "\n");
                $codigo = 2;
            }
            exit($codigo);
        }
        $hijos[] = $pid;
    }
    $pasaron = 0;
    $errores = 0;
    foreach ($hijos as $pid) {
        pcntl_waitpid($pid, $estado);
        $codigo = pcntl_wifexited($estado) ? pcntl_wexitstatus($estado) : -1;
        match ($codigo) {
            0 => $pasaron++,
            1 => null,
            default => $errores++,
        };
    }
    if ($errores) {
        throw new \RuntimeException("$errores de $n procesos terminaron con error (ver arriba): la prueba no es válida");
    }
    return $pasaron;
}

/**
 * Lanza un proceso por operación; cada uno arranca $demora segundos después de la largada, con su propia conexión.
 * Devuelve lo que devolvió cada operación. Si alguna termina con error (por ejemplo, abortada por un bloqueo mutuo),
 * la prueba falla con el mensaje.
 * @param list<array{0:float, 1:callable(\PDO):bool}> $ops
 * @return list<bool>
 */
function pr3_en_paralelo(array $ops): array
{
    Pruebas::soltar();
    $salida = tempnam(sys_get_temp_dir(), 'aida');
    $largada = microtime(true) + 0.5;
    $hijos = [];
    foreach ($ops as $i => [$demora, $fn]) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('No se pudo lanzar el proceso hijo.');
        }
        if ($pid === 0) {
            try {
                $db = Pruebas::conectar();
                $db->query('SELECT 1');
                $espera = $largada + $demora - microtime(true);
                if ($espera > 0) {
                    usleep((int)($espera * 1e6));
                }
                $codigo = $fn($db) ? 0 : 1;
            } catch (\Throwable $t) {
                file_put_contents($salida, "operación $i: " . $t->getMessage() . "\n", FILE_APPEND | LOCK_EX);
                $codigo = 2;
            }
            exit($codigo);
        }
        $hijos[$i] = $pid;
    }
    $res = [];
    foreach ($hijos as $i => $pid) {
        pcntl_waitpid($pid, $estado);
        $res[$i] = pcntl_wifexited($estado) ? pcntl_wexitstatus($estado) : -1;
    }
    $errores = trim((string)file_get_contents($salida));
    unlink($salida);
    if ($errores !== '' || in_array(-1, $res, true)) {
        throw new \RuntimeException('Terminó con error: ' . ($errores ?: 'salida anormal de un proceso'));
    }
    ksort($res);
    return array_map(fn(int $c): bool => $c === 0, array_values($res));
}

/** La ayuda de concurrencia no confunde un error de un proceso con un rechazo por cupo. */
function prueba_concurrencia_un_error_falla_la_prueba(): void
{
    $fallo = null;
    try {
        pr3_simultaneos(3, function (\PDO $db): bool {
            throw new \RuntimeException('error simulado');
        });
    } catch (\RuntimeException $e) {
        $fallo = $e->getMessage();
    }
    Pruebas::verdadero($fallo !== null && str_contains($fallo, '3 de 3'), 'un error en los procesos hijos tiene que fallar la prueba');
    Pruebas::igual(3, pr3_simultaneos(3, fn(\PDO $db): bool => true), 'los procesos sin error se cuentan normalmente');
    Pruebas::igual(0, pr3_simultaneos(3, fn(\PDO $db): bool => false), 'los rechazos no son errores');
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

/** Ficha publicada en una caja todavía sin publicar; se da de baja y después se publica la caja: nunca fue visible. */
function prueba_retirada_con_caja_sin_publicar_responde_404(): void
{
    $db = Pruebas::db();
    $h = new Historial($db);
    $cajaId = $h->crear('caja', ['numero' => 1, 'nombre' => 'Caja de prueba']); // nace sin publicar
    $id = $h->crear('registro', ['caja_id' => $cajaId, 'numero' => 1, 'codigo' => 'C1R1', 'titulo' => 'Prueba',
                                 'acceso' => 'publico', 'publicado' => 1]);
    $h->darDeBaja('registro', $id);
    $h->actualizar('caja', $cajaId, ['publicada' => 1], false);
    $sitio = new Sitio($db, false, new Disco(sys_get_temp_dir()));
    Pruebas::igual('oculto', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'dada de baja con la caja sin publicar (404)');
}

/** Lo mismo, despublicándola en vez de darla de baja. */
function prueba_despublicada_con_caja_sin_publicar_responde_404(): void
{
    $db = Pruebas::db();
    $h = new Historial($db);
    $cajaId = $h->crear('caja', ['numero' => 1, 'nombre' => 'Caja de prueba']);
    $id = $h->crear('registro', ['caja_id' => $cajaId, 'numero' => 1, 'codigo' => 'C1R1', 'titulo' => 'Prueba',
                                 'acceso' => 'publico', 'publicado' => 1]);
    $h->actualizar('registro', $id, ['publicado' => 0]);
    $h->actualizar('caja', $cajaId, ['publicada' => 1], false);
    $sitio = new Sitio($db, false, new Disco(sys_get_temp_dir()));
    Pruebas::igual('oculto', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'despublicada con la caja sin publicar (404)');
}

/** Caja publicada, ficha visible; la caja se despublica, la ficha se da de baja y la caja vuelve a publicarse: sí fue visible. */
function prueba_retirada_que_fue_visible_antes_de_despublicar_la_caja_responde_410(): void
{
    $db = Pruebas::db();
    $h = new Historial($db);
    $cajaId = $h->crear('caja', ['numero' => 1, 'nombre' => 'Caja de prueba', 'publicada' => 1]);
    $id = $h->crear('registro', ['caja_id' => $cajaId, 'numero' => 1, 'codigo' => 'C1R1', 'titulo' => 'Prueba',
                                 'acceso' => 'publico', 'publicado' => 1]);
    $h->actualizar('caja', $cajaId, ['publicada' => 0], false);
    $h->darDeBaja('registro', $id);
    $h->actualizar('caja', $cajaId, ['publicada' => 1], false);
    $sitio = new Sitio($db, false, new Disco(sys_get_temp_dir()));
    Pruebas::igual('retirado', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'fue visible y se retiró (410)');
}

/** Caja sin historial (anterior al historial) que estaba sin publicar cuando se retiró la ficha. */
function prueba_retirada_con_caja_sin_historial_sin_publicar_responde_404(): void
{
    $db = Pruebas::db();
    $db->exec("INSERT INTO caja (numero, nombre, publicada) VALUES (1, 'Caja de prueba', 0)");
    $cajaId = (int)$db->lastInsertId();
    $h = new Historial($db);
    $id = $h->crear('registro', ['caja_id' => $cajaId, 'numero' => 1, 'codigo' => 'C1R1', 'titulo' => 'Prueba',
                                 'acceso' => 'publico', 'publicado' => 1]);
    $h->darDeBaja('registro', $id);
    $h->actualizar('caja', $cajaId, ['publicada' => 1], false);
    $sitio = new Sitio($db, false, new Disco(sys_get_temp_dir()));
    Pruebas::igual('oculto', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'la caja arranca sin publicar según su primer cambio (404)');
}

/**
 * Baja de una ficha y publicación de su caja al mismo tiempo. Un disparador demora el historial de la baja: antes,
 * la publicación de la caja quedaba anotada primero aunque ocurrió después, y la ficha parecía haber sido visible.
 */
function prueba_baja_y_publicacion_de_caja_simultaneas_responde_404(): void
{
    $db = Pruebas::db();
    $h = new Historial($db);
    $cajaId = $h->crear('caja', ['numero' => 1, 'nombre' => 'Caja de prueba']); // sin publicar
    $id = $h->crear('registro', ['caja_id' => $cajaId, 'numero' => 1, 'codigo' => 'C1R1', 'titulo' => 'Prueba',
                                 'acceso' => 'publico', 'publicado' => 1]);
    $db->exec("CREATE TRIGGER prueba_demora BEFORE INSERT ON auditoria FOR EACH ROW
        SET @demora = IF(NEW.entidad = 'registro' AND NEW.accion = 'baja', SLEEP(1), 0)");
    $res = pr3_en_paralelo([
        [0.0, fn(\PDO $db): bool => (new Historial($db))->darDeBaja('registro', $id) !== null],
        [0.3, fn(\PDO $db): bool => (new Historial($db))->actualizar('caja', $cajaId, ['publicada' => 1], false) !== null],
    ]);
    Pruebas::igual([true, true], $res, 'las dos operaciones se completan');
    $orden = Pruebas::db()->query("SELECT entidad FROM auditoria WHERE accion <> 'alta' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    Pruebas::igual(['registro', 'caja'], $orden, 'el historial respeta el orden real (baja y después publicación)');
    $sitio = new Sitio(Pruebas::db(), false, new Disco(sys_get_temp_dir()));
    Pruebas::igual('oculto', $sitio->estadoCodigo('C1R1')['estado'] ?? null, 'nunca fue visible (404)');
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

// ---------------------------------------------------------------------
// 10 · Corrección por planilla y edición simultánea
// ---------------------------------------------------------------------

/** Caja publicada con C1R1 «Original» y la planilla que lo cambia a «Planilla» (sin valor actual de control). */
function pr3_correccion(): array
{
    $db = Pruebas::db();
    $h = new Historial($db);
    $cajaId = $h->crear('caja', ['numero' => 1, 'nombre' => 'Caja de prueba', 'publicada' => 1]);
    $id = $h->crear('registro', ['caja_id' => $cajaId, 'numero' => 1, 'codigo' => 'C1R1', 'titulo' => 'Original',
                                 'acceso' => 'publico', 'publicado' => 1]);
    $filas = [['fila' => 2, 'registro' => 'C1R1', 'columna' => 'Título', 'valor_actual' => null,
               'valor_nuevo' => 'Planilla', 'accion' => '', 'motivo' => '']];
    $plan = (new Correccion($db))->plan($filas);
    Pruebas::igual('aplicar', $plan['filas'][0]['estado'], 'la vista previa propone el cambio');
    return [$id, $filas, $plan['firma']];
}

/** @return list<array{0:mixed,1:mixed}> cambios de título del registro en el historial (sin el alta) */
function pr3_titulos(int $id): array
{
    $st = Pruebas::db()->prepare("SELECT cambios FROM auditoria WHERE entidad = 'registro' AND entidad_id = ? AND accion <> 'alta' ORDER BY id");
    $st->execute([$id]);
    $out = [];
    foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $c) {
        $c = json_decode((string)$c, true) ?: [];
        if (isset($c['titulo'])) {
            $out[] = $c['titulo'];
        }
    }
    return $out;
}

function prueba_correccion_sin_cruces_se_aplica(): void
{
    [$id, $filas, $firma] = pr3_correccion();
    $r = (new Correccion(Pruebas::db()))->aplicar($filas, 'prueba.xlsx', $firma);
    Pruebas::igual(1, $r['registros'], 'registros corregidos');
    Pruebas::igual('Planilla', Pruebas::db()->query("SELECT titulo FROM registro WHERE id = $id")->fetchColumn(), 'título');
    Pruebas::igual([['Original', 'Planilla']], pr3_titulos($id), 'historial');
}

/**
 * Un editor confirma «Editorial» mientras la corrección espera el bloqueo de la caja. La corrección tiene que ver ese
 * cambio al conseguir el bloqueo: avisa que la base cambió, la ficha conserva «Editorial» y el historial anota solo
 * Original → Editorial. El disparador demora el historial del editor (solo en su conexión) para que la corrección
 * llegue mientras él todavía tiene la caja.
 */
function prueba_correccion_con_edicion_simultanea_avisa_que_la_base_cambio(): void
{
    [$id, $filas, $firma] = pr3_correccion();
    Pruebas::db()->exec("CREATE TRIGGER prueba_demora BEFORE INSERT ON auditoria FOR EACH ROW
        SET @demora = IF(@demorar = 1, SLEEP(1), 0)");
    [$edito, $corrigio] = pr3_en_paralelo([
        [0.0, function (\PDO $db) use ($id): bool {
            $db->exec('SET @demorar = 1');
            return (new Historial($db))->actualizar('registro', $id, ['titulo' => 'Editorial']) !== null;
        }],
        [0.3, function (\PDO $db) use ($filas, $firma): bool {
            try {
                (new Correccion($db))->aplicar($filas, 'prueba.xlsx', $firma);
                return true;
            } catch (\RuntimeException $e) {
                if (str_starts_with($e->getMessage(), 'La base cambió')) {
                    return false; // el aviso esperado al operador
                }
                throw $e;
            }
        }],
    ]);
    Pruebas::verdadero($edito, 'la edición se confirmó');
    Pruebas::verdadero(!$corrigio, 'el operador recibe el aviso de que la base cambió');
    Pruebas::igual('Editorial', Pruebas::db()->query("SELECT titulo FROM registro WHERE id = $id")->fetchColumn(), 'la ficha conserva la edición');
    Pruebas::igual([['Original', 'Editorial']], pr3_titulos($id), 'el historial registra solo Original → Editorial');
    Pruebas::igual(0, (int)Pruebas::db()->query("SELECT COUNT(*) FROM proceso WHERE tipo = 'correccion'")->fetchColumn(),
        'no queda un proceso de corrección');
}

function prueba_correccion_no_se_aplica_dentro_de_otra_transaccion(): void
{
    [, $filas, $firma] = pr3_correccion();
    $db = Pruebas::db();
    $db->beginTransaction();
    $fallo = false;
    try {
        (new Correccion($db))->aplicar($filas, 'prueba.xlsx', $firma);
    } catch (\LogicException) {
        $fallo = true;
    } finally {
        $db->rollBack();
    }
    Pruebas::verdadero($fallo, 'una transacción abierta de afuera fijaría una foto vieja de la base');
}
