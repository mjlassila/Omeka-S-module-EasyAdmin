<?php declare(strict_types=1);

namespace EasyAdminTest\Integration;

use AnyCloud\Service\File\Store\AllasFactory;
use AnyCloud\Service\File\Store\AwsFactory;
use AnyCloud\Service\File\Store\WasabiFactory;
use EasyAdmin\File\ManagedThumbnails;
use EasyAdmin\Job\FileDerivative;
use EasyAdmin\Service\File\ManagedThumbnailsFactory;
use EasyAdminTest\EasyAdminTestTrait;
use Omeka\Api\Request;
use Omeka\Entity\Item;
use Omeka\Entity\Job;
use Omeka\Entity\Media;
use Omeka\File\TempFileFactory;
use Omeka\Stdlib\ErrorStore;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Opt-in, loopback-only test against AnyCloud and a disposable Moto bucket.
 * See docs/thumbnail-regeneration.md. Never use a production database.
 */
class AnyCloudTest extends AbstractHttpControllerTestCase
{
    use EasyAdminTestTrait;

    public function testRegeneration(): void
    {
        $path = getenv('ANYCLOUD_DIR');
        $this->assertDirectoryExists($path . '/vendor');
        $this->assertNotEmpty(getenv('SAMPLE_DIR'));
        $samples = glob(getenv('SAMPLE_DIR') . '/sample.*');
        $this->assertNotEmpty($samples);
        $loader = require $path . '/vendor/autoload.php';
        $loader->addPsr4('AnyCloud\\', $path . '/src');

        $this->loginAdmin();
        $services = clone $this->getApplicationServiceLocator();
        $services->setAllowOverride(true);
        $config = $services->get('Config');
        $adapter = getenv('ANYCLOUD_ADAPTER') ?: 'aws';
        $factoryClass = ['aws' => AwsFactory::class, 'wasabi' => WasabiFactory::class, 'allas' => AllasFactory::class][$adapter];
        $config['file_store'][$adapter] = [
            'key' => 'test',
            'secret' => 'test',
            'endpoint' => 'http://127.0.0.1:5017',
            'region' => 'us-east-1',
            'bucket' => 'easyadmin-test',
        ];
        $dir = sys_get_temp_dir() . '/easyadmin-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $config['temp_dir'] = $dir;
        $services->setService('Config', $config);
        $store = (new $factoryClass())($services, 'AnyCloud\\File\\Store\\' . ucfirst($adapter));
        $services->setService('Omeka\File\Store', $store);
        $factory = new TempFileFactory($services);
        $services->setService('Omeka\File\TempFileFactory', $factory);
        $services->setService(ManagedThumbnails::class, (new ManagedThumbnailsFactory())($services, ManagedThumbnails::class));
        $em = $this->getEntityManager();
        $item = $em->find(Item::class, $this->createItem()->id());
        $originals = [];
        foreach ($samples as $sample) {
            $media = new Media();
            $media->setItem($item);
            $media->setOwner($item->getOwner());
            $media->setIngester('upload');
            $media->setRenderer('file');
            $media->setSource(basename($sample));
            $media->setIsPublic(true);
            $media->setCreated(new \DateTime());
            $file = $factory->build();
            $file->setSourceName(basename($sample));
            copy($sample, $file->getTempPath());
            $errors = new ErrorStore();
            $file->mediaIngestFile($media, new Request('create', 'media'), $errors);
            $this->assertFalse($errors->hasErrors(), basename($sample));
            $this->assertTrue($media->hasThumbnails(), basename($sample));
            $em->persist($media);
            $em->flush();
            $id = $media->getStorageId();
            $key = 'original/' . $media->getFilename();
            $originals[$media->getId()] = [$key, $id, hash_file('sha256', $sample)];
            $this->assertFileDoesNotExist($this->getBasePath() . '/' . $key);
            $this->assertSame($media->getSha256(), hash_file('sha256', $store->getUri($key)));
            foreach (['large', 'medium', 'square'] as $type) {
                $this->assertNotFalse(getimagesize($store->getUri("$type/$id.jpg")));
            }
            $store->delete("medium/$id.jpg");
            $this->assertFalse($services->get(ManagedThumbnails::class)->complete($id));
        }

        // Check a second missing-only pass with all objects present.
        foreach (['missing', 'missing', 'all'] as $pass => $mode) {
            if ($mode === 'all') {
                $config['thumbnails']['types']['medium']['constraint'] = 120;
                $services->setService('Config', $config);
                $services->setService(ManagedThumbnails::class, (new ManagedThumbnailsFactory())($services, ManagedThumbnails::class));
            }
            $job = new Job();
            $job->setClass(FileDerivative::class);
            $job->setArgs([
                'process' => 'files_derivative',
                'media_ids' => implode(' ', array_keys($originals)),
                'ingesters_rebuild' => ['has_original'],
                'thumbnails_to_create' => $mode,
            ]);
            $job->setStatus(Job::STATUS_IN_PROGRESS);
            $em->persist($job);
            $em->flush();
            $instance = new class($job, $services) extends FileDerivative {
                public $rows;

                protected function messageResultFile()
                {
                    $this->rows = file($this->filepath, FILE_IGNORE_NEW_LINES);
                    unlink($this->filepath);
                    return $this;
                }
            };
            $instance->perform();
            $this->assertCount(count($originals) + 1, $instance->rows);
            $expected = $services->get('MvcTranslator')->translate($pass === 1 ? 'Skipped' : 'Yes');
            foreach (array_slice($instance->rows, 1) as $row) {
                $this->assertSame($expected, explode("\t", $row)[6]);
            }
            $em->clear();
            foreach ($originals as $mediaId => [$key, $id, $hash]) {
                $media = $em->find(Media::class, $mediaId);
                $this->assertTrue($media->hasThumbnails());
                $this->assertSame($id, $media->getStorageId());
                $this->assertSame($hash, hash_file('sha256', $store->getUri($key)));
                $this->assertFileDoesNotExist($this->getBasePath() . '/' . $key);
                foreach ($config['thumbnails']['types'] as $type => $options) {
                    $info = getimagesize($store->getUri("$type/$id.jpg"));
                    $this->assertSame('image/jpeg', $info['mime']);
                    $this->assertSame($options['constraint'], max($info[0], $info[1]));
                }
            }
            $this->assertSame([], glob($dir . '/*'));
            $em->remove($em->find(Job::class, $job->getId()));
            $em->flush();
        }
        rmdir($dir);
        $this->cleanupResources();
        $this->logout();
    }
}
