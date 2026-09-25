<?php

$sqliteFile = __DIR__ . '/database.sqlite';
$outputSql = __DIR__ . '/orderpilot_dump.sql';

if (!file_exists($sqliteFile)) {
    die("Database file not found: " . $sqliteFile);
}

$db = new PDO('sqlite:' . $sqliteFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$tables = $db->query("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_ASSOC);

$out = "-- OrderPilot Database Export\n";
$out .= "-- Exported on: " . date('Y-m-d H:i:s') . "\n\n";
$out .= "PRAGMA foreign_keys = OFF;\n\n";

foreach ($tables as $table) {
    $name = $table['name'];
    $sql = $table['sql'];
    if (!$sql) continue;

    $out .= "-- ----------------------------\n";
    $out .= "-- Table structure for {$name}\n";
    $out .= "-- ----------------------------\n";
    $out .= "DROP TABLE IF EXISTS \"{$name}\";\n";
    $out .= "{$sql};\n\n";

    $rows = $db->query("SELECT * FROM \"{$name}\"")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($rows)) {
        $out .= "-- ----------------------------\n";
        $out .= "-- Records of {$name}\n";
        $out .= "-- ----------------------------\n";
        foreach ($rows as $row) {
            $cols = array_map(function($c) {
                return '"' . str_replace('"', '""', $c) . '"';
            }, array_keys($row));

            $vals = array_map(function($v) use ($db) {
                if ($v === null) return 'NULL';
                return $db->quote((string)$v);
            }, array_values($row));

            $out .= "INSERT INTO \"{$name}\" (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n";
        }
        $out .= "\n";
    }
}

$out .= "PRAGMA foreign_keys = ON;\n";

file_put_contents($outputSql, $out);
echo "SUCCESS: Exported " . count($tables) . " tables to " . $outputSql . " (" . filesize($outputSql) . " bytes)\n";
