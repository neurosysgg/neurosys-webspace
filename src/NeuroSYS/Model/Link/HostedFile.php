<?php

declare(strict_types=1);

namespace NeuroSYS\Model\Link;

use NeuroSYS\Exception\ReleaseVerificationException;

/**
 * The HostedFile class. A release's file on this server, addressed by its path under `/files/`:
 * the release's slug, then the file's own name — `ill/ill..flac`.
 *
 * **A static file, not a route**: the web server sends it, and nothing of the site runs for it.
 * The files are not in the repository. A server has them mounted or copied at
 * `public/files/{slug}/`; where they are missing, a cover falls back to the placeholder and a
 * download is a 404. See docs/releases.md.
 */
final readonly class HostedFile implements FileLink
{
    /** Where the files are served, from the webroot. */
    private const string BASE = '/files/';

    /**
     * A slug, one slash, a file name: no directory below the release's own, no name that starts
     * with a dot, and nothing that is not printable ASCII.
     *
     * Enforced so a mistyped path fails loudly when the data file loads, rather than as a 404 when
     * a visitor clicks, and so that no path in the file climbs out of `/files/`.
     */
    private const string PATH_PATTERN = '#^[a-z0-9][a-z0-9-]*/[A-Za-z0-9][A-Za-z0-9 ._\#!&+,\'()-]*\z#';

    /**
     * Constructs an instance of {@link self}.
     *
     * @param string $path The file under `/files/`, e.g. 'ill/ill..flac', as it is named on disk.
     *
     * @throws ReleaseVerificationException if it is not a slug and a file name.
     */
    public function __construct(public string $path)
    {
        $this->verify();
    }

    /**
     * @return string
     */
    public function url(): string
    {
        // Each part on its own, so the slash between them stays one; a name's '#' must not.
        [$slug, $name] = explode('/', $this->path);

        return self::BASE . $slug . '/' . rawurlencode($name);
    }

    /**
     *
     * @return void
     * @throws ReleaseVerificationException
     */
    private function verify(): void
    {
        if (preg_match(self::PATH_PATTERN, $this->path) !== 1) {
            throw new ReleaseVerificationException(sprintf(
                "HostedFile::path must be a release's slug and a file name, like 'ill/ill..flac', got '%s'.",
                $this->path,
            ));
        }
    }
}
