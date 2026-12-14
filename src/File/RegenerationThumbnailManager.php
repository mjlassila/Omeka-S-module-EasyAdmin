<?php declare(strict_types=1);

namespace EasyAdmin\File;

use Omeka\File\TempFile;
use Omeka\File\Thumbnailer\ThumbnailerInterface;
use Omeka\File\ThumbnailManager;

/**
 * TempFile::storeThumbnails() creates all derivatives before the first put().
 * On a failed put, core doesn't unlink the remaining files. Track only paths
 * returned by this invocation's configured thumbnailer, never scan temp_dir.
 */
class RegenerationThumbnailManager extends ThumbnailManager
{
    protected $paths = [];

    public function buildThumbnailer()
    {
        return new class(parent::buildThumbnailer(), $this->paths) implements ThumbnailerInterface {
            private $thumbnailer;
            private $paths;
            private $source;

            public function __construct(ThumbnailerInterface $thumbnailer, array &$paths)
            {
                $this->thumbnailer = $thumbnailer;
                $this->paths = &$paths;
            }

            public function setSource(TempFile $source)
            {
                $this->source = $source->getTempPath();
                $this->thumbnailer->setSource($source);
            }

            public function setOptions(array $options)
            {
                $this->thumbnailer->setOptions($options);
            }

            public function create($strategy, $constraint, array $options = [])
            {
                $path = $this->thumbnailer->create($strategy, $constraint, $options);
                if (!$path || $path === $this->source) {
                    throw new ManagedFileException('Invalid thumbnail output path.');
                }
                $this->paths[] = $path;
                return $path;
            }
        };
    }

    public function cleanup(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->paths = [];
    }
}
