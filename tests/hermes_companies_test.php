<?php

declare(strict_types=1);

/** Loaded by: php tests/auth_db_test.php company-access (same DB safety guard and OIDC helpers). */

use HexBadge\Admin\Controllers\UserController;
use HexBadge\Admin\Controllers\CompanyController;
use HexBadge\Core\Auth;
use HexBadge\Core\CSRF;
use HexBadge\Models\User;
use HexBadge\Services\HermesClient;

$auditStart = auditMark();
[$pem, $jwks] = testKey();
$dir = cacheDir($jwks);
$client = new HermesClient($fakeFetch, $dir);
register_shutdown_function(static function () use ($auditStart, $dir, $envFile): void {
    cleanup($auditStart);
    removeDir($dir);
    @unlink($envFile);
});

$company = static fn (int $active = 1): array => ['uuid' => $uuid = uuid4(), 'id' => db()->insert('companies', [
    'uuid' => $uuid, 'name' => 'hbtest company', 'is_active' => $active,
])];
$a = $company();
$b = $company();
$inactive = $company(0);
$base = ['sub' => uuid4(), 'email' => 'companies' . MARK, 'roles' => ['admin']];

$invalidClaims = [
    'absent' => null, 'empty' => [], 'scalar' => $a['uuid'], 'malformed UUID' => ['bad'],
    'SQL id instead of UUID' => [$a['id']], 'object instead of list' => ['id' => $a['uuid']],
    'duplicate UUID' => [$a['uuid'], strtoupper($a['uuid'])], 'too many' => array_fill(0, 1001, $a['uuid']),
    'unknown company' => [uuid4()], 'inactive company' => [$inactive['uuid']],
    'nil UUID' => ['00000000-0000-0000-0000-000000000000'],
    'partially valid' => [$a['uuid'], uuid4()],
];
foreach ($invalidClaims as $case => $value) {
    $mark = auditMark();
    $claims = $value === null ? $base : ['company_ids' => $value] + $base;
    $response = hermesLogin($client, $pem, $claims);
    check('admin company claim: ' . $case . ' denies login without provisioning', loggedInTo($response, '/login')
        && !isset($_SESSION['user_id']) && userBy('hermes_sub', $base['sub']) === null
        && (audited($mark, 'user.login.failed')['reason'] ?? null) === 'invalid_companies');
}

$mark = auditMark();
$response = hermesLogin($client, $pem, ['company_ids' => [strtoupper($b['uuid']), $a['uuid']]] + $base);
$admin = userBy('hermes_sub', $base['sub']);
check('admin JIT maps signed UUIDs to companies and bypasses the waiting page', loggedInTo($response, '/admin')
    && $admin !== null && User::companyIds((int) $admin['id']) === [$b['id'], $a['id']] && !Auth::awaitingCompany());
check('first signed company becomes the primary and both enter the session', (int) $admin['company_id'] === $b['id']
    && Auth::companyId() === $b['id'] && Auth::companyIds() === [$b['id'], $a['id']]);
check('company provisioning is audited with UUIDs', (audited($mark, 'user.hermes.companies_changed')['to'] ?? null) === [$b['uuid'], $a['uuid']]);

$mark = auditMark();
hermesLogin($client, $pem, ['company_ids' => [$a['uuid']]] + $base);
check('next login replaces grants and primary instead of accumulating access', User::companyIds((int) $admin['id']) === [$a['id']]
    && Auth::companyIds() === [$a['id']] && Auth::companyId() === $a['id']);
check('admin can open an assigned company and is refused an unassigned company',
    (new CompanyController())->edit(req('GET', '/admin/companies/' . $a['uuid'] . '/edit'), $a['uuid'])->status() === 200
    && (new CompanyController())->edit(req('GET', '/admin/companies/' . $b['uuid'] . '/edit'), $b['uuid'])->status() === 403);
check('removed grants are audited', (audited($mark, 'user.hermes.companies_changed')['from'] ?? null) === [$b['uuid'], $a['uuid']]);
$mark = auditMark();
hermesLogin($client, $pem, ['company_ids' => [$a['uuid']]] + $base);
check('unchanged grants do not create change audit events', audited($mark, 'user.hermes.companies_changed') === null);
db()->update('users', ['company_id' => null], 'id = ?', [(int) $admin['id']]);
hermesLogin($client, $pem, ['company_ids' => [$a['uuid']]] + $base);
check('an existing pivot cannot leave a managed admin with a global null primary',
    Auth::companyId() === $a['id'] && (int) userBy('id', (string) $admin['id'])['company_id'] === $a['id']);

$candidateSub = uuid4();
$candidateId = makeUser(['email' => 'company-link' . MARK]);
User::setCompanies($candidateId, [$b['id']]);
$response = hermesLogin($client, $pem, ['sub' => $candidateSub, 'email' => 'company-link' . MARK,
    'name' => 'Must roll back', 'roles' => ['admin'], 'company_ids' => [uuid4()]]);
$candidate = userBy('id', (string) $candidateId);
check('invalid catalog reference rolls back account linking, claims and existing grants', loggedInTo($response, '/login')
    && $candidate['hermes_sub'] === null && $candidate['role'] === 'issuer' && $candidate['name'] !== 'Must roll back'
    && User::companyIds($candidateId) === [$b['id']]);

// A local superadmin can inspect a managed administrator, but cannot overwrite Hermes grants.
$superId = makeUser(['email' => 'company-super' . MARK, 'role' => 'superadmin']);
freshSession();
Auth::login((array) userBy('id', (string) $superId), '192.0.2.55');
$controller = new UserController();
$response = $controller->edit(req('GET', '/admin/users/' . $admin['uuid'] . '/edit'), $admin['uuid']);
check('managed administrator company page explains Hermes authority without a form', $response->status() === 200
    && str_contains($response->body(), 'se gestionan desde Hermes') && !str_contains($response->body(), 'company_ids['));
$response = $controller->update(req('POST', '/admin/users/' . $admin['uuid'], [
    '_csrf' => CSRF::token(), 'company_ids' => [$b['id']],
]), $admin['uuid']);
check('direct local company updates cannot bypass Hermes', $response->status() === 403 && User::companyIds((int) $admin['id']) === [$a['id']]);

$issuerSub = uuid4();
$response = hermesLogin($client, $pem, ['sub' => $issuerSub, 'email' => 'company-issuer' . MARK]);
$issuer = userBy('hermes_sub', $issuerSub);
check('issuer retains its current provisioning and waiting-company behavior', loggedInTo($response, '/admin') && $issuer['role'] === 'issuer' && Auth::awaitingCompany());
User::setCompanies((int) $issuer['id'], [$b['id']]);
hermesLogin($client, $pem, ['sub' => $issuerSub, 'email' => 'company-issuer' . MARK, 'company_ids' => [$a['uuid']]]);
check('issuer claim does not replace its existing local company grants', Auth::companyIds() === [$b['id']]);

hermesLogin($client, $pem, ['sub' => $base['sub'], 'email' => $base['email'], 'roles' => ['superadmin']]);
check('superadmin login needs no company list and remains global', Auth::isSuperadmin() && !Auth::awaitingCompany());
$future = $company();
check('superadmin can open a company created after login',
    (new CompanyController())->edit(req('GET', '/admin/companies/' . $future['uuid'] . '/edit'), $future['uuid'])->status() === 200);

// Switching back to admin reapplies the signed subset.
hermesLogin($client, $pem, ['company_ids' => [$b['uuid']]] + $base);
check('superadmin to admin applies only the assigned subset', Auth::role() === 'admin' && Auth::companyIds() === [$b['id']]);

$legacyUuid = '123e4567-e89b-12d3-a456-426614174000';
$legacyId = db()->insert('companies', ['uuid' => $legacyUuid, 'name' => 'hbtest company', 'is_active' => 1]);
$response = hermesLogin($client, $pem, ['company_ids' => [$legacyUuid]] + $base);
check('a signed legacy UUID v1 selects its existing company without rewriting the UUID', loggedInTo($response, '/admin')
    && Auth::companyIds() === [$legacyId] && Auth::companyId() === $legacyId
    && db()->fetchColumn('SELECT uuid FROM companies WHERE id = ?', [$legacyId]) === $legacyUuid);

// Regression: the only local superadmin must become the scoped admin Hermes requested.
$restore = db()->fetchAll("SELECT id, updated_at FROM users WHERE role='superadmin' AND is_active=1 AND id<>?", [(int) $admin['id']]);
db()->update('users', ['role' => 'superadmin', 'company_id' => null], 'id = ?', [(int) $admin['id']]);
try {
    foreach ($restore as $row) {
        db()->update('users', ['is_active' => 0], 'id = ?', [$row['id']]);
    }
    $mark = auditMark();
    $response = hermesLogin($client, $pem, ['company_ids' => [$a['uuid']]] + $base);
    check('the last superadmin becomes admin with exactly the company signed by Hermes', loggedInTo($response, '/admin')
        && Auth::role() === 'admin' && Auth::companyIds() === [$a['id']]
        && userBy('id', (string) $admin['id'])['role'] === 'admin'
        && (int) db()->fetchColumn("SELECT COUNT(*) FROM users WHERE role='superadmin' AND is_active=1") === 0
        && (audited($mark, 'user.role.changed')['to'] ?? null) === 'admin');
    check('the demoted last superadmin cannot open another company or global administration',
        (new CompanyController())->edit(req('GET', '/admin/companies/' . $b['uuid'] . '/edit'), $b['uuid'])->status() === 403
        && (new CompanyController())->index(req('GET', '/admin/companies'))->status() === 403);
} finally {
    foreach ($restore as $row) {
        db()->query('UPDATE users SET is_active=1, updated_at=? WHERE id=?', [$row['updated_at'], $row['id']]);
    }
}
echo "\n{$passes} passed, {$failures} failed.\n";
