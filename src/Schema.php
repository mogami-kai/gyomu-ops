<?php
declare(strict_types=1);

namespace App;

final class Schema
{
    /** まだ入れていない番号の SQL を順に入れる。入れた番号を返す */
    public static function migrate(?callable $log = null): array
    {
        $pdo = Db::pdo();
        $have = [];
        $exists = (int) Db::value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'schema_migrations'");
        if ($exists) {
            $have = array_column(Db::all('SELECT version FROM schema_migrations'), 'version');
        }
        $done = [];
        $files = glob(dirname(__DIR__) . '/database/migrations/[0-9][0-9][0-9][0-9]_*.sql') ?: [];
        sort($files);
        foreach ($files as $f) {
            if (str_ends_with($f, '.down.sql')) {
                continue;
            }
            $v = substr(basename($f), 0, 4);
            if (in_array($v, $have, true)) {
                continue;
            }
            foreach (self::statements((string) file_get_contents($f)) as $sql) {
                $pdo->exec($sql);
            }
            Db::exec('INSERT INTO schema_migrations (version) VALUES (?)', [$v]);
            $done[] = $v;
            if ($log) {
                $log($v);
            }
        }
        return $done;
    }

    /** @return list<string> */
    public static function statements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
        return array_values(array_filter(array_map('trim', explode(";\n", $sql . "\n")), fn(string $s): bool => $s !== ''));
    }
}
