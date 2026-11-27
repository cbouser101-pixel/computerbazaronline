<?php
declare(strict_types=1);

namespace LeadOps;

use LeadOps\Core\Config;
use LeadOps\Core\Container;
use LeadOps\Core\Database;
use LeadOps\Core\Env;
use LeadOps\Core\Logger;
use LeadOps\Infrastructure\Vozon\VozonClientInterface;

final class Bootstrap
{
    private static bool $autoloadRegistered = false;

    public static function registerAutoloader(string $rootPath): void
    {
        if (self::$autoloadRegistered) {
            return;
        }
        self::$autoloadRegistered = true;
        spl_autoload_register(static function (string $class) use ($rootPath): void {
            $prefix = 'LeadOps\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = $rootPath . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    public static function boot(string $rootPath, ?Database $dbOverride = null, ?VozonClientInterface $vozonOverride = null): Container
    {
        self::registerAutoloader($rootPath);
        Env::load($rootPath . DIRECTORY_SEPARATOR . '.env');
        if (PHP_SAPI !== 'cli' && Env::get('APP_DEBUG', 'false') !== 'true') {
            @ini_set('display_errors', '0');
            @ini_set('log_errors', '1');
        }

        $appConfig = new Config(require $rootPath . '/config/app.php');
        $dbConfig = new Config(require $rootPath . '/config/database.php');
        $securityConfig = new Config(require $rootPath . '/config/security.php');
        $logger = new Logger($rootPath . '/storage/logs');

        $db = $dbOverride ?? Database::connect([
            'driver' => $dbConfig->get('driver', 'mysql'),
            'mysql' => $dbConfig->get('mysql', []),
            'sqlite' => $dbConfig->get('sqlite', []),
            'allow_sqlite_fallback' => $dbConfig->get('allow_sqlite_fallback', false),
        ]);

        return new Container($rootPath, $appConfig, $dbConfig, $securityConfig, $logger, $db, $vozonOverride);
    }
}
