<?php
declare(strict_types=1);

function connect_erapor(string $installation): PgSql\Connection
{
    $root = realpath($installation . '/wwwroot');
    if ($root === false || !is_file($root . '/app/Config/Paths.php') || !is_dir($root . '/public')) {
        throw new RuntimeException('Folder instalasi e-Rapor tidak ditemukan.');
    }
    $_SERVER['HTTP_HOST'] ??= 'localhost';
    define('FCPATH', $root . '/public/');
    chdir(FCPATH);
    require $root . '/app/Config/Paths.php';
    $paths = new Config\Paths();
    require $paths->systemDirectory . '/Boot.php';
    class KepsekBootstrap extends CodeIgniter\Boot
    {
        public static function prepare($paths): void
        {
            static::definePathConstants($paths);
            static::loadConstants();
            static::loadDotEnv($paths);
            static::defineEnvironment();
            static::loadEnvironmentBootstrap($paths);
            static::loadCommonFunctions();
            static::loadAutoloader();
        }
    }
    KepsekBootstrap::prepare($paths);
    $db = Config\Database::connect();
    $db->initialize();
    return $db->connID;
}

function query(PgSql\Connection $db, string $sql, array $params = []): array
{
    $result = @pg_query_params($db, $sql, $params);
    if ($result === false) {
        throw new RuntimeException('Operasi PostgreSQL gagal. Periksa skema, hak akses, atau aktivitas impor lain.');
    }
    return pg_fetch_all($result);
}
