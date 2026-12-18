<?php

declare(strict_types=1);

namespace Rustybar;

/**
 * The old config file config/rustybar.php of rustybar-laravel 0.1 calls
 * Rustybar\Release::fromGit(). This class keeps that file working, so an
 * upgrade does not break the config load. Version 1.0.0 removes it.
 *
 * @deprecated Use Mothtrap\Release.
 */
final class Release
{
    public static function fromGit(string $projectRoot): ?string
    {
        return \Mothtrap\Release::fromGit($projectRoot);
    }
}
