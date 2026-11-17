<?php

const DB_FILE = ROOT . '/storage/aetheris.sqlite';

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $isNew = !file_exists(DB_FILE);
    if (!is_dir(dirname(DB_FILE))) {
        mkdir(dirname(DB_FILE), 0775, true);
    }
    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    if ($isNew) {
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
