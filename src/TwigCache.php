<?php

namespace Streekomroep;

use Timber\Loader;
use Twig\Cache\FilesystemCache;

/**
 * Keeps compiled Twig templates on disk, where opcache can hold them.
 *
 * The folder is outside the theme. WordPress deletes the theme folder during an update, and stops halfway when a
 * request writes a file in it at that moment.
 */
class TwigCache extends FilesystemCache
{
    private const string FOLDER = WP_CONTENT_DIR . '/cache/streekomroep-twig/';

    private string $build;
    private array $failed = [];

    public function __construct()
    {
        // A deploy can bring templates that are older than the compiled ones, so each build gets its own folder.
        // Compiled templates call the filters and functions from Site.php, so an edit there counts as a build too.
        $theme = get_template_directory();
        $this->build = (string) max(filemtime($theme . '/vendor/composer/autoload_real.php'), filemtime($theme . '/src/Site.php'));

        parent::__construct(self::FOLDER . $this->build, self::FORCE_BYTECODE_INVALIDATION);
    }

    /** Without write access or disk space, Twig runs the template it just compiled from memory. */
    public function write(string $key, string $content): void
    {
        try {
            parent::write($key, $content);
        } catch (\RuntimeException) {
            $this->failed[$key] = true;
            // A full disk leaves the temporary file of every attempt behind.
            array_map(unlink(...), glob($key . '?*'));
        }
    }

    public function load(string $key): void
    {
        // Twig loads a template right after writing it. After a failed write, that file is still the outdated one.
        if (!isset($this->failed[$key])) {
            parent::load($key);
        }
    }

    public function removeOldBuilds(): void
    {
        foreach (glob(self::FOLDER . '*', GLOB_ONLYDIR) as $folder) {
            if (basename($folder) !== $this->build) {
                Loader::rrmdir($folder);
            }
        }
    }
}
