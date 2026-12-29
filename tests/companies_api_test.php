<?php

declare(strict_types=1);

/** Hermes company catalog: real router, API auth, scopes and database. Uses only a throwaway DB. */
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
} finally {
    $db->rollBack();
}
echo "\n{$passes} passed, {$failures} failed.\n";
exit($failures === 0 ? 0 : 1);
