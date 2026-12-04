<?php

declare(strict_types=1);

/**
 * One read-only Enom check against the live host.
 *
 * Credentials come from ENOM_UID and ENOM_TOKEN. They are not arguments, not printed, and not written to disk.
 * The only commands this process can send are GetBalance, Check, and GetDomainInfo.
 *
 * Usage, from this repository, on the billing server:
 *   ENOM_UID=... ENOM_TOKEN=... php tools/live_readonly_check.php /path/to/fossbilling name.tld existing.name.tld
 *   history -c
 */

const ENOM_LIVE_COMMANDS = ['GetBalance', 'Check', 'GetDomainInfo'];

/**
 * FOSSBilling's composer autoload does not define these. load.php does, after it reads config.php.
 * This script must not include that config file. DEBUG is set false so the logger and exception
 * classes do not walk a stack trace. PATH_CONFIG points at an empty array, not the billing config.
 */
function enom_live_define_constants(?string $fossPath = null): void
{
    if (!defined('DEBUG')) {
        define('DEBUG', false);
    }
    if ($fossPath !== null && $fossPath !== '' && !defined('PATH_ROOT')) {
        define('PATH_ROOT', $fossPath);
    }
    if (!defined('PATH_CONFIG')) {
        define('PATH_CONFIG', enom_live_private_config(sys_get_temp_dir()));
    }
}

/**
 * The empty config in a new folder only this user can open: the folder is created 0700 under
 * a random name, and the file is created 0600 and never opened if it exists. Both are removed
 * when the process ends. Any failure throws before PATH_CONFIG is set.
 */
function enom_live_private_config(string $base): string
{
    $base = rtrim($base, '/\\');
    $dir = null;
    for ($try = 0; $try < 5 && $dir === null; ++$try) {
        $candidate = $base . DIRECTORY_SEPARATOR . 'enom-live-' . bin2hex(random_bytes(12));
        if (@mkdir($candidate, 0700)) {
            $dir = $candidate;
        }
    }
    if ($dir === null || is_link($dir) || !is_dir($dir) || !@chmod($dir, 0700)) {
        throw new RuntimeException('the private config folder could not be created in ' . $base);
    }
    $file = $dir . DIRECTORY_SEPARATOR . 'config.php';
    register_shutdown_function(static function () use ($dir, $file): void {
        if (is_file($file) && !is_link($file)) {
            @unlink($file);
        }
        @rmdir($dir);
    });
    enom_live_write_new_file($file, "<?php\nreturn [];\n");

    return $file;
}

function enom_live_write_new_file(string $file, string $contents): void
{
    $handle = @fopen($file, 'x');
    if ($handle === false) {
        throw new RuntimeException('the private config file could not be created: ' . $file);
    }
    try {
        if (!@chmod($file, 0600) || @fwrite($handle, $contents) !== strlen($contents) || !@fflush($handle)) {
            throw new RuntimeException('the private config file could not be written: ' . $file);
        }
    } finally {
        fclose($handle);
    }
    clearstatcache(true, $file);
    if (is_link($file) || !is_file($file) || @file_get_contents($file) !== $contents) {
        throw new RuntimeException('the private config file could not be verified: ' . $file);
    }
}

enom_live_define_constants();

final class EnomLiveRefused extends RuntimeException
{
}

function enom_live_command_allowed(string $command): bool
{
    return in_array($command, ENOM_LIVE_COMMANDS, true);
}

function enom_live_dispatch(string $command, object $adapter, ?object $domain): mixed
{
    if (!enom_live_command_allowed($command)) {
        throw new EnomLiveRefused('command refused');
    }

    return match ($command) {
        'GetBalance' => $adapter->testApi(),
        'Check' => $adapter->isDomainAvailable($domain),
        'GetDomainInfo' => $adapter->getDomainDetails($domain),
        default => throw new EnomLiveRefused('command refused'),
    };
}

function enom_live_redact(string $text, string $uid, string $token): string
{
    if ($token !== '') {
        $text = str_replace($token, '[token]', $text);
    }
    if ($uid !== '') {
        $text = str_replace($uid, '[uid]', $text);
    }

    return preg_replace('/\b(pw|uid|password|token)=([^&\s]+)/i', '$1=[redacted]', $text) ?? $text;
}

function enom_live_error_text(Throwable $e, string $uid, string $token): string
{
    $text = $e->getMessage();
    if ($e instanceof Error) {
        $text .= ' ' . $e::class . ' ' . $e->getFile() . ':' . $e->getLine();
    }

    return enom_live_redact($text, $uid, $token);
}

/**
 * @param array{balance_ok: bool, check: string, expiry: string, ns_count: int, ns_hosts: string, registered_at_kept: bool, error: string} $row
 */
function enom_live_format(array $row): string
{
    $lines = [
        'balance_ok=' . ($row['balance_ok'] ? 'true' : 'false'),
        'check=' . $row['check'],
        'expiry=' . $row['expiry'],
        'ns=' . $row['ns_count'] . ($row['ns_hosts'] !== '' ? ' ' . $row['ns_hosts'] : ''),
        'registered_at_kept=' . ($row['registered_at_kept'] ? 'true' : 'false'),
    ];
    if ($row['error'] !== '') {
        $lines[] = 'error=' . $row['error'];
    }

    return implode("\n", $lines) . "\n";
}

function enom_live_split_domain(string $domain): array
{
    $domain = strtolower(trim($domain));
    $dot = strpos($domain, '.');
    if ($dot === false || $dot < 1 || $dot >= strlen($domain) - 1) {
        throw new EnomLiveRefused('domain must look like name.tld');
    }

    return [substr($domain, 0, $dot), substr($domain, $dot + 1)];
}

function enom_live_boot(string $fossPath): object
{
    $fossPath = rtrim($fossPath, "/\\");
    $autoload = $fossPath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('FOSSBilling vendor/autoload.php was not found');
    }
    enom_live_define_constants($fossPath);
    require_once $autoload;
    if (!class_exists(Registrar_AdapterAbstract::class, true)) {
        throw new RuntimeException('FOSSBilling Registrar_AdapterAbstract did not load');
    }
    require_once __DIR__ . '/EnomCurlClient.php';
    if (!class_exists(Registrar_Adapter_Enom::class, false)) {
        require_once dirname(__DIR__) . '/src/library/Registrar/Adapter/Enom.php';
    }
    if (class_exists(\Symfony\Component\HttpClient\HttpClient::class)) {
        return \Symfony\Component\HttpClient\HttpClient::create();
    }

    return new EnomCurlClient();
}

function enom_live_domain(string $name): Registrar_Domain
{
    [$sld, $tld] = enom_live_split_domain($name);
    $domain = new Registrar_Domain();
    $domain->setSld($sld);
    $domain->setTld($tld);
    $domain->setRegistrationTime(1710000000);

    return $domain;
}

function enom_live_ns_hosts(object $domain): array
{
    $hosts = [];
    foreach (['getNs1', 'getNs2', 'getNs3', 'getNs4'] as $method) {
        if (!method_exists($domain, $method)) {
            continue;
        }
        $value = $domain->{$method}();
        if (is_string($value) && $value !== '') {
            $hosts[] = $value;
        }
    }

    return $hosts;
}

/**
 * @return array{balance_ok: bool, check: string, expiry: string, ns_count: int, ns_hosts: string, registered_at_kept: bool, error: string}
 */
function enom_live_collect(object $adapter, string $checkName, string $existingName, string $uid, string $token): array
{
    $error = '';
    $balanceOk = false;
    try {
        $balance = enom_live_dispatch('GetBalance', $adapter, null);
        $balanceOk = is_array($balance) && !empty($balance['ok']);
        if (!$balanceOk && is_array($balance) && isset($balance['error'])) {
            $error = (string) $balance['error'];
        }
    } catch (Throwable $e) {
        $error = enom_live_error_text($e, $uid, $token);
    }

    $check = 'error';
    try {
        $checkDomain = enom_live_domain($checkName);
        $available = enom_live_dispatch('Check', $adapter, $checkDomain);
        $check = $available ? 'available' : 'taken';
    } catch (Throwable $e) {
        $check = 'error';
        $error = $error !== '' ? $error : enom_live_error_text($e, $uid, $token);
    }

    $expiry = '';
    $hosts = [];
    $kept = false;
    try {
        $existing = enom_live_domain($existingName);
        enom_live_dispatch('GetDomainInfo', $adapter, $existing);
        $exp = $existing->getExpirationTime();
        if (is_int($exp) && $exp > 0) {
            $expiry = gmdate('Y-m-d', $exp);
        }
        $hosts = enom_live_ns_hosts($existing);
        $registered = $existing->getRegistrationTime();
        $kept = $registered !== null && $registered !== 0;
    } catch (Throwable $e) {
        $error = $error !== '' ? $error : enom_live_error_text($e, $uid, $token);
    }

    return [
        'balance_ok' => $balanceOk,
        'check' => $check,
        'expiry' => $expiry,
        'ns_count' => count($hosts),
        'ns_hosts' => implode(' ', $hosts),
        'registered_at_kept' => $kept,
        'error' => enom_live_redact($error, $uid, $token),
    ];
}

function enom_live_main(array $argv): void
{
    $foss = $argv[1] ?? '';
    $checkName = $argv[2] ?? '';
    $existingName = $argv[3] ?? '';
    if ($foss === '' || $checkName === '' || $existingName === '') {
        fwrite(STDERR, "usage: php tools/live_readonly_check.php <fossbilling-path> <check-domain> <existing-domain>\n");
        exit(2);
    }
    $uid = getenv('ENOM_UID');
    $token = getenv('ENOM_TOKEN');
    if (!is_string($uid) || trim($uid) === '' || !is_string($token) || trim($token) === '') {
        fwrite(STDERR, "ENOM_UID and ENOM_TOKEN must be set in the environment\n");
        exit(2);
    }
    $uid = trim($uid);
    $token = trim($token);

    try {
        $client = enom_live_boot($foss);
        $adapter = new Registrar_Adapter_Enom(['uid' => $uid, 'pw' => $token]);
        $adapter->setHttpClient($client);
        $row = enom_live_collect($adapter, $checkName, $existingName, $uid, $token);
    } catch (EnomLiveRefused $e) {
        fwrite(STDERR, enom_live_redact($e->getMessage(), $uid, $token) . "\n");
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, enom_live_error_text($e, $uid, $token) . "\n");
        exit(1);
    }

    echo enom_live_format($row);
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    enom_live_main($argv);
}
