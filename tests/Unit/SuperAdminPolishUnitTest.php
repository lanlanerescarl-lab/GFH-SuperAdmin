<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\Config\Config;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Http\Middleware\RequireGroupMiddleware;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\OrganizationContractReader;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Support\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Super Admin polish unit tests:
 * - OrganizationContractReader::invalidate() clears per-slug memoized results so re-reads hit the DB.
 * - RequireGroupMiddleware preserves query parameters in the ?next= sign-in redirect.
 */
final class SuperAdminPolishUnitTest extends TestCase
{
    private string $logFile = '';

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/gfh-sa-polish-' . bin2hex(random_bytes(4)) . '.log';
    }

    protected function tearDown(): void
    {
        if ($this->logFile !== '' && is_file($this->logFile)) {
            @unlink($this->logFile);
        }
    }

    public function testRequireGroupMiddlewarePreservesQueryStringInNextRedirect(): void
    {
        $middleware = new RequireGroupMiddleware();
        $request = new Request('GET', '/superadmin/audit', [
            'organization' => 'core',
            'page' => '2',
        ]);

        $response = $middleware($request, static fn (): Response => Response::text('ok'));

        self::assertSame(302, $response->status());
        $location = (string) $response->header('location');
        self::assertSame(
            '/superadmin/sign-in?next=%2Fsuperadmin%2Faudit%3Forganization%3Dcore%26page%3D2',
            $location,
        );
    }

    public function testOrganizationContractReaderInvalidateClearsMemoizedResult(): void
    {
        $appKey = 'base64:' . base64_encode(random_bytes(32));
        $cipher = OrganizationReaderFactory::encodeCiphertext(
            SecretBox::fromEncodedKey($appKey)->encrypt('postgresql://gfh_reader:secret@db.fnb.internal:5432/org_db'),
        );

        $coreStmt = $this->createStub(\PDOStatement::class);
        $coreStmt->method('execute')->willReturn(true);
        $coreStmt->method('fetch')->willReturn([
            'id' => '00000000-0000-0000-0000-000000000001',
            'slug' => 'fnb',
            'reader_connection_encrypted' => $cipher,
        ]);

        $corePdo = $this->createStub(\PDO::class);
        $corePdo->method('prepare')->willReturn($coreStmt);

        $contractCalls = 0;
        $orgStmt = $this->createStub(\PDOStatement::class);
        $orgStmt->method('execute')->willReturn(true);
        $orgStmt->method('fetch')->willReturnCallback(static function () use (&$contractCalls): array {
            ++$contractCalls;

            return [
                'contract_version' => 1,
                'as_of' => '2026-12-14T12:00:00Z',
                'org_migration_version' => $contractCalls,
            ];
        });

        $orgPdo = $this->createStub(\PDO::class);
        $orgPdo->method('prepare')->willReturn($orgStmt);

        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($corePdo),
            new Config(['APP_ENV' => 'testing', 'APP_KEY' => $appKey]),
            new Logger($this->logFile),
            static fn (ConnectionString $c, string $s): \PDO => $orgPdo,
        );

        $reader = new OrganizationContractReader($factory, new Logger($this->logFile));

        $first = $reader->contractInfo('fnb');
        self::assertTrue($first->isOk());
        self::assertSame(1, $first->data['org_migration_version']);

        // Memoized hit does not re-query.
        $second = $reader->contractInfo('fnb');
        self::assertSame(1, $second->data['org_migration_version']);

        // Invalidate forces a fresh read.
        $reader->invalidate('fnb');
        $third = $reader->contractInfo('fnb');
        self::assertTrue($third->isOk());
        self::assertSame(2, $third->data['org_migration_version']);
    }
}
