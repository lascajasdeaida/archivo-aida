<?php
declare(strict_types=1);

namespace Aida;

/**
 * Historial de cambios reversible.
 *
 * Todo cambio sobre cajas y registros (backoffice o importación) se guarda en `auditoria`
 * con el valor anterior y el nuevo de cada campo. Con eso se puede:
 *   - deshacer un cambio puntual            → revertir($idCambio)
 *   - deshacer todo lo que hizo una corrida → revertirProceso($idProceso)
 *
 * Deshacer también queda registrado (accion = 'reversion'), así que una reversión se puede volver a revertir.
 * Si el campo cambió de nuevo después del cambio que se quiere deshacer, se informa el conflicto
 * y no se aplica nada salvo que se pida forzar.
 *
 * El backoffice debe hacer sus altas, modificaciones y bajas a través de esta clase
 * (crear / actualizar / darDeBaja / restaurar) para que todo quede registrado.
 */
final class Historial
{
    /** Campos que se pueden editar y revertir por entidad. 'tipos' y 'descriptores' son listas de términos. */
    public const CAMPOS = [
        'caja' => ['numero', 'nombre', 'resumen', 'anio_desde', 'anio_hasta', 'publicada', 'eliminado_en', 'eliminado_por', 'campos_bloqueados'],
        'registro' => [
            'caja_id', 'numero', 'codigo', 'titulo', 'autor', 'lugar', 'fecha_texto', 'anio', 'anio_hasta', 'anio_sin_confirmar', 'anio_texto', 'paginas',
            'resumen', 'isbn', 'obs_editorial', 'edicion_catalogo', 'obs_conservacion', 'obs_digitalizacion',
            'seleccion_digit', 'excel_digitalizado', 'excel_nomenclatura', 'excel_privado', 'acceso', 'publicado',
            'origen', 'eliminado_en', 'eliminado_por', 'campos_bloqueados', 'tipos', 'descriptores',
        ],
        'archivo_digital' => ['registro_id', 'parte', 'eliminado_en', 'eliminado_por', 'drive_id', 'drive_compartido'], // drive_*: escaneo con origen Drive
        // Curaduría de vocabularios (src/Curaduria.php): mover, fusionar, renombrar, descartar
        'vocabulario' => ['tipo', 'nombre', 'clave', 'estado', 'fusionado_en', 'regla', 'motivo', 'eliminado_en', 'eliminado_por'],
        'vocabulario_alias' => ['tipo', 'clave', 'nombre', 'vocabulario_id', 'eliminado_en', 'eliminado_por'],
        // Consultas a pedido del sitio (src/Consultas.php): el seguimiento en el backoffice. Los datos personales no se editan acá.
        'consulta' => ['estado', 'notas', 'atendida_por', 'atendida_en', 'eliminado_en', 'eliminado_por'],
    ];

    private const LISTAS = ['tipos' => 'tipo_documento', 'descriptores' => 'descriptor'];

    public function __construct(
        private readonly \PDO $db,
        private readonly ?int $usuarioId = null,
        private readonly string $origen = 'backoffice',
        private readonly ?int $procesoId = null,
    ) {
    }

    // ------------------------------------------------------------------
    // Registro de cambios
    // ------------------------------------------------------------------

    /**
     * Guarda un cambio. Solo anota los campos que efectivamente cambiaron.
     * @param array<string,mixed> $antes
     * @param array<string,mixed> $despues
     */
    public function registrar(string $entidad, int $id, string $accion, array $antes, array $despues, ?int $revierte = null): ?int
    {
        $cambios = [];
        foreach (array_unique(array_merge(array_keys($antes), array_keys($despues))) as $campo) {
            $a = $antes[$campo] ?? null;
            $d = $despues[$campo] ?? null;
            if (self::igual($a, $d)) {
                continue;
            }
            $cambios[$campo] = [$a, $d];
        }
        if (!$cambios && $accion === 'modificacion') {
            return null;
        }
        $this->db->prepare('INSERT INTO auditoria (usuario_id, origen, proceso_id, entidad, entidad_id, accion, cambios, revierte_id)
                            VALUES (?,?,?,?,?,?,?,?)')
                 ->execute([$this->usuarioId, $revierte ? 'reversion' : $this->origen, $this->procesoId, $entidad, $id,
                            $accion, json_encode($cambios, JSON_UNESCAPED_UNICODE), $revierte]);
        return (int)$this->db->lastInsertId();
    }

    // ------------------------------------------------------------------
    // Operaciones del backoffice (todas quedan en el historial)
    // ------------------------------------------------------------------

    /** @param array<string,mixed> $datos */
    public function crear(string $entidad, array $datos): int
    {
        $cajas = $entidad === 'registro' && isset($datos['caja_id']) ? [(int)$datos['caja_id']] : [];
        return $this->conCajas($cajas, fn(): int => $this->crearSinCandado($entidad, $datos));
    }

    /** @param array<string,mixed> $datos */
    private function crearSinCandado(string $entidad, array $datos): int
    {
        $listas = array_intersect_key($datos, self::LISTAS);
        $campos = array_diff_key($datos, self::LISTAS);
        if ($entidad === 'registro') {
            $campos['origen'] = 'backoffice';
            $campos['creado_por'] = $this->usuarioId;
        }
        $cols = array_keys($campos);
        $this->db->prepare("INSERT INTO $entidad (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                 ->execute(array_values($campos));
        $id = (int)$this->db->lastInsertId();
        foreach ($listas as $campo => $nombres) {
            $this->escribirLista($id, $campo, (array)$nombres);
        }
        if ($entidad === 'registro') {
            (new Anios($this->db))->sincronizar($id);
        }
        $this->registrar($entidad, $id, 'alta', [], $datos);
        return $id;
    }

    /**
     * Modifica campos. Por defecto bloquea los campos tocados para que el Excel no los pise.
     * @param array<string,mixed> $datos
     */
    public function actualizar(string $entidad, int $id, array $datos, bool $bloquear = true, string $accion = 'modificacion'): ?int
    {
        $this->validarCampos($entidad, array_keys($datos));
        return $this->conCajas($this->cajasDe($entidad, $id, $datos),
            fn(): ?int => $this->actualizarSinCandado($entidad, $id, $datos, $bloquear, $accion));
    }

    /** @param array<string,mixed> $datos */
    private function actualizarSinCandado(string $entidad, int $id, array $datos, bool $bloquear, string $accion): ?int
    {
        $this->validarCampos($entidad, array_keys($datos));
        $antes = $this->leer($entidad, $id, array_keys($datos));
        if ($bloquear && in_array('campos_bloqueados', self::CAMPOS[$entidad], true)) {
            $bloq = json_decode((string)($this->leer($entidad, $id, ['campos_bloqueados'])['campos_bloqueados'] ?? ''), true) ?: [];
            $nuevos = array_values(array_unique(array_merge($bloq, array_diff(array_keys($datos), ['eliminado_en', 'eliminado_por', 'campos_bloqueados']))));
            if ($nuevos !== $bloq) {
                $antes['campos_bloqueados'] = $bloq ? json_encode($bloq) : null;
                $datos['campos_bloqueados'] = json_encode($nuevos);
            }
        }
        $this->escribir($entidad, $id, $datos);
        return $this->registrar($entidad, $id, $accion, $antes, $this->leer($entidad, $id, array_keys($datos)));
    }

    public function darDeBaja(string $entidad, int $id): ?int
    {
        return $this->actualizar($entidad, $id, ['eliminado_en' => date('Y-m-d H:i:s'), 'eliminado_por' => $this->usuarioId], false, 'baja');
    }

    public function restaurar(string $entidad, int $id): ?int
    {
        return $this->actualizar($entidad, $id, ['eliminado_en' => null, 'eliminado_por' => null], false, 'restauracion');
    }

    // ------------------------------------------------------------------
    // Volver atrás
    // ------------------------------------------------------------------

    /**
     * Deshace un cambio.
     * @return array{ok:bool, mensaje:string, conflictos:list<string>}
     */
    public function revertir(int $idCambio, bool $forzar = false): array
    {
        $st = $this->db->prepare('SELECT entidad, entidad_id, cambios FROM auditoria WHERE id = ?');
        $st->execute([$idCambio]);
        $c = $st->fetch();
        if (!$c) {
            return ['ok' => false, 'mensaje' => "No existe el cambio $idCambio", 'conflictos' => []];
        }
        $vuelve = [];
        foreach (json_decode((string)$c['cambios'], true) ?: [] as $campo => $par) {
            $vuelve[$campo] = is_array($par) ? ($par[0] ?? null) : null;
        }
        return $this->conCajas($this->cajasDe((string)$c['entidad'], (int)$c['entidad_id'], array_intersect_key($vuelve, ['caja_id' => 1])),
            fn(): array => $this->revertirSinCandado($idCambio, $forzar));
    }

    /** @return array{ok:bool, mensaje:string, conflictos:list<string>} */
    private function revertirSinCandado(int $idCambio, bool $forzar): array
    {
        $st = $this->db->prepare('SELECT * FROM auditoria WHERE id = ?');
        $st->execute([$idCambio]);
        $c = $st->fetch();
        if (!$c) {
            return ['ok' => false, 'mensaje' => "No existe el cambio $idCambio", 'conflictos' => []];
        }
        if ($c['revertido_en'] !== null) {
            return ['ok' => false, 'mensaje' => "El cambio $idCambio ya fue revertido", 'conflictos' => []];
        }
        $entidad = $c['entidad'];
        $id = (int)$c['entidad_id'];
        $cambios = json_decode((string)$c['cambios'], true) ?: [];
        $nombre = $this->etiqueta($entidad, $id);

        if ($c['accion'] === 'alta') {
            // Deshacer un alta = baja lógica (no se borra nada).
            // No se aplica si después alguien trabajó sobre lo que se creó.
            $conflictos = $this->trabajoPosterior($entidad, $id, $idCambio, $c['proceso_id'] !== null ? (int)$c['proceso_id'] : null);
            if ($conflictos && !$forzar) {
                return ['ok' => false, 'mensaje' => 'Se trabajó sobre esto después del alta; no se aplicó nada', 'conflictos' => $conflictos];
            }
            $antes = $this->leer($entidad, $id, ['eliminado_en']);
            $this->escribir($entidad, $id, ['eliminado_en' => date('Y-m-d H:i:s'), 'eliminado_por' => $this->usuarioId]);
            $this->registrar($entidad, $id, 'reversion', $antes, $this->leer($entidad, $id, ['eliminado_en']), $idCambio);
            $this->marcarRevertido($idCambio);
            return ['ok' => true, 'mensaje' => "Se deshizo el alta: quedó dado de baja", 'conflictos' => []];
        }

        $actual = $this->leer($entidad, $id, array_keys($cambios));
        $conflictos = [];
        $voc = new Vocabulario($this->db);
        foreach ($cambios as $campo => [$antes, $despues]) {
            if (isset(self::LISTAS[$campo])) {
                // Las listas se comparan por término vigente: un renombre o una fusión posterior no es un conflicto
                $tipo = self::LISTAS[$campo];
                if ($this->idsLista($tipo, (array)($actual[$campo] ?? [])) === $this->idsLista($tipo, (array)$despues)) {
                    $actual[$campo] = $despues;
                }
                foreach ((array)$antes as $n) {
                    if ($voc->idParaLista($tipo, (string)$n) === null) {
                        $conflictos[] = "$nombre: " . $voc->motivoNoAsignable($tipo, (string)$n)
                                      . '. Para recuperarlo, deshacé primero ese cambio de curaduría (Vocabularios → Cambios de curaduría)'
                                      . ($forzar ? '; se omite.' : '.');
                    }
                }
            }
            if (!self::igual($actual[$campo] ?? null, $despues)) {
                $conflictos[] = "$nombre, campo “{$campo}”: se modificó de nuevo después (hoy vale “" . self::mostrar($actual[$campo] ?? null)
                              . "”; el cambio lo había dejado en “" . self::mostrar($despues) . "”)";
            }
        }
        if ($conflictos && !$forzar) {
            return ['ok' => false, 'mensaje' => 'Hay campos que cambiaron después; no se aplicó nada', 'conflictos' => $conflictos];
        }
        $volver = [];
        foreach ($cambios as $campo => [$antes, $despues]) {
            $volver[$campo] = $antes;
        }
        $this->escribir($entidad, $id, $volver, $forzar);
        $this->registrar($entidad, $id, 'reversion', $actual, $this->leer($entidad, $id, array_keys($cambios)), $idCambio);
        $this->marcarRevertido($idCambio);
        return ['ok' => true, 'mensaje' => 'Cambio revertido (' . count($cambios) . ' campos)', 'conflictos' => $conflictos];
    }

    /**
     * Deshace todo lo que hizo una importación o un escaneo, del último cambio al primero.
     * Si algún cambio tiene conflicto y no se fuerza, no se aplica nada.
     * @return array{ok:bool, mensaje:string, conflictos:list<string>, revertidos:int}
     */
    public function revertirProceso(int $procesoId, bool $forzar = false): array
    {
        $st = $this->db->prepare('SELECT id FROM auditoria WHERE proceso_id = ? AND revertido_en IS NULL AND accion <> \'reversion\' ORDER BY id DESC');
        $st->execute([$procesoId]);
        $ids = $st->fetchAll(\PDO::FETCH_COLUMN);
        if (!$ids) {
            return ['ok' => false, 'mensaje' => "El proceso $procesoId no tiene cambios para deshacer", 'conflictos' => [], 'revertidos' => 0];
        }
        $propia = !$this->db->inTransaction();
        if ($propia) {
            $this->db->beginTransaction();
        }
        // Todas las cajas del proceso de una vez y en orden, antes de tocar nada (ver conCajas)
        $this->bloquearCajas($this->cajasDeProceso($procesoId));
        $conflictos = [];
        $n = 0;
        foreach ($ids as $idCambio) {
            $r = $this->revertir((int)$idCambio, $forzar);
            if (!$r['ok']) {
                foreach ($r['conflictos'] ?: [$r['mensaje']] as $x) {
                    $conflictos[] = $x;
                }
                continue;
            }
            $n++;
        }
        if ($conflictos && !$forzar) {
            if ($propia) {
                $this->db->rollBack();
            }
            return ['ok' => false, 'mensaje' => 'Hay cambios posteriores sobre los mismos datos; no se aplicó nada', 'conflictos' => $conflictos, 'revertidos' => 0];
        }
        if ($propia) {
            $this->db->commit();
        }
        return ['ok' => true, 'mensaje' => "Se deshicieron $n cambios del proceso $procesoId", 'conflictos' => $conflictos, 'revertidos' => $n];
    }

    // ------------------------------------------------------------------
    // Candado por caja
    // ------------------------------------------------------------------

    /**
     * Corre $fn en una transacción (o en la que ya esté abierta) con las cajas indicadas bloqueadas.
     *
     * Todo lo que cambia si una ficha se ve en el sitio (publicado, baja, acceso o caja del registro; publicada o baja
     * de la caja) pasa por acá: el cambio y su entrada en el historial quedan juntos, y dos cambios sobre la misma caja
     * van uno después del otro. Así el orden del historial es el orden real, y Sitio::fueVisible() puede reconstruir
     * la secuencia sin que una baja y la publicación de la caja simultáneas aparezcan invertidas.
     *
     * Orden de bloqueo en todo el sistema: primero las cajas (por id, de menor a mayor) y después sus registros.
     *
     * @template T
     * @param list<int> $cajaIds
     * @param callable():T $fn
     * @return T
     */
    public function conCajas(array $cajaIds, callable $fn): mixed
    {
        $propia = !$this->db->inTransaction();
        if ($propia) {
            $this->db->beginTransaction();
        }
        try {
            $this->bloquearCajas($cajaIds);
            $r = $fn();
            if ($propia) {
                $this->db->commit();
            }
            return $r;
        } catch (\Throwable $t) {
            if ($propia && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $t;
        }
    }

    /**
     * Bloquea las cajas (por id, de menor a mayor) hasta el final de la transacción abierta.
     * Para operaciones que tocan varias cajas en una sola transacción, llamarla antes con todas.
     * @param list<int> $cajaIds
     */
    public function bloquearCajas(array $cajaIds): void
    {
        $cajaIds = array_values(array_unique(array_filter(array_map('intval', $cajaIds))));
        if (!$cajaIds || !$this->db->inTransaction()) {
            return;
        }
        sort($cajaIds);
        $this->db->prepare('SELECT id FROM caja WHERE id IN (' . implode(',', array_fill(0, count($cajaIds), '?')) . ') ORDER BY id FOR UPDATE')
                 ->execute($cajaIds);
    }

    /**
     * Cajas que hay que bloquear para cambiar esta entidad: la caja misma, o la caja del registro (y la nueva si se
     * lo mueve de caja). Otras entidades no cambian qué se ve en el sitio.
     * @return list<int>
     */
    public function cajasDe(string $entidad, int $id, array $datos = []): array
    {
        if ($entidad === 'caja') {
            return [$id];
        }
        if ($entidad !== 'registro') {
            return [];
        }
        $st = $this->db->prepare('SELECT caja_id FROM registro WHERE id = ?');
        $st->execute([$id]);
        $cajas = [(int)$st->fetchColumn()];
        if (isset($datos['caja_id'])) {
            $cajas[] = (int)$datos['caja_id'];
        }
        return $cajas;
    }

    /** @return list<int> */
    private function cajasDeProceso(int $procesoId): array
    {
        $st = $this->db->prepare("SELECT DISTINCT r.caja_id FROM auditoria a JOIN registro r ON r.id = a.entidad_id
                WHERE a.proceso_id = ? AND a.entidad = 'registro'
            UNION SELECT DISTINCT a.entidad_id FROM auditoria a WHERE a.proceso_id = ? AND a.entidad = 'caja'");
        $st->execute([$procesoId, $procesoId]);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    // ------------------------------------------------------------------
    // Lectura y escritura de campos (incluye listas de términos)
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    public function leer(string $entidad, int $id, array $campos): array
    {
        $this->validarCampos($entidad, $campos);
        $simples = array_values(array_diff($campos, array_keys(self::LISTAS)));
        $out = [];
        if ($simples) {
            $st = $this->db->prepare('SELECT ' . implode(',', $simples) . " FROM $entidad WHERE id = ?");
            $st->execute([$id]);
            $out = $st->fetch() ?: [];
        }
        foreach (array_intersect($campos, array_keys(self::LISTAS)) as $campo) {
            $out[$campo] = $this->leerLista($id, $campo);
        }
        return $out;
    }

    /** @param array<string,mixed> $datos */
    private function escribir(string $entidad, int $id, array $datos, bool $omitirInvalidos = false): void
    {
        $this->validarCampos($entidad, array_keys($datos));
        $simples = array_diff_key($datos, self::LISTAS);
        if ($simples) {
            $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($simples)));
            $this->db->prepare("UPDATE $entidad SET $set WHERE id = ?")->execute(array_merge(array_values($simples), [$id]));
        }
        foreach (array_intersect_key($datos, self::LISTAS) as $campo => $nombres) {
            $this->escribirLista($id, $campo, (array)$nombres, $omitirInvalidos);
        }
        // Los años del filtro (registro_anio) siguen al año del registro, también al deshacer
        if ($entidad === 'registro' && array_intersect(array_keys($datos), Anios::CAMPOS)) {
            (new Anios($this->db))->sincronizar($id);
        }
    }

    /** @return list<int> ids de término vigente de una lista de nombres (los que no se resuelven, como 0) */
    private function idsLista(string $tipo, array $nombres): array
    {
        $voc = new Vocabulario($this->db);
        return array_map(fn($n) => $voc->idParaLista($tipo, (string)$n) ?? 0, array_values($nombres));
    }

    /** @return list<string> */
    public function leerLista(int $registroId, string $campo): array
    {
        $st = $this->db->prepare('SELECT v.nombre FROM registro_vocabulario rv JOIN vocabulario v ON v.id = rv.vocabulario_id
                                  WHERE rv.registro_id = ? AND v.tipo = ? ORDER BY rv.orden, v.nombre');
        $st->execute([$registroId, self::LISTAS[$campo]]);
        return $st->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @param list<string> $nombres */
    /**
     * Reemplaza la lista de términos de un registro. Cada nombre se resuelve al término vigente del mismo
     * vocabulario (sigue fusiones y grafías anteriores). Un término movido al otro vocabulario o descartado
     * no se asigna: error, o se omite si $omitirInvalidos (reversión forzada).
     * @param list<string> $nombres
     */
    private function escribirLista(int $registroId, string $campo, array $nombres, bool $omitirInvalidos = false): void
    {
        $tipo = self::LISTAS[$campo];
        $voc = new Vocabulario($this->db);
        $ids = [];
        foreach ($nombres as $n) {
            $vid = $voc->idParaLista($tipo, (string)$n);
            if ($vid === null) {
                if ($omitirInvalidos) {
                    continue;
                }
                throw new \RuntimeException($voc->motivoNoAsignable($tipo, (string)$n));
            }
            $ids[$vid] ??= count($ids) + 1;
        }
        $this->db->prepare('DELETE rv FROM registro_vocabulario rv JOIN vocabulario v ON v.id = rv.vocabulario_id
                            WHERE rv.registro_id = ? AND v.tipo = ?')->execute([$registroId, $tipo]);
        $ins = $this->db->prepare('INSERT IGNORE INTO registro_vocabulario (registro_id, vocabulario_id, orden) VALUES (?,?,?)');
        foreach ($ids as $vid => $orden) {
            $ins->execute([$registroId, $vid, $orden]);
        }
    }

    /**
     * Cambios hechos después de un alta sobre lo que se creó (o, si es una caja, sobre sus registros)
     * que no pertenecen al mismo proceso. Si hay, deshacer el alta pisaría ese trabajo.
     * @return list<string>
     */
    private function trabajoPosterior(string $entidad, int $id, int $idCambio, ?int $procesoId): array
    {
        $out = [];
        $nombre = $this->etiqueta($entidad, $id);
        $acc = ['modificacion' => 'se editó', 'baja' => 'se dio de baja', 'restauracion' => 'se restauró', 'alta' => 'se volvió a crear'];
        $org = ['backoffice' => 'en el backoffice', 'importacion' => 'en otra importación', 'escaneo' => 'en un escaneo'];
        $st = $this->db->prepare("SELECT id, origen, accion, creado_en FROM auditoria WHERE entidad = ? AND entidad_id = ? AND id > ?
            AND revertido_en IS NULL AND accion <> 'reversion' AND (proceso_id IS NULL OR proceso_id <> ?)");
        $st->execute([$entidad, $id, $idCambio, $procesoId ?? 0]);
        foreach ($st->fetchAll() as $a) {
            $out[] = "$nombre: " . ($acc[$a['accion']] ?? $a['accion']) . ' ' . ($org[$a['origen']] ?? '') . ' el '
                   . date('d/m/Y H:i', strtotime((string)$a['creado_en'])) . " (cambio #{$a['id']})";
        }
        if ($entidad === 'caja') {
            // Registros de la caja creados por otra vía (a mano o en otra importación)
            $st = $this->db->prepare("SELECT r.codigo FROM registro r
                WHERE r.caja_id = ? AND r.eliminado_en IS NULL AND NOT EXISTS (
                  SELECT 1 FROM auditoria a WHERE a.entidad = 'registro' AND a.entidad_id = r.id AND a.accion = 'alta' AND a.proceso_id = ?)");
            $st->execute([$id, $procesoId ?? 0]);
            foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $cod) {
                $out[] = "$nombre: tiene el registro $cod, que se cargó después por otra vía";
            }
        }
        return $out;
    }

    private function etiqueta(string $entidad, int $id): string
    {
        $sql = match ($entidad) {
            'registro' => 'SELECT codigo FROM registro WHERE id = ?',
            'caja' => "SELECT CONCAT('Caja ', numero) FROM caja WHERE id = ?",
            'archivo_digital' => 'SELECT nombre_archivo FROM archivo_digital WHERE id = ?',
            'vocabulario' => "SELECT CONCAT('“', nombre, '” (', IF(tipo = 'descriptor', 'descriptor', 'tipo de documento'), ')') FROM vocabulario WHERE id = ?",
            'vocabulario_alias' => "SELECT CONCAT('grafía “', nombre, '”') FROM vocabulario_alias WHERE id = ?",
            'consulta' => "SELECT CONCAT('Consulta ', YEAR(creado_en), '-', LPAD(id, 4, '0')) FROM consulta WHERE id = ?",
            default => null,
        };
        if ($sql === null) {
            return "$entidad $id";
        }
        $st = $this->db->prepare($sql);
        $st->execute([$id]);
        return (string)($st->fetchColumn() ?: "$entidad $id");
    }

    private function marcarRevertido(int $idCambio): void
    {
        $this->db->prepare('UPDATE auditoria SET revertido_en = NOW() WHERE id = ?')->execute([$idCambio]);
    }

    private function validarCampos(string $entidad, array $campos): void
    {
        if (!isset(self::CAMPOS[$entidad])) {
            throw new \InvalidArgumentException("Entidad no editable: $entidad");
        }
        $extra = array_diff($campos, self::CAMPOS[$entidad], ['creado_por', 'actualizado_por']);
        if ($extra) {
            throw new \InvalidArgumentException('Campos no editables en ' . $entidad . ': ' . implode(', ', $extra));
        }
    }

    private static function igual(mixed $a, mixed $b): bool
    {
        if (is_array($a) || is_array($b)) {
            return array_values((array)$a) === array_values((array)$b);
        }
        $a = $a === null ? null : (string)$a;
        $b = $b === null ? null : (string)$b;
        return $a === $b;
    }

    private static function mostrar(mixed $v): string
    {
        if ($v === null) {
            return 'vacío';
        }
        if (is_array($v)) {
            return implode(', ', $v);
        }
        $s = (string)$v;
        return mb_strlen($s) > 60 ? mb_substr($s, 0, 60) . '…' : $s;
    }
}
