<?php declare(strict_types=1);

namespace EasyAdmin\File;

/**
 * Only safe, URI-free diagnostics may be passed to the job log.
 */
class ManagedFileException extends \RuntimeException
{
}
