<?php

declare(strict_types=1);

namespace HexBadge\Services;

use HexBadge\Core\Database;
use InvalidArgumentException;
use LogicException;

/** Company grants from a validated Hermes ID token. UUIDs cross the boundary; SQL ids stay local. */
final class HermesCompanyAccess
{
    public static function enabled(): bool
    {
        return (bool) config('hermes.company_access', false);
    }

    /** Linked administrators are edited in Hermes once the integration is enabled. */
    public static function isManaged(array $user): bool
    {
        return self::enabled() && ($user['role'] ?? null) === 'admin'
            && is_string($user['hermes_sub'] ?? null) && $user['hermes_sub'] !== '';
    }

    /**
     * Only call after validating the ID token. Superadmins are global; issuer keeps its existing flow.
     * @return list<string>|null null = this role's companies are not managed through this claim
     */
    public static function fromClaims(array $claims, string $role): ?array
    {
        if (!self::enabled() || $role !== 'admin') {
            return null;
        }
        $raw = $claims['company_ids'] ?? null;
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > 1000) {
            throw new InvalidArgumentException('Missing or invalid company_ids');
        }
        $uuids = [];
        foreach ($raw as $uuid) {
            // Existing companies can have UUID v1. The catalog/DB, not the UUID version,
            // determines whether the identifier names a company this admin may access.
            if (!is_string($uuid) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $uuid)
                || $uuid === '00000000-0000-0000-0000-000000000000') {
                throw new InvalidArgumentException('Invalid company UUID');
            }
            $uuids[] = strtolower($uuid);
        }
        if (count(array_unique($uuids)) !== count($uuids)) {
            throw new InvalidArgumentException('Duplicate company UUID');
        }
        return $uuids;
    }

    /**
     * Replaces grants atomically with provisioning/role changes. Unknown or inactive companies
     * refuse the entire login; never silently truncate a grant or turn an empty list into global access.
     * @param list<string> $uuids
     * @return array{from:list<string>,to:list<string>}|null audit metadata, or null without a change
     */
    public static function sync(Database $db, int $userId, array $uuids): ?array
    {
        if (!$db->pdo()->inTransaction()) {
            throw new LogicException('Company grants must be synchronized inside provisioning');
        }
        if ($uuids === []) {
            throw new InvalidArgumentException('Missing company_ids');
        }
        $placeholders = implode(',', array_fill(0, count($uuids), '?'));
        $rows = $db->fetchAll(
            "SELECT id, uuid FROM companies WHERE is_active = 1 AND uuid IN ($placeholders) FOR UPDATE",
            $uuids
        );
        if (count($rows) !== count($uuids)) {
            throw new InvalidArgumentException('Unknown or inactive company');
        }
        $ids = [];
        foreach ($rows as $row) {
            $ids[strtolower((string) $row['uuid'])] = (int) $row['id'];
        }
        $beforeRows = $db->fetchAll(
            'SELECT c.uuid, u.company_id FROM user_companies uc JOIN companies c ON c.id = uc.company_id
             JOIN users u ON u.id = uc.user_id WHERE uc.user_id = ?
             ORDER BY (c.id = u.company_id) DESC, c.id ASC',
            [$userId]
        );
        $before = array_column($beforeRows, 'uuid');
        $beforeSet = $before;
        $afterSet = $uuids;
        sort($beforeSet);
        sort($afterSet);
        if ($beforeSet === $afterSet && (int) ($beforeRows[0]['company_id'] ?? 0) === $ids[$uuids[0]]) {
            return null;
        }
        $db->query('DELETE FROM user_companies WHERE user_id = ?', [$userId]);
        foreach ($uuids as $uuid) {
            $db->insert('user_companies', ['user_id' => $userId, 'company_id' => (int) $ids[$uuid]]);
        }
        $db->update('users', ['company_id' => (int) $ids[$uuids[0]]], 'id = ?', [$userId]);
        return ['from' => $before, 'to' => $uuids];
    }
}
