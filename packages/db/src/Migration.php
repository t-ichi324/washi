<?php
namespace Washi\Db;


/**
 * Database Migration — handles schema versioning and automated updates.
 *
 * Use to keep the database schema in sync across different environments.
 * Typical uses: creating tables, adding columns, running seed data scripts.
 *
 * - Tracks executed migrations in a `_migrations` table.
 * - Supports simple SQL-based migration files.
 * - Handles both MySQL/PostgreSQL and SQLite schema syntax differences.
 * - Returns the list of executed files; failures throw.
 */
class Migration {
    protected Connection $connection;

    public function __construct(Connection $connection) {
        $this->connection = $connection;
    }

    /**
     * マイグレーション実行
     *
     * @return string[] 今回実行したファイル名
     */
    public function run(string $dir): array {
        $executed = [];
        if (!is_dir($dir)) return $executed;

        $pdo = $this->connection->getPdo();

        // マイグレーション管理テーブル作成
        $driver = $this->connection->getDriver();
        if ($driver === 'sqlite') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS _migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, executed_at TEXT DEFAULT (datetime('now')))");
        } elseif ($driver === 'pgsql') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS _migrations (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL UNIQUE, executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
        } else {
            $pdo->exec("CREATE TABLE IF NOT EXISTS _migrations (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL UNIQUE, executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
        }

        $done = [];
        $stmt = $pdo->query("SELECT name FROM _migrations ORDER BY id");
        while ($row = $stmt->fetch(\PDO::FETCH_OBJ)) {
            $done[$row->name] = true;
        }

        $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql');
        if (!$files) return $executed;
        sort($files);

        foreach ($files as $file) {
            $name = basename($file);
            if (isset($done[$name])) continue;

            $sql = file_get_contents($file);
            if (empty(trim($sql))) continue;

            try {
                if ($this->connection->getDriver() === 'mysql') {
                    // PDO mysql の exec() はマルチステートメントの2文目以降のエラーを
                    // 返さないことがあるため、rowset を全部消化してエラーを表面化させる
                    $stmt = $pdo->query($sql);
                    while ($stmt->nextRowset()) {
                        // consume
                    }
                    $stmt->closeCursor();
                    $this->record($pdo, $name);
                } else {
                    // SQLite / PostgreSQL は DDL も取り消せるので、ファイル単位でまとめて適用する。途中の文で失敗しても
                    // 前半だけが残らない（残ると次の実行で CREATE TABLE が重複して失敗し、手で直すしかなくなる）。
                    // ファイル自身が BEGIN / COMMIT を書いているなら、入れ子にしないようそのまま流す
                    $own = (bool)preg_match('/^\s*(BEGIN|COMMIT|END|START\s+TRANSACTION|VACUUM|PRAGMA\s+foreign_keys)\b/im', $sql);   // PRAGMA foreign_keys はトランザクション内では効かず、VACUUM は失敗する 
                    $own = $own || $pdo->inTransaction();   // 呼び出し側のトランザクションの中なら入れ子にしない
                    if (!$own) $pdo->beginTransaction();
                    try {
                        $pdo->exec($sql);
                        $this->record($pdo, $name);
                        if (!$own) $pdo->commit();
                    } catch (\Throwable $e) {
                        if (!$own && $pdo->inTransaction()) $pdo->rollBack();
                        throw $e;
                    }
                }
                $executed[] = $name;
            } catch (\Exception $ex) {
                throw new \RuntimeException("Migration failed: {$name}: " . $ex->getMessage(), 0, $ex);
            }
        }
        return $executed;
    }

    private function record(\PDO $pdo, string $name): void
    {
        $pdo->prepare("INSERT INTO _migrations (name) VALUES (:name)")->execute(['name' => $name]);
    }
}
