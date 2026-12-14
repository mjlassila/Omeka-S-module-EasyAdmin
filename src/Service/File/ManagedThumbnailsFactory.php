<?php declare(strict_types=1);

namespace EasyAdmin\Service\File;

use EasyAdmin\File\ManagedFileHttp;
use EasyAdmin\File\ManagedThumbnails;
use EasyAdmin\File\RegenerationThumbnailManager;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Omeka\File\TempFile;

class ManagedThumbnailsFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $config = $services->get('Config');
        $store = $services->get('Omeka\File\Store');
        $manager = new RegenerationThumbnailManager($services);
        // As in TempFileFactory::build(), with cleanup scoped to this job.
        $buildFile = static function () use ($services, $config, $store, $manager) {
            return new TempFile(
                $config['temp_dir'],
                $services->get('Omeka\File\MediaTypeMap'),
                $store,
                $manager,
                $services->get('Omeka\File\Validator')
            );
        };
        return new ManagedThumbnails($store, $manager, $buildFile, new ManagedFileHttp($config['http_client'] ?? []));
    }
}
