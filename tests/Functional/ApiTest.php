<?php
declare(strict_types=1);
namespace App\Tests\Functional;

use App\Service\MigrationRunner;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ApiTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $container->get(Connection::class)->close();
        $dbFile = \dirname(__DIR__, 2).'/var/test.db';
        if (file_exists($dbFile)) {
            unlink($dbFile);
        }
        $container->get(MigrationRunner::class)->migrateTo(MigrationRunner::EXPAND);
    }

    /** @return array<string,mixed> */
    private function json(string $method, string $uri, ?array $payload = null): array
    {
        $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json'],
            null === $payload ? null : json_encode($payload));
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    public function testUiLoads(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('without downtime', (string) $this->client->getResponse()->getContent());
    }

    public function testFullFlowThroughHttp(): void
    {
        $reset = $this->json('POST', '/api/reset');
        self::assertSame(12, $reset['seeded']);
        self::assertSame(12, $reset['status']['counts']['pending']);

        // Contract too early: 409, nothing dropped.
        $early = $this->json('POST', '/api/contract');
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('expand', $early['status']['stage']);

        $batch = $this->json('POST', '/api/backfill', ['batchSize' => 5]);
        self::assertSame(5, $batch['processed']);
        self::assertSame(7, $batch['remaining']);

        $this->json('POST', '/api/backfill', ['batchSize' => 500]);
        $verify = $this->json('GET', '/api/verify');
        self::assertSame(12, $verify['checked']);
        self::assertSame(0, $verify['mismatches']);

        $created = $this->json('POST', '/api/customers', ['fullName' => 'Marina Lopes Prado', 'email' => 'marina@example.com']);
        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertContains('full_name', $created['written']);
        self::assertContains('first_name', $created['written']);

        $contract = $this->json('POST', '/api/contract');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('contracted', $contract['status']['stage']);
        self::assertNotContains('full_name', $contract['status']['columns']);
        self::assertSame(13, $contract['status']['counts']['total']);

        $rollback = $this->json('POST', '/api/rollback');
        self::assertSame('expand', $rollback['status']['stage']);
        self::assertContains('full_name', $rollback['status']['columns']);
    }

    public function testValidationAndDuplicateEmail(): void
    {
        $this->json('POST', '/api/reset');
        $this->json('POST', '/api/customers', ['fullName' => 'X', 'email' => 'not-an-email']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        $this->json('POST', '/api/customers', ['fullName' => 'Ana Beatriz Souza', 'email' => 'ana.souza@example.com']);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
    }
}
