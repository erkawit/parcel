<?php
/**
 * เก็บ session ในตาราง app_sessions (ใช้ได้ทั้ง MySQL และ PostgreSQL)
 */
class DbSessionHandler implements SessionHandlerInterface
{
    private $ready = null;

    private function ensure()
    {
        // ตาราง app_sessions สร้างโดย run_migrations (ครั้งแรกที่ยังไม่มีตาราง จะอ่าน/เขียนไม่ได้ และไม่ทำให้หน้าเว็บพัง)
        return true;
    }

    #[\ReturnTypeWillChange]
    public function open($path, $name) { return true; }

    #[\ReturnTypeWillChange]
    public function close() { return true; }

    #[\ReturnTypeWillChange]
    public function read($id)
    {
        if (!$this->ensure()) return '';
        try {
            $st = db()->prepare('SELECT data FROM app_sessions WHERE id = ?');
            $st->execute([$id]);
            $d = $st->fetchColumn();
            return $d === false ? '' : (string) $d;
        } catch (Throwable $e) {
            return '';
        }
    }

    #[\ReturnTypeWillChange]
    public function write($id, $data)
    {
        if (!$this->ensure()) return false;
        $sql = is_pg()
            ? 'INSERT INTO app_sessions (id, data, updated_at) VALUES (?, ?, ?) ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, updated_at = EXCLUDED.updated_at'
            : 'INSERT INTO app_sessions (id, data, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)';
        try {
            return db()->prepare($sql)->execute([$id, $data, time()]);
        } catch (Throwable $e) {
            return true;
        }
    }

    #[\ReturnTypeWillChange]
    public function destroy($id)
    {
        if (!$this->ensure()) return true;
        try { db()->prepare('DELETE FROM app_sessions WHERE id = ?')->execute([$id]); } catch (Throwable $e) {}
        return true;
    }

    #[\ReturnTypeWillChange]
    public function gc($max)
    {
        if (!$this->ensure()) return 0;
        try {
            $st = db()->prepare('DELETE FROM app_sessions WHERE updated_at < ?');
            $st->execute([time() - (int) $max]);
            return $st->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
