<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Support;

/** Lets a test have file operations of the file cache fail. sdk-functions.php reads it. */
final class Files
{
    /** A file can't be replaced, as on Windows while another process reads it. */
    public static bool $renameFails = false;

    /** Only the first part of a file is written. */
    public static bool $diskIsFull = false;

    /** A directory another process creates just before the next mkdir(), which fails because of it. */
    public static ?string $createdByAnotherProcess = null;

    /** The permissions the last file had when its content was written, or null if it was not there yet. */
    public static ?int $permissionsBeforeContent = null;
}
