<?php
class Database
{
    private static $instance = null;
    private $pdo;

    private function __construct()
    {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        $this->pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        $this->pdo->exec("SET NAMES " . DB_CHARSET);
        $this->pdo->exec("SET CHARACTER SET " . DB_CHARSET);
    }

    private function __clone() {}

    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getPdo()
    {
        return $this->pdo;
    }

    public function query($sql, $params = [])
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function fetch($sql, $params = [])
    {
        $stmt = $this->query($sql, $params);
        return $stmt->fetch();
    }

    public function fetchAll($sql, $params = [])
    {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchAll();
    }

    public function insert($sql, $params = [])
    {
        $this->query($sql, $params);
        return $this->pdo->lastInsertId();
    }

    public function execute($sql, $params = [])
    {
        $stmt = $this->query($sql, $params);
        return $stmt->rowCount();
    }

    public function beginTransaction()
    {
        return $this->pdo->beginTransaction();
    }

    public function commit()
    {
        return $this->pdo->commit();
    }

    public function rollBack()
    {
        return $this->pdo->rollBack();
    }

    public function lastInsertId()
    {
        return $this->pdo->lastInsertId();
    }

    public function count($table, $whereSQL = '', $params = [])
    {
        $sql = "SELECT COUNT(*) as cnt FROM `{$table}`";
        if ($whereSQL) {
            $sql .= " WHERE {$whereSQL}";
        }
        $result = $this->fetch($sql, $params);
        return (int)($result['cnt'] ?? 0);
    }

    public function update($table, $data, $whereSQL, $whereParams = [])
    {
        $sets = [];
        $params = [];
        foreach ($data as $key => $value) {
            $sets[] = "`{$key}` = ?";
            $params[] = $value;
        }
        $params = array_merge($params, $whereParams);
        $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE {$whereSQL}";
        return $this->execute($sql, $params);
    }

    public function delete($table, $whereSQL, $params = [])
    {
        $sql = "DELETE FROM `{$table}` WHERE {$whereSQL}";
        return $this->execute($sql, $params);
    }
}
