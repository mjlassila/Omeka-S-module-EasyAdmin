<?php declare(strict_types=1);

namespace EasyAdminTest\Job;

use EasyAdmin\File\ManagedFileException;
use EasyAdmin\File\ManagedThumbnails;
use EasyAdmin\Job\FileDerivative;
use EasyAdmin\Job\FileDerivativeBulkUpload;
use EasyAdminTest\EasyAdminTestTrait;
use Omeka\Entity\Media;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Tests for the loop of the job FileDerivative.
 */
class FileDerivativeTest extends AbstractHttpControllerTestCase
{
    use EasyAdminTestTrait;

    /**
     * More than one batch of the job.
     */
    const TOTAL = FileDerivative::SQL_LIMIT + 5;

    /**
     * @var string[]
     */
    protected $files = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->logout();
        parent::tearDown();
    }

    /**
     * Each media is processed once and the job ends, even when the processed
     * media leave the filter (missing thumbnails) and the batches are full.
     *
     * Version 3.4.42 skipped media and looped forever: the count of a lazy
     * collection ignores the limit, so it never reaches zero.
     */
    public function testEachMediaIsProcessedOnceAndTheJobEnds(): void
    {
        $mediaIds = $this->createMediaWithoutThumbnails(self::TOTAL);

        $services = $this->getApplicationServiceLocator();
        $entityManager = $services->get('Omeka\EntityManager');

        $writer = new \Laminas\Log\Writer\Mock();
        $services->get('Omeka\Logger')->addWriter($writer);

        $job = new \Omeka\Entity\Job();
        $job->setClass(FileDerivative::class);
        $job->setArgs([
            'process' => 'files_derivative',
            'original_without_thumbnails' => true,
            'media_ids' => min($mediaIds) . '-' . max($mediaIds),
        ]);
        $job->setStatus(\Omeka\Entity\Job::STATUS_IN_PROGRESS);
        $entityManager->persist($job);
        $entityManager->flush();

        // A regression would loop forever: fail instead of hanging the suite.
        set_time_limit(120);
        try {
            $instance = new FileDerivative($job, $services);
            $instance->perform();
        } finally {
            set_time_limit(0);
            $filepath = (new \ReflectionProperty($instance, 'filepath'));
            $filepath->setAccessible(true);
            if ($filepath->getValue($instance)) {
                $this->files[] = $filepath->getValue($instance);
            }
            $entityManager = $services->get('Omeka\EntityManager');
            $entityManager->remove($entityManager->merge($job));
            $entityManager->flush();
        }

        $processed = [];
        $ended = false;
        foreach ($writer->events as $event) {
            $message = (string) $event['message'];
            if (strpos($message, 'creating derivative files.') !== false) {
                $processed[] = $event['extra']['media_id'];
            } elseif (strpos($message, 'End of the creation of derivative files') === 0) {
                $ended = true;
            }
        }

        $this->assertTrue($ended);
        sort($processed);
        $this->assertSame($mediaIds, $processed);
    }

    public function testMissingModeProbesFlaggedMediaAndContinuesAfterErrors(): void
    {
        $ids = $this->createMediaWithoutThumbnails(4);
        $em = $this->getEntityManager();
        $storageIds = [];
        foreach ($ids as $index => $id) {
            $media = $em->find(Media::class, $id);
            $media->setHasThumbnails($index !== 1);
            $media->setSize(123);
            $media->setSha256(str_repeat('a', 64));
            $storageIds[] = $media->getStorageId();
        }
        $em->flush();
        $service = $this->createMock(ManagedThumbnails::class);
        $service->expects($this->exactly(4))->method('complete')
            ->willReturnCallback(function ($storageId) use ($storageIds) {
                if ($storageId === $storageIds[0]) {
                    throw new ManagedFileException('Derivative check failed (HTTP 403).');
                }
                return $storageId === $storageIds[2];
            });
        $attempts = [];
        $service->expects($this->exactly(2))->method('regenerate')
            ->willReturnCallback(function ($media) use (&$attempts) {
                $attempts[] = $media->getId();
                if (count($attempts) === 1) {
                    throw new \RuntimeException('signed?secret');
                }
            });
        $writer = new \Laminas\Log\Writer\Mock();
        $this->getService('Omeka\Logger')->addWriter($writer);
        $this->runDerivative($service, $ids, ['thumbnails_to_create' => 'missing']);
        $this->assertSame([$ids[1], $ids[3]], $attempts);
        foreach ($ids as $index => $id) {
            $media = $em->find(Media::class, $id);
            $this->assertSame($storageIds[$index], $media->getStorageId());
            $this->assertTrue($media->hasOriginal());
            $this->assertSame($index !== 1, $media->hasThumbnails());
            $this->assertSame('upload', $media->getIngester());
            $this->assertSame('file', $media->getRenderer());
            $this->assertSame('jpg', $media->getExtension());
            $this->assertSame('image/jpeg', $media->getMediaType());
            $this->assertSame(123, (int) $media->getSize());
            $this->assertSame(str_repeat('a', 64), $media->getSha256());
        }
        foreach ($writer->events as $event) {
            $this->assertStringNotContainsString('secret', (string) $event['message']);
            if (isset($event['extra']['succeed'])) {
                $summary = $event['extra'];
            }
        }
        $this->assertSame(2, $summary['failed']);
        $this->assertSame(1, $summary['succeed']);
        $this->assertSame(1, $summary['existing']);
    }

    public function testMissingOnlyRepairsStoredDigitalObjectFlagBeforeSkipping(): void
    {
        // Exercise the same rebuild call as processDigitalObjects() without
        // requiring the optional module. Media exposes the same flag and ID.
        $entity = new Media();
        $entity->setStorageId('stored-object');
        $entity->setHasOriginal(true);
        $entity->setHasThumbnails(false);

        $service = $this->createMock(ManagedThumbnails::class);
        $service->expects($this->exactly(2))->method('complete')->with('stored-object')->willReturn(true);
        $service->expects($this->never())->method('regenerate');
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->expects($this->once())->method('persist')->with($this->identicalTo($entity));

        $job = new class(new \Omeka\Entity\Job(), $this->getApplicationServiceLocator()) extends FileDerivative {
            public function rebuildMissing($entity, $service, $em): bool
            {
                $this->thumbnails = $service;
                $this->entityManager = $em;
                return $this->rebuild($entity, true);
            }
        };

        $this->assertFalse($job->rebuildMissing($entity, $service, $em));
        $this->assertTrue($entity->hasThumbnails());
        // A second pass still skips the files and needs no further write.
        $this->assertFalse($job->rebuildMissing($entity, $service, $em));
    }

    public function testForcedRegenerationRespectsFlagFilterAndStop(): void
    {
        $ids = $this->createMediaWithoutThumbnails(3);
        $em = $this->getEntityManager();
        $em->find(Media::class, $ids[0])->setHasThumbnails(true);
        $em->flush();
        $service = $this->createMock(ManagedThumbnails::class);
        $service->expects($this->never())->method('complete');
        $service->expects($this->once())->method('regenerate')
            ->with($this->callback(fn ($media) => $media->getId() === $ids[1]));
        $this->runDerivative($service, $ids, [
            'thumbnails_to_create' => 'all',
            'original_without_thumbnails' => true,
        ], 1);
        $em->clear();
        $this->assertTrue($em->find(Media::class, $ids[1])->hasThumbnails());
        $this->assertFalse($em->find(Media::class, $ids[2])->hasThumbnails());
    }

    public function testDeferredFakeJobTransitionsEvenOnFailure(): void
    {
        $ids = $this->createMediaWithoutThumbnails(2);
        $em = $this->getEntityManager();
        foreach ($ids as $id) {
            $media = $em->find(Media::class, $id);
            $media->setIngester('bulk_upload');
        }
        $em->flush();
        $services = clone $this->getApplicationServiceLocator();
        $services->setAllowOverride(true);
        $service = $this->createMock(ManagedThumbnails::class);
        $service->expects($this->exactly(2))->method('regenerate')
            ->willReturnCallback(function ($media) use ($ids) {
                if ($media->getId() === $ids[0]) {
                    throw new ManagedFileException('Original not found.', 404);
                }
            });
        $services->setService(ManagedThumbnails::class, $service);
        $job = new \Omeka\Entity\Job();
        $job->setArgs(['item_id' => $media->getItem()->getId(), 'ingester' => 'bulk_upload', 'only_missing' => true]);
        (new FileDerivativeBulkUpload($job, $services))->perform();
        $em->clear();
        foreach ($ids as $index => $id) {
            $media = $em->find(Media::class, $id);
            $this->assertSame('bulk_uploaded', $media->getIngester());
            $this->assertSame($index === 1, $media->hasThumbnails());
        }
    }

    public function testYoutubeWithoutManagedOriginalUsesDownloader(): void
    {
        $ids = $this->createMediaWithoutThumbnails(1);
        $em = $this->getEntityManager();
        $media = $em->find(Media::class, $ids[0]);
        $media->setHasOriginal(false);
        $media->setIngester('youtube');
        $media->setData(['id' => 'example']);
        $em->flush();
        $service = $this->createMock(ManagedThumbnails::class);
        $service->expects($this->never())->method('regenerate');
        $file = $this->getService('Omeka\File\TempFileFactory')->build();
        $service->expects($this->once())->method('fromDownload')->with($file, $media->getStorageId());
        $downloader = $this->createMock(\Omeka\File\Downloader::class);
        $downloader->expects($this->once())->method('download')
            ->with('https://img.youtube.com/vi/example/0.jpg')->willReturn($file);
        $this->runDerivative($service, $ids, ['ingesters_rebuild' => ['youtube']], null, $downloader);
        $this->assertFileDoesNotExist($file->getTempPath());
        $this->assertTrue($em->find(Media::class, $ids[0])->hasThumbnails());
    }

    private function runDerivative(ManagedThumbnails $service, array $ids, array $args, ?int $limit = null, $downloader = null): void
    {
        $services = clone $this->getApplicationServiceLocator();
        $services->setAllowOverride(true);
        $services->setService(ManagedThumbnails::class, $service);
        if ($downloader) {
            $services->setService('Omeka\File\Downloader', $downloader);
        }
        $job = new \Omeka\Entity\Job();
        $job->setArgs($args + ['media_ids' => implode(' ', $ids), 'ingesters_rebuild' => ['has_original']]);
        $job->setStatus(\Omeka\Entity\Job::STATUS_IN_PROGRESS);
        $instance = new class($job, $services) extends FileDerivative {
            public $limit;

            public function shouldStop()
            {
                return $this->limit !== null && $this->limit-- === 0;
            }

            protected function messageResultFile()
            {
                unlink($this->filepath);
                return $this;
            }
        };
        $instance->limit = $limit;
        $instance->perform();
    }

    /**
     * Create media with an original jpeg file and without thumbnails.
     *
     * @return int[]
     */
    protected function createMediaWithoutThumbnails(int $total): array
    {
        $entityManager = $this->getEntityManager();
        $basePath = $this->getBasePath();
        $item = $entityManager->find(\Omeka\Entity\Item::class, $this->createItem()->id());

        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        imagedestroy($image);

        $medias = [];
        for ($i = 0; $i < $total; $i++) {
            $storageId = 'easyadmin_test_' . bin2hex(random_bytes(8));
            $file = $basePath . '/original/' . $storageId . '.jpg';
            file_put_contents($file, $jpeg);
            $this->files[] = $file;
            $media = new \Omeka\Entity\Media();
            $media->setItem($item);
            $media->setOwner($item->getOwner());
            $media->setIngester('upload');
            $media->setRenderer('file');
            $media->setStorageId($storageId);
            $media->setExtension('jpg');
            $media->setMediaType('image/jpeg');
            $media->setSource($storageId . '.jpg');
            $media->setHasOriginal(true);
            $media->setHasThumbnails(false);
            $media->setIsPublic(true);
            $media->setCreated(new \DateTime('now'));
            $entityManager->persist($media);
            $medias[] = $media;
        }
        $entityManager->flush();

        foreach (array_keys($this->getService('Config')['thumbnails']['types']) as $type) {
            foreach ($medias as $media) {
                $this->files[] = $basePath . '/' . $type . '/' . $media->getStorageId() . '.jpg';
            }
        }

        $ids = array_map(fn ($media) => $media->getId(), $medias);
        sort($ids);
        return $ids;
    }
}
