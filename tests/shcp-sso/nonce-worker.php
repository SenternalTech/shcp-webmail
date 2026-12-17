<?php
// SPDX-License-Identifier: MIT
// Moved from shcp-installer tests/unit/shcp_sso_atomic_nonce_worker.php (shcp-master#5390 B3):
// it tested a stale samples/ copy of this plugin.

// installer#914: tokens are Ed25519-signed, exactly as shcp-base
// RoundcubeSsoService does: sign("shcp-webmail-sso-v1." . base64(payload)).
// SSO_SEED is the base64 32-byte seed; the plugin under test is given only the
// public key derived from it.
function sso_seed_bytes(string $env): string
{
    $seed = base64_decode((string) getenv($env), true);
    if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
        fwrite(STDERR, "$env must be base64 of a 32-byte seed\n");
        exit(2);
    }
    return $seed;
}
function sso_public_key_b64(): string
{
    return base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(sso_seed_bytes('SSO_SEED'))));
}
function sso_sign(string $payload_b64, string $seed_env = 'SSO_SEED'): string
{
    $sk = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(sso_seed_bytes($seed_env)));
    return $payload_b64 . '.' . bin2hex(sodium_crypto_sign_detached('shcp-webmail-sso-v1.' . $payload_b64, $sk));
}

if ($argc < 3) {
    fwrite(STDERR, "usage: worker.php <mode> <database> [arguments...]\n");
    exit(2);
}

final class TestConfig
{
    public function get(string $name): ?string
    {
        return $name === 'shcp_sso_public_key' ? sso_public_key_b64() : null;
    }
}

final class TestRoundcubeSqliteDb
{
    public string $db_provider;
    private PDO $pdo;
    private bool $error = false;

    public function __construct(string $path)
    {
        $this->db_provider = getenv('SSO_DB_PROVIDER') ?: 'sqlite';
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 10000');
    }

    public function table_name(string $table, bool $quoted = false): string
    {
        return $quoted ? '"' . $table . '"' : $table;
    }

    public static function encode(mixed $input, bool $serialized = false): mixed
    {
        return $serialized ? base64_encode(serialize($input)) : $input;
    }

    public function query(string $sql, mixed ...$params): PDOStatement|false
    {
        try {
            // PostgreSQL does not accept backtick-quoted identifiers. Refuse
            // them before SQLite sees the statement, so this provider-contract
            // test cannot false-pass by silently normalizing invalid SQL.
            if ($this->db_provider === 'postgres' && str_contains($sql, '`')) {
                $this->error = true;
                return false;
            }

            $statement = $this->pdo->prepare(
                $this->db_provider === 'sqlite' ? str_replace('`', '"', $sql) : $sql
            );
            $statement->execute($params);
            $this->error = false;
            return $statement;
        } catch (Throwable $error) {
            $this->error = true;
            return false;
        }
    }

    public function is_error(mixed $result = null): bool
    {
        return $result === false || $this->error;
    }

    public function affected_rows(PDOStatement|false $result = null): int
    {
        return $result === false || $result === null ? 0 : $result->rowCount();
    }

    public function execute(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    public function value(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    public function row(string $sql): array
    {
        return $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC) ?: [];
    }
}

class rcube_plugin {}

class rcube
{
    public static array $errors = [];

    public static function raise_error(array $error, bool $log = true, bool $terminate = false): void
    {
        self::$errors[] = $error;
    }
}

class rcmail
{
    private static self $instance;
    public TestConfig $config;
    private TestRoundcubeSqliteDb $db;

    public function __construct(string $path)
    {
        $this->config = new TestConfig();
        $this->db = new TestRoundcubeSqliteDb($path);
        self::$instance = $this;
    }

    public static function get_instance(): self
    {
        return self::$instance;
    }

    public function get_dbh(): TestRoundcubeSqliteDb
    {
        return $this->db;
    }
}

$mode = $argv[1];
$database = $argv[2];
$rcmail = new rcmail($database);
$db = $rcmail->get_dbh();

if ($mode === 'init') {
    // Roundcube 1.6.10 SQL/sqlite.initial.sql, cache_shared table and index.
    $db->execute('CREATE TABLE cache_shared (
        cache_key varchar(255) NOT NULL,
        expires datetime DEFAULT NULL,
        data text NOT NULL,
        PRIMARY KEY (cache_key)
    )');
    $db->execute('CREATE INDEX ix_cache_shared_expires ON cache_shared(expires)');
    exit(0);
}

if ($mode === 'drop-table') {
    $db->execute('DROP TABLE cache_shared');
    exit(0);
}

if ($mode === 'count') {
    echo $db->value('SELECT COUNT(*) FROM cache_shared'), "\n";
    exit(0);
}

if ($mode === 'expiry') {
    echo $db->value('SELECT expires FROM cache_shared ORDER BY cache_key DESC LIMIT 1'), "\n";
    exit(0);
}

if ($mode === 'gc') {
    $db->execute("DELETE FROM cache_shared WHERE expires < datetime('now')");
    exit(0);
}

if ($mode === 'schema') {
    echo $db->value("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'cache_shared'"), "\n";
    exit(0);
}

if ($mode === 'mint') {
    [$email, $expires, $nonce] = array_slice($argv, 3, 3);
    $payload = base64_encode(json_encode([
        'email' => $email,
        'exp' => (int) $expires,
        'nonce' => $nonce,
    ], JSON_THROW_ON_ERROR));
    echo sso_sign($payload), "\n";
    exit(0);
}

if ($mode !== 'validate' || $argc < 4) {
    fwrite(STDERR, "invalid mode or arguments\n");
    exit(2);
}

$ready = getenv('SSO_READY');
$start = getenv('SSO_START');
if ($ready !== false && $start !== false) {
    touch($ready);
    $deadline = microtime(true) + 10;
    while (!file_exists($start)) {
        if (microtime(true) >= $deadline) {
            fwrite(STDERR, "barrier timeout\n");
            exit(3);
        }
        usleep(1000);
    }
}

$publicKeyFile = getenv('SSO_PUBLIC_KEY_FILE');
if (!is_string($publicKeyFile) || $publicKeyFile === '') {
    fwrite(STDERR, "SSO_PUBLIC_KEY_FILE is required\n");
    exit(2);
}
$pluginSource = file_get_contents($argv[4]);
$testConstant = 'private const PUBLIC_KEY_FILE = ' . var_export($publicKeyFile, true) . ';';
$pluginSource = str_replace(
    "private const PUBLIC_KEY_FILE = '/etc/shcp-roundcube/sso-public-key';",
    $testConstant,
    $pluginSource,
    $replacementCount,
);
if ($replacementCount !== 1) {
    fwrite(STDERR, "fixed public-key path seam not found exactly once\n");
    exit(2);
}
// The copy runs from a scratch dir: its sibling include must name the real plugin dir.
$pluginSource = str_replace(
    "require_once __DIR__ . '/LoginLimiter.php';",
    'require_once ' . var_export(dirname(realpath($argv[4])) . '/LoginLimiter.php', true) . ';',
    $pluginSource,
    $limiterCount,
);
if ($limiterCount !== 1) {
    fwrite(STDERR, "LoginLimiter include seam not found exactly once\n");
    exit(2);
}
// Per-process path: two barrier workers run concurrently against the same
// SSO_PUBLIC_KEY_FILE dir; a shared file would let one require() a half-written
// copy (Class "shcp_sso" does not exist). file_put_contents is not atomic.
$testPlugin = dirname($publicKeyFile) . '/shcp_sso_test.' . getmypid() . '.php';
file_put_contents($testPlugin, $pluginSource);
require $testPlugin;
$method = new ReflectionMethod(shcp_sso::class, 'validate_token');
$method->setAccessible(true);
$result = $method->invoke(new shcp_sso(), $argv[3], getenv('SSO_RESERVE') !== '0');

echo $result === null ? "REJECT\n" : "ACCEPT\n";
foreach (rcube::$errors as $error) {
    fwrite(STDERR, ($error['message'] ?? 'unknown error') . "\n");
}
