$root = realpath($argv[1] . '/wwwroot');
if ($root === false || !is_dir($root . '/public')) {
    exit(1);
}
define('FCPATH', $root . '/public/');
chdir(FCPATH);
require $root . '/app/Config/Paths.php';
$paths = new Config\Paths();
require $paths->systemDirectory . '/Boot.php';

class EditorBootstrap extends CodeIgniter\Boot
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

EditorBootstrap::prepare($paths);
$db = Config\Database::connect();
echo json_encode([
    'host' => (string) $db->hostname,
    'port' => (int) $db->port,
    'database' => $db->getDatabase(),
    'user' => (string) $db->username,
    'password' => (string) $db->password,
], JSON_THROW_ON_ERROR);
