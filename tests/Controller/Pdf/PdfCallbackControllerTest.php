<?php

declare(strict_types=1);

namespace App\Tests\Controller\Pdf;

use App\Controller\Pdf\PdfCallbackController;
use App\Entity\Departement;
use App\Entity\PdfDocument;
use App\Entity\PdfJob;
use App\Entity\Version;
use App\Pdf\HmacSigner;
use App\Pdf\PdfStorage;
use App\Repository\PdfDocumentRepository;
use App\Repository\PdfJobRepository;
use App\Repository\VersionRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

final class PdfCallbackControllerTest extends TestCase
{
    public function testSuccessfulCallbackSyncsTableauToLatexDir(): void
    {
        $signer = new HmacSigner('secret');
        $jobRepository = $this->createMock(PdfJobRepository::class);
        $documentRepository = $this->createMock(PdfDocumentRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $versionRepository = $this->createMock(VersionRepository::class);
        $kernel = $this->createMock(KernelInterface::class);

        $tmpDir = sys_get_temp_dir() . '/test_pdf_callback_' . uniqid('', true);
        mkdir($tmpDir . '/public/latex/12/tableaux', 0777, true);
        mkdir($tmpDir . '/var/pdfs', 0777, true);
        $kernel->method('getProjectDir')->willReturn($tmpDir);

        $storage = new PdfStorage($tmpDir . '/var/pdfs');

        $job = new PdfJob('referentiel', '26', 'tableau_structure', 'html', 'hash123');
        $document = new PdfDocument('referentiel', '26', 'tableau_structure', [], 'paramshash');

        $jobRepository->expects($this->once())
            ->method('findByUuid')
            ->with('job-uuid-123')
            ->willReturn($job);

        $documentRepository->expects($this->once())
            ->method('findOneByIdentity')
            ->with('referentiel', '26', 'tableau_structure')
            ->willReturn($document);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $httpClient->expects($this->once())
            ->method('request')
            ->with('GET', 'https://remote-pdf-service/temp/doc.pdf', ['timeout' => 300])
            ->willReturn($response);

        $chunk = $this->createMock(\Symfony\Contracts\HttpClient\ChunkInterface::class);
        $chunk->method('isTimeout')->willReturn(false);
        $chunk->method('getContent')->willReturn('%PDF-1.4 test content');

        /** @var list<\Symfony\Contracts\HttpClient\ChunkInterface> $chunks */
        $chunks = [$chunk];

        $stream = new class($response, $chunks) implements ResponseStreamInterface {
            /** @var \ArrayIterator<int, \Symfony\Contracts\HttpClient\ChunkInterface> */
            private \ArrayIterator $iterator;

            /**
             * @param list<\Symfony\Contracts\HttpClient\ChunkInterface> $chunks
             */
            public function __construct(
                private readonly ResponseInterface $response,
                array $chunks
            ) {
                $this->iterator = new \ArrayIterator($chunks);
            }

            public function key(): ResponseInterface
            {
                return $this->response;
            }

            public function current(): \Symfony\Contracts\HttpClient\ChunkInterface
            {
                /** @var \Symfony\Contracts\HttpClient\ChunkInterface */
                return $this->iterator->current();
            }

            public function next(): void
            {
                $this->iterator->next();
            }

            public function rewind(): void
            {
                $this->iterator->rewind();
            }

            public function valid(): bool
            {
                return $this->iterator->valid();
            }
        };

        $httpClient->expects($this->once())
            ->method('stream')
            ->with($response)
            ->willReturn($stream);

        $entityManager->method('wrapInTransaction')
            ->willReturnCallback(function (callable $callback) {
                return $callback();
            });

        $version = $this->createMock(Version::class);
        $departement = $this->createMock(Departement::class);
        $departement->method('getNumeroAnnexe')->willReturn(12);
        $version->method('getDepartement')->willReturn($departement);

        $versionRepository->expects($this->once())
            ->method('find')
            ->with('26')
            ->willReturn($version);

        $controller = new PdfCallbackController(
            'test-bearer',
            $signer,
            $jobRepository,
            $documentRepository,
            $storage,
            $entityManager,
            $httpClient,
            new NullLogger(),
            $versionRepository,
            $kernel,
        );

        $payload = json_encode([
            'jobId' => 'job-uuid-123',
            'status' => 'success',
            'tempPdfUrl' => 'https://remote-pdf-service/temp/doc.pdf',
            'filename' => 'tableau-structure.pdf',
        ]);

        $request = Request::create('/pdf/callback', 'POST', [], [], [], [], $payload);
        $httpResponse = $controller($request);

        $this->assertSame(200, $httpResponse->getStatusCode());
        $this->assertSame('OK', $httpResponse->getContent());
        $this->assertFileExists($tmpDir . '/public/latex/12/tableaux/tableau-structure.pdf');

        // Cleanup
        $this->removeDirectoryRecursive($tmpDir);
    }

    private function removeDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = scandir($dir);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->removeDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
