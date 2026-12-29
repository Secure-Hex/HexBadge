<?php

declare(strict_types=1);

/** Hermes company catalog: real router, API auth, scopes and database. Uses only a throwaway DB. */
const MACHINE_TOKEN = 'hxc_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
$machine = ($argv[1] ?? '') === 'machine';
$envFile = (string) tempnam(sys_get_temp_dir(), 'hb-catalogue-env-');
$baseEnv = is_readable(dirname(__DIR__) . '/.env') ? file_get_contents(dirname(__DIR__) . '/.env') : '';
file_put_contents($envFile, $baseEnv . "\nHERMES_COMPANIES_TOKEN_SHA256=" . ($machine ? hash('sha256', MACHINE_TOKEN) : '') . "\n");
define('HEXBADGE_ENV_FILE', $envFile);
register_shutdown_function(static function () use ($envFile): void { @unlink($envFile); });
require dirname(__DIR__) . '/src/bootstrap.php';

if (env('APP_ENV', 'production') !== 'testing') {
    fwrite(STDERR, "Refusing to run: use APP_ENV=testing and a throwaway database.\n");
    exit(1);
}
restore_exception_handler();

use HexBadge\Core\Database;
use HexBadge\Core\Request;
use HexBadge\Core\Response;
use HexBadge\Core\Router;
use HexBadge\Services\ApiKeyService;

$passes = $failures = 0;
function check(string $name, bool $ok): void
{
    global $passes, $failures;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . "\n";
    $ok ? $passes++ : $failures++;
}

function catalog(?string $key = null, string $method = 'GET', string $path = '/api/v1/companies'): Response
{
    $router = new Router();
    require BASE_PATH . '/src/Admin/routes.php';
    $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '192.0.2.52'];
    if ($key !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $key;
    }
    return $router->dispatch(new Request([], [], [], $server));
}

$db = Database::getInstance();
$db->beginTransaction();
try {
    $user = static fn (string $role, ?int $company = null): int => $db->insert('users', [
        'uuid' => uuid4(), 'name' => 'Catalog test', 'email' => uuid4() . '@catalog.invalid',
        'role' => $role, 'is_active' => 1, 'company_id' => $company,
    ]);
    $company = static fn (string $name, int $active = 1): int => $db->insert('companies', [
        'uuid' => uuid4(), 'name' => $name, 'is_active' => $active, 'smtp_password' => 'must-not-be-returned',
    ]);
    // The temporary DB may have other fixtures: compare the whole active catalog below.
    $a = $company('Catalog A');
    $b = $company('Catalog B');
    $inactive = $company('Catalog hidden', 0);
    $legacyUuid = '123e4567-e89b-12d3-a456-426614174000';
    $db->insert('companies', ['uuid' => $legacyUuid, 'name' => 'Catalog legacy UUID v1', 'is_active' => 1]);
    $admin = $user('superadmin');
    $keys = new ApiKeyService();
    $key = $keys->generate($admin, 'Hermes catalog', ['companies:read'])['key'];

    check('missing bearer is 401', catalog()->status() === 401);
    check('unknown bearer is 401', catalog('hxb_unknown')->status() === 401);
    check('a badge read key cannot read the catalog', catalog($keys->generate($admin, 'other scope', ['badges:read'])['key'])->status() === 403);
    check('an unassigned issuer is not a global administrator', catalog($keys->generate($user('issuer'), 'issuer', ['companies:read'])['key'])->status() === 403);
    check('a company administrator cannot read the global catalog', catalog($keys->generate($user('admin', $a), 'company', ['companies:read'])['key'])->status() === 403);
    check('a company-bound superadmin key is refused', catalog($keys->generate($user('superadmin', $a), 'bound', ['companies:read'])['key'])->status() === 403);

    $response = catalog($key);
    $body = json_decode($response->body(), true);
    check('a dedicated global key reads the active catalog', $response->status() === 200 && ($body['success'] ?? false) === true
        && $body['data'] === $db->fetchAll('SELECT uuid AS id, name FROM companies WHERE is_active = 1 ORDER BY name, uuid'));
    check('only UUID and name are exposed', array_reduce($body['data'] ?? [], static fn (bool $ok, array $row): bool => $ok && array_keys($row) === ['id', 'name'], true)
        && !str_contains($response->body(), 'must-not-be-returned'));
    check('inactive companies are not exposed', !in_array($db->fetchColumn('SELECT uuid FROM companies WHERE id = ?', [$inactive]), array_column($body['data'], 'id'), true));
    check('legacy UUID v1 companies are exposed without changing their identifiers', in_array($legacyUuid, array_column($body['data'], 'id'), true));
    check('the catalog key cannot read templates', catalog($key, 'GET', '/api/v1/templates')->status() === 403);
    check('catalog has no POST route', catalog($key, 'POST')->status() === 404);
    $expired = $keys->generate($admin, 'expired', ['companies:read'], date('Y-m-d H:i:s', time() - 60))['key'];
    check('expired key is refused', catalog($expired)->status() === 401);
    $db->update('users', ['is_active' => 0], 'id = ?', [$admin]);
    check('deactivated owner is refused', catalog($key)->status() === 401);
    $db->update('users', ['is_active' => 1], 'id = ?', [$admin]);
    $db->query('UPDATE companies SET is_active = 0');
    check('empty catalog is a successful empty list', (json_decode(catalog($key)->body(), true)['data'] ?? null) === []);
    if ($machine) {
        $db->query('UPDATE companies SET is_active = 1 WHERE id IN (?, ?)', [$a, $b]);
        $db->update('users', ['role' => 'admin', 'company_id' => $a], 'id = ?', [$admin]);
        $response = catalog(MACHINE_TOKEN);
        check('machine catalog works after the last global owner becomes a company admin',
            (int) $db->fetchColumn("SELECT COUNT(*) FROM users WHERE role='superadmin' AND company_id IS NULL AND is_active=1") === 0
            && $response->status() === 200 && count(json_decode($response->body(), true)['data']) === 2);
        check('ordinary API keys still cannot widen a company admin to the global catalog', catalog($key)->status() === 403);
        $db->query('UPDATE users SET is_active = 0');
        check('machine catalog is independent of every human account activation state', catalog(MACHINE_TOKEN)->status() === 200);
        check('a wrong machine credential is refused', catalog(MACHINE_TOKEN . 'x')->status() === 401);
        check('machine credential cannot access the general API', catalog(MACHINE_TOKEN, 'GET', '/api/v1/templates')->status() === 401);
        check('machine credential has no catalog write route', catalog(MACHINE_TOKEN, 'POST')->status() === 404);
        check('machine access is audited without the credential or a human API key',
            (int) $db->fetchColumn("SELECT COUNT(*) FROM audit_logs WHERE api_key_id IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.integration')) = 'hermes-company-catalogue'") > 0
            && (int) $db->fetchColumn('SELECT COUNT(*) FROM api_keys WHERE key_hash = ?', [hash('sha256', MACHINE_TOKEN)]) === 0);
        $limit = (int) config('rate_limit.api', 100);
        for ($attempt = 0; $attempt <= $limit; $attempt++) {
            $limited = catalog(MACHINE_TOKEN);
            if ($limited->status() !== 200) {
                break;
            }
        }
        check('machine catalog applies the API rate limit', $limited->status() === 429);
    }
} finally {
    $db->rollBack();
}
echo "\n{$passes} passed, {$failures} failed.\n";
exit($failures === 0 ? 0 : 1);
