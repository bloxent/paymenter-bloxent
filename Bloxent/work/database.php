<?php
// Copies the database and puts it back. The same code as in Backups for Paymenter; the way back reads into tables beside those in use.
namespace Bloxent\Shop;

use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/** Something that cannot be. The message is a word of ours, or a sentence for the owner. */
class Refused extends DomainException {}

/** Bytes in, whole lines out. */
class Lines
{
    /** @return callable(string, bool): void */
    public static function of(callable $line): callable
    {
        $wait = '';

        return function (string $bytes, bool $end) use (&$wait, $line): void {
            $wait .= $bytes;
            $from = 0;
            while (($at = strpos($wait, "\n", $from)) !== false) {
                $line(substr($wait, $from, $at - $from));
                $from = $at + 1;
            }
            $wait = $from ? substr($wait, $from) : $wait;
            if ($end && $wait !== '') {
                $line($wait);
                $wait = '';
            }
        };
    }
}

/** The database as SQL that mariadb and mysql understand, one statement on each line. No other program is needed. */
class Dump
{
    /** Their rows are worth nothing tomorrow. */
    private const array EMPTY = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'user_sessions'];

    /** A second connection, that sees the database as it is at one moment and does not take whole tables into the memory. */
    public static function connection(?string $database = null): Connection
    {
        $now = DB::connection();
        if (! in_array($now->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new Refused('Only MariaDB and MySQL can be saved.');
        }
        $config = $now->getConfig();
        unset($config['name'], $config['url']);
        $config['database'] = $database ?? $now->getDatabaseName();
        $config['strict'] = false;
        $config['options'] = array_replace($config['options'] ?? [], [PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false, PDO::ATTR_PERSISTENT => false]);
        config(['database.connections.blxshop' => $config]);
        DB::purge('blxshop');
        $new = DB::connection('blxshop');
        // The same hour on both ways, whatever the clock of the server says, and every value is allowed back in.
        $new->getPdo()->exec("SET NAMES utf8mb4, time_zone = '+00:00', sql_mode = 'NO_AUTO_VALUE_ON_ZERO', foreign_key_checks = 0, unique_checks = 0");
        rescue(fn () => $new->getPdo()->exec('SET SESSION net_write_timeout = 600, net_read_timeout = 600, wait_timeout = 28800'), report: false);

        return $new;
    }

    /** @return list<string> */
    public static function tables(Connection $db): array
    {
        return array_values(array_map(fn (object $one): string => $one->n, array_filter($db->select("select table_name n from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE' order by table_name"), fn (object $one): bool => ! preg_match('/^bx[ro]_\d{4}$/', $one->n))));
    }

    /** The table without its keys to other tables, and those keys. @return array{string, list<string>} */
    public static function shape(Connection $db, string $table): array
    {
        $lines = explode("\n", ((array) $db->select('show create table '.self::name($table))[0])['Create Table']);
        $keys = [];
        foreach ($lines as $at => $line) {
            if (preg_match('/^\s*CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY /', $line)) {
                $keys[] = trim(rtrim($line, ','));
                unset($lines[$at]);
            }
        }
        $lines = array_values($lines);
        $last = count($lines) - 2;
        $lines[$last] = rtrim($lines[$last], ',');

        return [implode(' ', array_map(trim(...), $lines)), $keys];
    }

    public static function name(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /**
     * @param  callable(string $name, string $sql): void  $write
     * @param  list<string>|null  $only
     * @return array<string, int> how many rows each table has
     */
    public static function write(Connection $db, callable $write, ?array $only = null, int $part = 2097152): array
    {
        $pdo = $db->getPdo();
        $tables = $only ?? self::tables($db);
        $number = 0;
        $file = function (string $of, string $sql) use (&$number, $write): void {
            $write(sprintf('database/%05d-%s.sql', $number++, preg_replace('/[^\w-]/', '_', $of)), $sql);
        };
        $file('begin', "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET foreign_key_checks = 0;\nSET unique_checks = 0;\n");
        $keys = '';
        $shapes = [];
        foreach ($tables as $table) {
            [$shapes[$table], $links] = self::shape($db, $table);
            $keys .= $links === [] ? '' : 'ALTER TABLE '.self::name($table).' ADD '.implode(', ADD ', $links).";\n";
        }
        $kinds = [];
        foreach ($db->select('select table_name t, column_name c, data_type d, extra e from information_schema.columns where table_schema = database() order by table_name, ordinal_position') as $one) {
            // A column that is worked out from others cannot be written.
            if (! preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $one->e)) {
                $kinds[$one->t][$one->c] = match (true) {
                    in_array($one->d, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'year'], true) => 'number',
                    in_array($one->d, ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point'], true) => 'bytes',
                    default => 'text',
                };
            }
        }
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $counts = [];
        try {
            foreach ($tables as $table) {
                $sql = $shapes[$table].";\n";
                $counts[$table] = 0;
                if (! in_array($table, self::EMPTY, true)) {
                    $columns = array_keys($kinds[$table]);
                    $as = array_values($kinds[$table]);
                    $begin = 'INSERT INTO '.self::name($table).' ('.implode(', ', array_map(self::name(...), $columns)).') VALUES ';
                    $rows = $pdo->query('SELECT '.implode(', ', array_map(self::name(...), $columns)).' FROM '.self::name($table));
                    $many = 0;
                    $line = '';
                    $end = function () use (&$line, &$many, &$sql, $begin): void {
                        $many && $sql .= "$begin$line /*$many*/;\n";
                        [$line, $many] = ['', 0];
                    };
                    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                        foreach ($row as $at => $value) {
                            $row[$at] = match (true) {
                                $value === null => 'NULL',
                                $as[$at] === 'number' && is_numeric($value) => (string) $value,
                                $as[$at] === 'bytes' => $value === '' ? "''" : '0x'.bin2hex((string) $value),
                                default => $pdo->quote((string) $value),
                            };
                        }
                        $line .= ($many ? ',' : '').'('.implode(',', $row).')';
                        $many++;
                        $counts[$table]++;
                        if ($many >= 500 || strlen($line) > 524288) {
                            $end();
                        }
                        if (strlen($sql) > $part) {
                            $file($table, $sql);
                            $sql = '';
                        }
                    }
                    $end();
                    $rows->closeCursor();
                }
                $sql !== '' && $file($table, $sql);
            }
        } finally {
            rescue(fn () => $pdo->exec('ROLLBACK'), report: false);
        }
        $file('keys', $keys."SET foreign_key_checks = 1;\nSET unique_checks = 1;\n");

        return $counts;
    }
}

/**
 * The way back. Everything is read into new tables beside the ones in use; only when all of it is there do they change places, in one step.
 * If something breaks before that, the shop is as it was.
 */
class Load
{
    /** @param resource $from */
    public function __construct(private $from) {}

    /** @return array{tables: int, rows: int, left: list<string>} */
    public function database(?string $into = null): array
    {
        $db = Dump::connection($into);
        $pdo = $db->getPdo();
        $run = fn (string $sql) => $pdo->exec($sql);
        $this->sweep($db);
        $new = $keys = [];
        $rows = 0;
        $whole = -1;
        $swapped = false;
        $old = $oldKeys = [];
        try {
            $read = Lines::of(function (string $line) use (&$new, &$keys, &$rows, &$whole, $run): void {
                if (preg_match('/^-- whole (\d+)$/D', $line, $w)) {
                    $whole = (int) $w[1];

                    return;
                }
                if (! preg_match('/^(CREATE TABLE|INSERT INTO|ALTER TABLE) `((?:[^`]|``)+)`/', $line, $m)) {
                    return;
                }
                $table = str_replace('``', '`', $m[2]);
                if ($m[1] === 'ALTER TABLE') {
                    $keys[$table] = $line;

                    return;
                }
                if ($m[1] === 'CREATE TABLE') {
                    $new[$table] = sprintf('bxr_%04d', count($new));
                }
                $run("$m[1] `".($new[$table] ?? throw new Refused("The backup is not whole: $table.")).'`'.substr($line, strlen($m[0])));
                $rows += preg_match('~/\*(\d+)\*/;$~', $line, $n) ? (int) $n[1] : 0;
            });
            while (! feof($this->from)) {
                $read((string) fread($this->from, 1048576), feof($this->from));
            }
            $whole === $rows || throw new Refused('The copy of the database is not whole. Nothing was changed.');
            $new === [] && throw new Refused('There is no database in this backup.');

            // Keys to other tables have names that may exist only once, so those in use have to go first.
            $there = Dump::tables($db);
            foreach ($there as $table) {
                [, $links] = Dump::shape($db, $table);
                foreach ($links as $link) {
                    preg_match('/^CONSTRAINT (`(?:[^`]|``)+`)/', $link, $m);
                    // Those between tables that stay are left alone.
                    if (isset($new[$table]) || (preg_match('/ REFERENCES (`(?:[^`]|``)+`)/', $link, $to) && isset($new[str_replace('``', '`', substr($to[1], 1, -1))]))) {
                        $oldKeys[$table][$m[1]] = $link;
                    }
                }
            }
            foreach ($oldKeys as $table => $links) {
                $run('ALTER TABLE '.Dump::name($table).' DROP FOREIGN KEY '.implode(', DROP FOREIGN KEY ', array_keys($links)));
            }
            $moves = [];
            foreach ($new as $table => $as) {
                if (in_array($table, $there, true)) {
                    $old[$table] = str_replace('bxr_', 'bxo_', $as);
                    $moves[] = Dump::name($table)." TO `$old[$table]`";
                }
                $moves[] = "`$as` TO ".Dump::name($table);
            }
            $run('RENAME TABLE '.implode(', ', $moves));
            $swapped = true;
            foreach ($keys as $line) {
                $run($line);
            }
            $left = array_values(array_diff($there, array_keys($new)));
            foreach ($left as $table) {
                isset($oldKeys[$table]) && $run('ALTER TABLE '.Dump::name($table).' ADD '.implode(', ADD ', $oldKeys[$table]));
            }
        } catch (Throwable $e) {
            $this->back($db, $swapped, $new, $old, $oldKeys, $keys);
            throw $e;
        }
        $this->sweep($db);
        DB::purge('blxshop');

        return ['tables' => count($new), 'rows' => $rows, 'left' => $left];
    }

    /** Everything as it was before. */
    private function back(Connection $db, bool $swapped, array $new, array $old, array $oldKeys, array $keys): void
    {
        $try = fn (string $sql) => rescue(fn () => $db->getPdo()->exec($sql));
        if ($swapped) {
            foreach (array_keys($keys) as $table) {
                preg_match_all('/CONSTRAINT (`(?:[^`]|``)+`) FOREIGN KEY/', $keys[$table], $names);
                foreach ($names[1] as $name) {
                    rescue(fn () => $db->getPdo()->exec('ALTER TABLE '.Dump::name($table)." DROP FOREIGN KEY $name"), report: false);
                }
            }
            $moves = [];
            foreach ($new as $table => $as) {
                $moves[] = Dump::name($table)." TO `$as`";
                isset($old[$table]) && $moves[] = "`$old[$table]` TO ".Dump::name($table);
            }
            $try('RENAME TABLE '.implode(', ', $moves));
        }
        foreach ($oldKeys as $table => $links) {
            foreach ($links as $link) {
                rescue(fn () => $db->getPdo()->exec('ALTER TABLE '.Dump::name($table)." ADD $link"), report: false);
            }
        }
        // Only the new ones: should the way back have failed, the old tables are still there.
        foreach ($new as $as) {
            $try("DROP TABLE IF EXISTS `$as`");
        }
    }

    /** What an earlier try left behind. */
    private function sweep(Connection $db): void
    {
        foreach ($db->select("select table_name n from information_schema.tables where table_schema = database() and table_name regexp '^bx[ro]_[0-9]{4}$'") as $one) {
            $db->getPdo()->exec("DROP TABLE IF EXISTS `$one->n`");
        }
    }
}

