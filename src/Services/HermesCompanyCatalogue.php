<?php

declare(strict_types=1);

namespace HexBadge\Services;

use HexBadge\Core\Logger;
use HexBadge\Core\RateLimiter;
use HexBadge\Core\Request;
use HexBadge\Models\Company;

/** Machine credential for the read-only Hermes catalog, independent of any person's role. */
final class HermesCompanyCatalogue
{
    /**
     * null = use the normal, user-owned API key authorization instead.
     * @return array<string,mixed>|null
     */
    public static function read(Request $request): ?array
    {
        $expected = strtolower((string) config('hermes.companies_token_sha256', ''));
        if ($expected === '') {
            return null;
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $expected)) {
            return ['status' => 503, 'error' => ['code' => 'CATALOGUE_NOT_CONFIGURED', 'message' => 'El catálogo no está configurado correctamente']];
        }
        $token = $request->bearerToken();
        if ($token === null || !hash_equals($expected, hash('sha256', $token))) {
            return null;
        }
        if (!(new RateLimiter())->check('integration:hermes-companies', 'api', (int) config('rate_limit.api', 100), 60)) {
            return ['status' => 429, 'error' => ['code' => 'RATE_LIMITED', 'message' => 'Demasiadas solicitudes']];
        }
        Logger::audit('api.request', null, null, null, ['path' => $request->uri(), 'integration' => 'hermes-company-catalogue'], null, $request->ip(), $request->userAgent());
        return ['status' => 200, 'data' => Company::activeCatalog()];
    }
}
