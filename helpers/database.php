<?php

function db_setting(string $name, string $default): string
{
    $value = getenv($name);
    return $value === false ? $default : $value;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $host = db_setting('DB_HOST', '127.0.0.1');
    $port = db_setting('DB_PORT', '3306');
    $name = db_setting('DB_NAME', 'aetheris');
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'",
    ];
    $connect = fn (string $dsn) => new PDO($dsn, db_setting('DB_USER', 'root'), db_setting('DB_PASS', ''), $options);
    try {
        $pdo = $connect("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4");
    } catch (PDOException $err) {
        if ((int) ($err->errorInfo[1] ?? 0) !== 1049) {
            throw $err;
        }
        $server = $connect("mysql:host=$host;port=$port;charset=utf8mb4");
        $server->exec('CREATE DATABASE `' . sql_identifier($name) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo = $connect("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4");
    }
    if (!$pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn()) {
        $pdo->exec(file_get_contents(ROOT . '/database/schema.sql'));
    }
    return $pdo;
}

function query(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function one(string $sql, array $params = []): ?array
{
    return query($sql, $params)->fetch() ?: null;
}

function all(string $sql, array $params = []): array
{
    return query($sql, $params)->fetchAll();
}

function value(string $sql, array $params = []): mixed
{
    return query($sql, $params)->fetchColumn();
}

function sql_identifier(string $name): string
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
        throw new InvalidArgumentException("Invalid SQL identifier: $name");
    }
    return $name;
}

function insert(string $table, array $row): int
{
    $table = sql_identifier($table);
    $cols = array_map('sql_identifier', array_keys($row));
    $sql = "INSERT INTO $table (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
    query($sql, array_values($row));
    return (int) db()->lastInsertId();
}

// Insert unless a UNIQUE / PRIMARY key already holds the row. Returns the new id, or 0 when the row
// already existed (e.g. a double-click or two tabs racing), so callers never hit a duplicate-key 500.
function insert_ignore(string $table, array $row): int
{
    try {
        return insert($table, $row) ?: 1;
    } catch (PDOException $err) {
        if ((int) ($err->errorInfo[1] ?? 0) === 1062) {
            return 0;
        }
        throw $err;
    }
}

function update(string $table, int $id, array $row): void
{
    $table = sql_identifier($table);
    $cols = array_map('sql_identifier', array_keys($row));
    $set = implode(', ', array_map(fn ($c) => "$c = ?", $cols));
    query("UPDATE $table SET $set WHERE id = ?", [...array_values($row), $id]);
}

function now(int $offsetSeconds = 0): string
{
    return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
}

function ts(?string $utc): int
{
    return $utc ? strtotime($utc . ' UTC') : 0;
}
