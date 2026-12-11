<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Schema;
use PHPUnit\Framework\TestCase;

/** テスト用の DB を毎回空にして使う。人は架空の名前だけ */
abstract class DbTestCase extends TestCase
{
    protected string $tmp;
    private static bool $migrated = false;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gyomu-test-' . bin2hex(random_bytes(4));
        mkdir("{$this->tmp}/files", 0700, true);
        mkdir("{$this->tmp}/out", 0700, true);
        Config::override(['storage_dir' => "{$this->tmp}/files", 'out_dir' => "{$this->tmp}/out", 'app_env' => 'test']);
        if (!self::$migrated) {
            Db::exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach (Db::all('SHOW TABLES') as $r) {
                Db::exec('DROP TABLE `' . (string) array_values($r)[0] . '`');
            }
            Db::exec('SET FOREIGN_KEY_CHECKS = 1');
            Schema::migrate();
            self::$migrated = true;
        }
        Db::exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (Db::all('SHOW TABLES') as $r) {
            $t = (string) array_values($r)[0];
            if ($t !== 'schema_migrations') {
                Db::exec("TRUNCATE TABLE `{$t}`");
            }
        }
        Db::exec('SET FOREIGN_KEY_CHECKS = 1');
        \App\Expense\Separate::reset();
        \App\Expense\Store::forget();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }
}
