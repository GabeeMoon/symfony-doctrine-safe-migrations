<?php
declare(strict_types=1);
namespace App\Controller;

use App\Service\CustomerStore;
use App\Service\MigrationRunner;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MigrationController
{
    public function __construct(
        private CustomerStore $store,
        private MigrationRunner $migrations,
    ) {}

    #[Route('/', name: 'home', methods: ['GET'])]
    public function home(): Response
    {
        $html = file_get_contents(\dirname(__DIR__, 2).'/templates/ui.html');
        return new Response((string) $html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    #[Route('/api/status', name: 'api_status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return new JsonResponse($this->store->status());
    }

    #[Route('/api/verify', name: 'api_verify', methods: ['GET'])]
    public function verify(): JsonResponse
    {
        return new JsonResponse($this->store->verify() + ['counts' => $this->store->counts()]);
    }

    #[Route('/api/backfill', name: 'api_backfill', methods: ['POST'])]
    public function backfill(Request $request): JsonResponse
    {
        $batch = (int) ($this->payload($request)['batchSize'] ?? 5);
        try {
            $result = $this->store->backfillBatch($batch);
        } catch (\DomainException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409);
        }
        return new JsonResponse($result + ['status' => $this->store->status()]);
    }

    #[Route('/api/customers', name: 'api_customers_create', methods: ['POST'])]
    public function createCustomer(Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        try {
            $customer = $this->store->createCustomer(
                (string) ($payload['fullName'] ?? ''),
                (string) ($payload['email'] ?? '')
            );
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        } catch (\DomainException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409);
        }
        return new JsonResponse($customer + ['status' => $this->store->status()], 201);
    }

    #[Route('/api/contract', name: 'api_contract', methods: ['POST'])]
    public function contract(): JsonResponse
    {
        $status = $this->store->status();
        if (!$status['readyToContract']) {
            return new JsonResponse([
                'error' => 'Not ready to contract: backfill must be complete with 0 mismatches first.',
                'status' => $status,
            ], 409);
        }
        $run = $this->migrations->migrateTo(MigrationRunner::CONTRACT);
        return new JsonResponse(['migration' => $run, 'status' => $this->store->status()], 0 === $run['exitCode'] ? 200 : 500);
    }

    #[Route('/api/rollback', name: 'api_rollback', methods: ['POST'])]
    public function rollback(): JsonResponse
    {
        if ('contracted' !== $this->store->stage()) {
            return new JsonResponse(['error' => 'Rollback target is the expand stage; current stage is '.$this->store->stage().'.'], 409);
        }
        $run = $this->migrations->migrateTo(MigrationRunner::EXPAND);
        return new JsonResponse(['migration' => $run, 'status' => $this->store->status()], 0 === $run['exitCode'] ? 200 : 500);
    }

    /** Demo reset: get back to expand stage with 12 legacy-shaped rows. */
    #[Route('/api/reset', name: 'api_reset', methods: ['POST'])]
    public function reset(): JsonResponse
    {
        $stage = $this->store->stage();
        if ('contracted' === $stage || 'legacy' === $stage || 'not-installed' === $stage) {
            $run = $this->migrations->migrateTo(MigrationRunner::EXPAND);
            if (0 !== $run['exitCode']) {
                return new JsonResponse(['error' => 'Migration to expand failed.', 'migration' => $run], 500);
            }
        }
        $seeded = $this->store->seedDemo();
        return new JsonResponse(['seeded' => $seeded, 'status' => $this->store->status()]);
    }

    /** @return array<string,mixed> */
    private function payload(Request $request): array
    {
        $decoded = json_decode($request->getContent(), true);
        return \is_array($decoded) ? $decoded : [];
    }
}
