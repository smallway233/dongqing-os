<?php
namespace app\common\service;

use PDO;
use PDOException;
use RuntimeException;

/**
 * 安装向导（OOBE）核心逻辑：
 *   - 判断站点是否已安装（根目录 .env 中是否已有数据库配置）
 *   - 环境依赖检测
 *   - 数据库连接测试、自动建库、导入 database/install.sql
 *   - 写入管理员账号、站点基础配置与 .env
 *
 * 注意：这里不能依赖框架的 Db / 模型，因为此时 .env 可能还不存在，数据库配置尚未生效。
 */
class InstallService
{
    public const SQL_FILE = 'database/install.sql';

    /** 站点是否已安装：存在 .env 且配置了数据库地址和库名 */
    public static function isInstalled(): bool
    {
        $envFile = root_path() . '.env';
        if (!is_file($envFile)) {
            return false;
        }
        $content = (string) @file_get_contents($envFile);
        return (bool) preg_match('/^\s*DB_HOST\s*=\s*\S+/m', $content)
            && (bool) preg_match('/^\s*DB_NAME\s*=\s*\S+/m', $content);
    }

    /** 环境检测项，供 OOBE 第一步展示 */
    public static function checkRequirements(): array
    {
        $root = rtrim(root_path(), '/\\');
        $runtime = $root . DIRECTORY_SEPARATOR . 'runtime';
        $uploads = $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'uploads';
        foreach ([$runtime, $uploads] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }

        $checks = [];
        $checks[] = self::check('PHP 版本 ≥ 8.0', version_compare(PHP_VERSION, '8.0.0', '>='), '当前版本 ' . PHP_VERSION, true);

        foreach ([
            'pdo_mysql' => 'PDO MySQL 扩展（pdo_mysql）',
            'mbstring'  => '多字节字符串扩展（mbstring）',
            'gd'        => '图像处理扩展（gd）',
        ] as $ext => $label) {
            $loaded = extension_loaded($ext);
            $checks[] = self::check($label, $loaded, $loaded ? '已启用' : '未启用，请在 PHP 中安装并启用该扩展', true);
        }

        // Docker 镜像中根目录属于 root，但预先创建了 www-data 可写的 .env；源码部署则检查根目录写权限
        $envFile = $root . DIRECTORY_SEPARATOR . '.env';
        $envWritable = is_file($envFile) ? is_writable($envFile) : is_writable($root);
        $checks[] = self::check('可写入 .env 配置文件', $envWritable, $envWritable ? '可写' : '不可写，请给运行 PHP 的用户写权限', true);

        $runtimeOk = is_dir($runtime) && is_writable($runtime);
        $checks[] = self::check('runtime 目录可写', $runtimeOk, $runtimeOk ? '可写' : '不可写，请给运行 PHP 的用户写权限', true);

        $uploadsOk = is_dir($uploads) && is_writable($uploads);
        $checks[] = self::check('public/uploads 目录可写（上传文件）', $uploadsOk, $uploadsOk ? '可写' : '不可写，请给运行 PHP 的用户写权限', true);

        $sqlOk = is_file($root . DIRECTORY_SEPARATOR . self::SQL_FILE);
        $checks[] = self::check('安装脚本 database/install.sql 存在', $sqlOk, $sqlOk ? '已找到' : '文件缺失，请重新拉取完整代码', true);

        return $checks;
    }

    /** 测试数据库连接，返回服务器版本、是否新建数据库、是否已有安装数据 */
    public function testDatabase(array $input): array
    {
        $cfg = $this->normalizeDbConfig($input);
        $pdo = $this->connect($cfg, false);
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();

        $exists = $this->databaseExists($pdo, $cfg['name']);
        $created = false;
        if (!$exists) {
            try {
                $pdo->exec('CREATE DATABASE `' . $cfg['name'] . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $created = true;
            } catch (PDOException $e) {
                throw new RuntimeException('数据库「' . $cfg['name'] . '」不存在，且当前账号无法自动创建：' . $e->getMessage());
            }
        }
        $pdo->exec('USE `' . $cfg['name'] . '`');
        $tables = $this->prefixTables($pdo, $cfg['name'], $cfg['prefix']);

        return [
            'server_version'  => $version,
            'db_created'      => $created,
            'existing_tables' => $tables,
            'reuse'           => $tables > 0,
        ];
    }

    /** 执行安装：建库/导入/写入管理员与站点配置/生成 .env */
    public function install(array $input): array
    {
        $cfg = $this->normalizeDbConfig($input);

        $adminUser     = trim((string) ($input['admin_user'] ?? ''));
        $adminPass     = (string) ($input['admin_pass'] ?? '');
        $adminConfirm  = (string) ($input['admin_pass_confirm'] ?? '');
        $adminNickname = trim((string) ($input['admin_nickname'] ?? ''));
        $siteName      = trim((string) ($input['site_name'] ?? ''));
        $siteUrl       = trim((string) ($input['site_url'] ?? ''));
        $cookieSecure  = !empty($input['cookie_secure']);

        if (!preg_match('/^[A-Za-z0-9_.@\-]{2,50}$/', $adminUser)) {
            throw new RuntimeException('管理员账号需为 2-50 位字母、数字、下划线、点、@ 或短横线');
        }
        if (strlen($adminPass) < 8) {
            throw new RuntimeException('管理员密码不能少于 8 位');
        }
        if ($adminPass !== $adminConfirm) {
            throw new RuntimeException('两次输入的管理员密码不一致');
        }
        if ($adminNickname === '') {
            $adminNickname = $adminUser;
        }
        if (mb_strlen($adminNickname) > 50) {
            throw new RuntimeException('管理员昵称不能超过 50 个字');
        }
        if ($siteName === '') {
            throw new RuntimeException('请填写站点名称');
        }
        if (mb_strlen($siteName) > 50) {
            throw new RuntimeException('站点名称不能超过 50 个字');
        }
        if ($siteUrl !== '') {
            if (!preg_match('#^https?://#i', $siteUrl) || !filter_var($siteUrl, FILTER_VALIDATE_URL)) {
                throw new RuntimeException('站点地址格式不正确（示例：https://example.com）');
            }
            $siteUrl = rtrim($siteUrl, '/');
        }

        // 确保目录存在
        foreach ([root_path() . 'runtime', public_path() . 'uploads'] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('无法创建目录：' . $dir);
            }
        }

        // .env 写权限检查：已存在（如 Docker 预置或挂载）检查文件本身，否则检查根目录
        $envFile = root_path() . '.env';
        $envWritable = is_file($envFile) ? is_writable($envFile) : is_writable(root_path());
        if (!$envWritable) {
            throw new RuntimeException('无法写入 .env，请检查项目根目录或 .env 文件的写权限');
        }

        $pdo = $this->connect($cfg, false);
        if (!$this->databaseExists($pdo, $cfg['name'])) {
            try {
                $pdo->exec('CREATE DATABASE `' . $cfg['name'] . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            } catch (PDOException $e) {
                throw new RuntimeException('数据库「' . $cfg['name'] . '」不存在，且当前账号无法自动创建：' . $e->getMessage());
            }
        }
        $pdo->exec('USE `' . $cfg['name'] . '`');

        $prefix   = $cfg['prefix'];
        $existing = $this->prefixTables($pdo, $cfg['name'], $prefix);
        $reused   = $existing > 0;

        if ($reused) {
            // 复用已有数据库（例如容器重建后重新走 OOBE）：只重置管理员并更新站点配置，不动原有内容
            $requiredTables = ['admin', 'log', 'system_config', 'video', 'doc', 'work', 'contact', 'link', 'app', 'article', 'stat', 'software', 'nav'];
            foreach ($requiredTables as $table) {
                if (!$this->tableExists($pdo, $cfg['name'], $prefix . $table)) {
                    throw new RuntimeException('数据库中存在不完整的表（缺少 ' . $prefix . $table . '），请更换空数据库或清理后重试');
                }
            }
        } else {
            $sql = @file_get_contents(root_path() . self::SQL_FILE);
            if ($sql === false) {
                throw new RuntimeException('读取安装脚本失败：' . self::SQL_FILE);
            }
            if ($prefix !== 'dq_') {
                $sql = str_replace('`dq_', '`' . $prefix, $sql);
            }
            $this->runSql($pdo, $sql);
        }

        // 写入管理员账号（覆盖示例账号或重置管理员）
        $adminTable = '`' . $prefix . 'admin`';
        $pdo->exec('DELETE FROM ' . $adminTable);
        $stmt = $pdo->prepare(
            'INSERT INTO ' . $adminTable . ' (`username`,`password`,`nickname`,`status`,`create_time`,`update_time`) VALUES (?,?,?,1,NOW(),NOW())'
        );
        $stmt->execute([$adminUser, password_hash($adminPass, PASSWORD_BCRYPT), $adminNickname]);

        // 更新站点基础配置
        $configs = ['site_name' => $siteName];
        if ($siteUrl !== '') {
            $configs['site_url'] = $siteUrl;
        }
        $configTable = '`' . $prefix . 'system_config`';
        $stmt = $pdo->prepare(
            'INSERT INTO ' . $configTable . ' (`key`,`value`,`type`,`create_time`,`update_time`) VALUES (?,?,?,NOW(),NOW()) '
            . 'ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `update_time` = NOW()'
        );
        foreach ($configs as $key => $value) {
            $stmt->execute([$key, $value, 'string']);
        }

        // 写入 .env，后续请求框架会自动加载
        $this->writeEnv([
            'db_host'       => $cfg['host'],
            'db_port'       => $cfg['port'],
            'db_name'       => $cfg['name'],
            'db_user'       => $cfg['user'],
            'db_pass'       => $cfg['pass'],
            'db_prefix'     => $prefix,
            'cookie_secure' => $cookieSecure,
        ]);

        return [
            'reused'     => $reused,
            'admin_user' => $adminUser,
            'site_name'  => $siteName,
            'admin_url'  => '/admin/login',
            'home_url'   => '/',
        ];
    }

    private static function check(string $name, bool $ok, string $detail, bool $required): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $detail, 'required' => $required];
    }

    /** 校验并规范化数据库配置，避免非法值进入 DSN 或 SQL */
    private function normalizeDbConfig(array $input): array
    {
        $host = trim((string) ($input['db_host'] ?? ''));
        if ($host === '') {
            throw new RuntimeException('请填写数据库地址');
        }
        if (!preg_match('/^[A-Za-z0-9._\-:\[\]]+$/', $host)) {
            throw new RuntimeException('数据库地址格式不正确');
        }

        $port = (int) ($input['db_port'] ?? 3306);
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('数据库端口需在 1-65535 之间');
        }

        $name = trim((string) ($input['db_name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            throw new RuntimeException('数据库名只能包含字母、数字和下划线，长度 1-64');
        }

        $user = trim((string) ($input['db_user'] ?? ''));
        if ($user === '' || strlen($user) > 128 || preg_match('/[\x00-\x1F\x7F]/', $user)) {
            throw new RuntimeException('请填写正确的数据库用户名');
        }

        $pass = (string) ($input['db_pass'] ?? '');
        if (strlen($pass) > 255 || preg_match('/[\r\n\x00]/', $pass)) {
            throw new RuntimeException('数据库密码格式不正确');
        }

        $prefix = trim((string) ($input['db_prefix'] ?? 'dq_'));
        if ($prefix === '') {
            $prefix = 'dq_';
        }
        $prefix = rtrim($prefix, '_');
        if (!preg_match('/^[a-z][a-z0-9_]{0,15}$/', $prefix)) {
            throw new RuntimeException('表前缀需以小写字母开头，只能包含小写字母、数字和下划线，最长 16 位');
        }

        return [
            'host'   => $host,
            'port'   => $port,
            'name'   => $name,
            'user'   => $user,
            'pass'   => $pass,
            'prefix' => $prefix . '_',
        ];
    }

    private function connect(array $cfg, bool $withDatabase = false): PDO
    {
        $dsn = 'mysql:host=' . $cfg['host'] . ';port=' . $cfg['port'] . ';charset=utf8mb4';
        if ($withDatabase) {
            $dsn .= ';dbname=' . $cfg['name'];
        }
        try {
            return new PDO($dsn, $cfg['user'], $cfg['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT            => 5,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException($this->friendlyDbError($e));
        }
    }

    private function friendlyDbError(PDOException $e): string
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $msg  = match ($code) {
            1045 => '数据库账号或密码错误',
            1049 => '指定的数据库不存在',
            1044 => '数据库账号没有访问该数据库的权限',
            1130 => '数据库服务器不允许从当前地址连接',
            2002, 2003, 2005, 2006 => '无法连接数据库服务器，请检查地址、端口、防火墙以及是否允许远程访问',
            default => '数据库连接失败',
        };
        return $msg . '（' . $e->getMessage() . '）';
    }

    private function databaseExists(PDO $pdo, string $name): bool
    {
        $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $stmt->execute([$name]);
        return (bool) $stmt->fetchColumn();
    }

    private function prefixTables(PDO $pdo, string $db, string $prefix): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND LEFT(TABLE_NAME, ?) = ?');
        $stmt->execute([$db, strlen($prefix), $prefix]);
        return (int) $stmt->fetchColumn();
    }

    private function tableExists(PDO $pdo, string $db, string $table): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
        $stmt->execute([$db, $table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function runSql(PDO $pdo, string $sql): void
    {
        $statements = $this->splitSql($sql);
        if (!$statements) {
            throw new RuntimeException('安装脚本内容为空');
        }
        foreach ($statements as $i => $statement) {
            try {
                $pdo->exec($statement);
            } catch (PDOException $e) {
                throw new RuntimeException('执行安装脚本失败（第 ' . ($i + 1) . ' 条语句）：' . $e->getMessage());
            }
        }
    }

    /**
     * 按分号拆分 SQL，正确处理单引号 / 双引号 / 反引号字符串与 --、#、/* *\/ 注释，
     * 避免 install.sql 里 HTML/CSS 内容中的分号把语句拆坏。
     */
    private function splitSql(string $sql): array
    {
        $statements = [];
        $current = '';
        $len = strlen($sql);
        $inSingle = $inDouble = $inBacktick = false;
        $inLineComment = $inBlockComment = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                    $current .= $ch;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }
            if ($inSingle || $inDouble || $inBacktick) {
                $current .= $ch;
                $quote = $inSingle ? "'" : ($inDouble ? '"' : '`');
                if ($ch === '\\' && $next !== '') {
                    $current .= $next;
                    $i++;
                } elseif ($ch === $quote) {
                    if ($next === $quote) {
                        $current .= $next;
                        $i++;
                    } else {
                        if ($inSingle) $inSingle = false;
                        elseif ($inDouble) $inDouble = false;
                        else $inBacktick = false;
                    }
                }
                continue;
            }

            if ($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '#') {
                $inLineComment = true;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $current .= $ch;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $current .= $ch;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $current .= $ch;
                continue;
            }
            if ($ch === ';') {
                if (trim($current) !== '') {
                    $statements[] = trim($current);
                }
                $current = '';
                continue;
            }
            $current .= $ch;
        }

        if (trim($current) !== '') {
            $statements[] = trim($current);
        }
        return $statements;
    }

    private function writeEnv(array $cfg): void
    {
        $lines = [
            '# 由 OOBE 安装向导自动生成（' . date('Y-m-d H:i:s') . '）',
            'APP_DEBUG = false',
            '',
            'DB_TYPE = mysql',
            'DB_HOST = ' . $this->iniValue((string) $cfg['db_host']),
            'DB_NAME = ' . $this->iniValue((string) $cfg['db_name']),
            'DB_USER = ' . $this->iniValue((string) $cfg['db_user']),
            'DB_PASS = ' . $this->iniValue((string) $cfg['db_pass']),
            'DB_PORT = ' . (int) $cfg['db_port'],
            'DB_CHARSET = utf8mb4',
            'DB_PREFIX = ' . $this->iniValue((string) $cfg['db_prefix']),
            '',
            'DEFAULT_LANG = zh-cn',
            'COOKIE_SECURE = ' . (!empty($cfg['cookie_secure']) ? 'true' : 'false'),
            '',
        ];

        // 直接写入（不做 rename 替换），这样 .env 以单文件方式挂载时也能正常写入
        $envFile = root_path() . '.env';
        if (@file_put_contents($envFile, implode("\n", $lines), LOCK_EX) === false) {
            throw new RuntimeException('写入 .env 失败，请检查项目根目录或 .env 文件的写权限');
        }
        @chmod($envFile, 0640);
    }

    /** 生成 .env 里的值：普通字符直接写，含特殊字符时用双引号包裹 */
    private function iniValue(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[A-Za-z0-9_.@%+\-:\/]+$/', $value)) {
            return $value;
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}
