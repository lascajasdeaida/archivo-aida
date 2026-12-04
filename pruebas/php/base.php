<?php
declare(strict_types=1);

/** Ayudas comunes de las pruebas: conexión a la base de pruebas, recrearla y aserciones. */
final class Pruebas
{
    /** @return array{host:string,port:int,name:string,user:string,pass:string} */
    public static function config(): array
    {
        $name = (string)getenv('AIDA_PRUEBAS_DB');
        if ($name === '' || !preg_match('/prueba|test/i', $name)) {
            fwrite(STDERR, "AIDA_PRUEBAS_DB tiene que nombrar una base exclusiva de pruebas (con «prueba» o «test» en el nombre).\n");
            exit(2);
        }
        return [
            'host' => getenv('AIDA_PRUEBAS_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('AIDA_PRUEBAS_PORT') ?: 3306),
            'name' => $name,
            'user' => (string)getenv('AIDA_PRUEBAS_USER'),
            'pass' => (string)getenv('AIDA_PRUEBAS_PASS'),
        ];
    }

    /** Conexión nueva (cada proceso hijo de las pruebas de concurrencia abre la suya). */
    public static function conectar(): \PDO
    {
        $c = self::config();
        return new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['name']),
            $c['user'], $c['pass'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
    }

    private static ?\PDO $db = null;

    public static function db(): \PDO
    {
        return self::$db ??= self::conectar();
    }

    /** Suelta la conexión compartida: antes de lanzar procesos hijos, que si no la cierran al terminar. */
    public static function soltar(): void
    {
        self::$db = null;
        gc_collect_cycles();
    }

    /** Borra todas las tablas y vuelve a crear el esquema. */
    public static function recrearBase(): void
    {
        $db = self::db();
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(\PDO::FETCH_NUM) as [$t]) {
            $db->exec("DROP TABLE `$t`");
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        $db->exec((string)file_get_contents(dirname(__DIR__, 2) . '/db/schema.sql'));
    }

    public static function igual(mixed $esperado, mixed $obtenido, string $que): void
    {
        if ($esperado !== $obtenido) {
            throw new \RuntimeException("$que: se esperaba " . var_export($esperado, true) . ', dio ' . var_export($obtenido, true));
        }
    }

    public static function verdadero(bool $v, string $que): void
    {
        if (!$v) {
            throw new \RuntimeException($que);
        }
    }
}
