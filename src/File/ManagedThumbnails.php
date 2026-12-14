<?php declare(strict_types=1);

namespace EasyAdmin\File;

use Omeka\Entity\Media;
use Omeka\File\Store\Local;
use Omeka\File\Store\StoreInterface;
use Omeka\File\TempFile;

class ManagedThumbnails
{
    protected $store;
    protected $manager;
    protected $buildFile;
    protected $http;

    public function __construct(
        StoreInterface $store,
        RegenerationThumbnailManager $manager,
        callable $buildFile,
        ManagedFileHttp $http
    ) {
        if (in_array('original', $manager->getTypes(), true)) {
            throw new ManagedFileException('The original storage prefix cannot be used for thumbnails.');
        }
        $this->store = $store;
        $this->manager = $manager;
        $this->buildFile = $buildFile;
        $this->http = $http;
    }

    /**
     * A failed probe is not evidence that the object is missing.
     */
    public function complete(string $storageId): bool
    {
        if (!$storageId) {
            throw new ManagedFileException('Missing storage ID.');
        }
        foreach ($this->manager->getTypes() as $type) {
            $key = $type . '/' . $storageId . '.jpg';
            if ($this->store instanceof Local) {
                if (!is_file($this->store->getLocalPath($key))) {
                    return false;
                }
            } elseif (!$this->http->exists($this->store->getUri($key))) {
                return false;
            }
        }
        return true;
    }

    /**
     * The managed key comes from the entity, never the ingest source.
     * Also used by DigitalObject, which need not expose media checksums.
     */
    public function regenerate($entity): void
    {
        $id = $entity->getStorageId();
        if (!$id) {
            throw new ManagedFileException('Missing storage ID.');
        }
        $extension = $entity->getExtension();
        $filename = $entity instanceof Media
            ? $entity->getFilename()
            : $id . ($extension ? '.' . $extension : '');
        $key = 'original/' . $filename;
        $local = $this->store instanceof Local;
        if ($local) {
            $path = $this->store->getLocalPath($key);
            if (!is_file($path)) {
                throw new ManagedFileException('Original not found.', 404);
            }
            if (!is_readable($path)) {
                throw new ManagedFileException('Original not readable.', 403);
            }
            foreach ($this->manager->getTypes() as $type) {
                $target = $this->store->getLocalPath($type . '/' . $id . '.jpg');
                if (file_exists($target) && !is_writable($target)) {
                    throw new ManagedFileException('Derivative not writable.');
                }
            }
        }

        /** @var TempFile $file */
        $file = ($this->buildFile)();
        // Remember the allocation separately: a borrowed local original
        // must never be passed to TempFile::delete().
        $owned = $file->getTempPath();
        if (!$owned) {
            throw new ManagedFileException('Cannot allocate a temporary file.');
        }
        try {
            if ($local) {
                $file->setTempPath($path);
            } else {
                $this->http->download(
                    $this->store->getUri($key),
                    $owned,
                    $entity instanceof Media && $entity->getSize() !== null ? (int) $entity->getSize() : null,
                    $entity instanceof Media ? $entity->getSha256() : null
                );
                if ($file->getMediaType() === 'text/html') {
                    throw new ManagedFileException('Original contains HTML.');
                }
            }
            $file->setSourceName($filename);
            $this->generate($file, $id);
        } finally {
            @unlink($owned);
        }
    }

    /**
     * Borrow the downloader's file for ingesters without managed originals.
     */
    public function fromDownload(TempFile $download, string $id): void
    {
        $file = ($this->buildFile)();
        $file->delete();
        $file->setTempPath($download->getTempPath());
        $file->setSourceName($download->getSourceName());
        $this->generate($file, $id);
    }

    private function generate(TempFile $file, string $id): void
    {
        $file->setStorageId($id);
        try {
            if (!$file->storeThumbnails()) {
                throw new ManagedFileException('Cannot create thumbnails.');
            }
        } catch (ManagedFileException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // SDK exceptions may include signed URLs. Some puts may have
            // completed already; never delete existing objects on failure.
            throw new ManagedFileException('Generation or upload failed. The set may be incomplete.');
        } finally {
            $this->manager->cleanup();
        }
    }
}
