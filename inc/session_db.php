<?php
/**
 * เก็บ session ในตาราง app_sessions (ใช้ได้ทั้ง MySQL และ PostgreSQL)
 */
class DbSessionHandler implements SessionHandlerInterface
{
    private $ready = null;

    private function ensure()
    {
        if ($this->ready !== null) return $this->ready;
        try {
            $sql = is_pg()
                ? 'CREATE TABLE IF NOT EXISTS app_sessions (id VARCHAR(128) PRIMARY KEY, data TEXT NOT NULL, updated_at INTEGER NOT NULL)'
                : 'CREATE TABLE IF NOT EXISTS app_sessions (id VARCHAR(128) NOT NULL PRIMARY KEY, data MEDIUMTEXT NOT NULL, updated_at INT NOT NULL, KEY idx_updated (updated_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
            db()->exec($sql);
            $this->ready = true;
        } catch (Throwable $e) {
            error_log('[parcel2] session table: ' . $e->getMessage());
            $this->ready = false;
        }
        return $this->ready;
    }

    #[\ReturnTypeWillChange]
    public function open($path, $name) { return true; }

    #[\ReturnTypeWillChange]
    public function close() { return true; }

    #[\ReturnTypeWillChange]
    public function read($id)
    {
        if (!$this->ensure()) return '';
        $st = db()->prepare('SELECT data FROM app_sessions WHERE id = ?');
        $st->execute([$id]);
        $d = $st->fetchColumn();
        return $d === false ? '' : (string) $d;
    }

    #[\ReturnTypeWillChange]
    public function write($id, $data)
    {
        if (!$this->ensure()) return false;
        $sql = is_pg()
            ? 'INSERT INTO app_sessions (id, data, updated_at) VALUES (?, ?, ?) ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, updated_at = EXCLUDED.updated_at'
            : 'INSERT INTO app_sessions (id, data, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)';
        return db()->prepare($sql)->execute([$id, $data, time()]);
    }

    #[\ReturnTypeWillChange]
    public function destroy($id)
    {
        if (!$this->ensure()) return true;
        db()->prepare('DELETE FROM app_sessions WHERE id = ?')->execute([$id]);
        return true;
    }

    #[\ReturnTypeWillChange]
    public function gc($max)
    {
        if (!$this->ensure()) return 0;
        $st = db()->prepare('DELETE FROM app_sessions WHERE updated_at < ?');
        $st->execute([time() - (int) $max]);
        return $st->rowCount();
    }
}
