<?php
declare(strict_types=1);

namespace Aida;

/**
 * Freno de abusos guardado en la base (tabla intento): ingresos fallidos por correo y por IP, «Olvidé mi contraseña»
 * por IP y formulario de la Muestra por IP. Solo se guarda el hash SHA-256 de la clave (correo o IP).
 *
 * Cada intento es una fila nueva (INSERT) y se anota antes de contar, así que pedidos simultáneos no pueden pasar el límite.
 */
final class Intentos
{
    public function __construct(private \PDO $db)
    {
    }

    /** IP del pedido. No se confía en X-Forwarded-For: el servidor atiende directo, sin proxy delante. */
    public static function ip(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '');
    }

    public function registrar(string $tipo, string $valor): int
    {
        $this->db->prepare('INSERT INTO intento (tipo, clave) VALUES (?, ?)')->execute([$tipo, self::hash($valor)]);
        $id = (int)$this->db->lastInsertId();
        if (random_int(1, 50) === 1) {
            $this->db->exec('DELETE FROM intento WHERE creado_en < DATE_SUB(NOW(), INTERVAL 2 DAY)');
        }
        return $id;
    }

    /** Intentos de este tipo y clave en los últimos $minutos. */
    public function contar(string $tipo, string $valor, int $minutos): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM intento WHERE tipo = ? AND clave = ? AND creado_en > DATE_SUB(NOW(), INTERVAL ? MINUTE)');
        $st->execute([$tipo, self::hash($valor), $minutos]);
        return (int)$st->fetchColumn();
    }

    public function limpiar(string $tipo, string $valor): void
    {
        $this->db->prepare('DELETE FROM intento WHERE tipo = ? AND clave = ?')->execute([$tipo, self::hash($valor)]);
    }

    /**
     * Reserva un intento de ingreso para este correo y esta IP, y dice si quedó dentro del límite. Bloqueo progresivo:
     *   por correo: 5 fallidos en 15 min → espera de 15 min; 10 en 1 h → 1 h; 20 en 24 h → 24 h.
     *   por IP:     20 fallidos en 15 min (cualquier cuenta) → espera de 15 min; 50 en 1 h → 1 h.
     *
     * Primero se anota y después se cuenta (incluido el propio intento). Así, aunque lleguen muchos pedidos a la vez,
     * nunca pasan más de los permitidos: el último en contar ve a todos los anteriores. Si excede, se borra lo anotado
     * (el bloqueo no se alarga solo) y devuelve null. Si pasa, devuelve la reserva: con loginCorrecto() se descuenta;
     * si la contraseña falla, el intento ya quedó contado.
     *
     * @return array{email:string, ids:list<int>}|null
     */
    public function reservarLogin(string $email): ?array
    {
        $ip = self::ip();
        $ids = [$this->registrar('login_email', $email), $this->registrar('login_ip', $ip)];
        $bloqueado = $this->contar('login_email', $email, 15) > 5
            || $this->contar('login_email', $email, 60) > 10
            || $this->contar('login_email', $email, 1440) > 20
            || $this->contar('login_ip', $ip, 15) > 20
            || $this->contar('login_ip', $ip, 60) > 50;
        if ($bloqueado) {
            $this->borrar($ids);
            return null;
        }
        return ['email' => $email, 'ids' => $ids];
    }

    /** Ingreso correcto: se limpian los fallidos del correo y no cuenta el intento de la IP. */
    public function loginCorrecto(array $reserva): void
    {
        $this->limpiar('login_email', $reserva['email']);
        $this->borrar($reserva['ids']);
    }

    /**
     * Cuenta un pedido y dice si se pasó del límite ($max en $minutos) para la IP actual.
     * Se anota antes de contar (ver reservarLogin): con pedidos simultáneos nunca pasan más de $max.
     * El pedido que excede no queda contado, para que el bloqueo no se alargue solo.
     */
    public function excedeIp(string $tipo, int $max, int $minutos): bool
    {
        $ip = self::ip();
        $id = $this->registrar($tipo, $ip);
        if ($this->contar($tipo, $ip, $minutos) > $max) {
            $this->borrar([$id]);
            return true;
        }
        return false;
    }

    /** @param list<int> $ids */
    private function borrar(array $ids): void
    {
        if ($ids) {
            $this->db->prepare('DELETE FROM intento WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
        }
    }

    private static function hash(string $valor): string
    {
        return hash('sha256', mb_strtolower(trim($valor)));
    }
}
