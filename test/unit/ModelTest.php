<?php

declare(strict_types=1);

namespace NeuroSYS\Test\Unit;

use NeuroSYS\Exception\ReleaseVerificationException;
use NeuroSYS\Model\Format;
use NeuroSYS\Model\Genre;
use NeuroSYS\Model\Link\HostedFile;
use NeuroSYS\Model\MusicalKey;
use NeuroSYS\Model\Platform;
use NeuroSYS\Model\Release;
use NeuroSYS\Model\ReleaseFormat;
use Phpanta\Support\Collection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Release::class)]
#[CoversClass(Format::class)]
#[CoversClass(ReleaseFormat::class)]
#[CoversClass(MusicalKey::class)]
#[CoversClass(Genre::class)]
#[CoversClass(Platform::class)]
#[CoversClass(HostedFile::class)]
final class ModelTest extends TestCase
{
    /**
     * @param Format ...$formats
     * @return Release
     */
    private function release(Format ...$formats): Release
    {
        return new Release(
            title:       'ill.',
            bpm:         140,
            key:         MusicalKey::DSharpMinor,
            genre:       Genre::Dubstep,
            description: 'second single',
            cover:       null,
            formats:     new Collection(Format::class)->with(...$formats),
        );
    }

    // ───────────────────────────── Release ─────────────────────────────

    /**
     * @return void
     */
    public function testFindFormatReturnsTheMatchingFormat(): void
    {
        $release = $this->release(
            new Format(ReleaseFormat::FLAC, new HostedFile('ill/ill..flac')),
            new Format(ReleaseFormat::MP3, new HostedFile('ill/ill..mp3')),
        );

        self::assertSame(ReleaseFormat::MP3, $release->findFormat(ReleaseFormat::MP3)?->type);
    }

    /**
     * @return void
     */
    public function testFindFormatReturnsNullForAFormatThisReleaseDoesNotHave(): void
    {
        self::assertNull($this->release(new Format(ReleaseFormat::FLAC))->findFormat(ReleaseFormat::OGG));
    }

    /**
     * The segment never reaches findFormat() as a string any more: DownloadController resolves it
     * with ReleaseFormat::tryFrom() first, so a path like this is a null before the lookup happens.
     *
     * @return void
     */
    public function testAUrlSegmentThatIsNotAFormatResolvesToNothing(): void
    {
        self::assertNull(ReleaseFormat::tryFrom('../../etc/passwd'));
    }

    /**
     * @return void
     */
    public function testRejectsANonPositiveBpm(): void
    {
        $this->expectException(ReleaseVerificationException::class);
        $this->expectExceptionMessageIsOrContains('bpm must be greater than 0');

        new Release('t', 0, MusicalKey::CMajor, Genre::Dubstep, 'd', null, new Collection(Format::class));
    }

    /**
     * @return void
     */
    public function testRejectsACollectionOfTheWrongType(): void
    {
        $this->expectException(ReleaseVerificationException::class);

        new Release('t', 140, MusicalKey::CMajor, Genre::Dubstep, 'd', null, new Collection(Genre::class));
    }

    /**
     * A staged release declares the format but not its link yet; DownloadController keys
     * its 503 branch off exactly this being null.
     *
     * @return void
     */
    public function testAFormatDeclaredWithoutALinkHasANullLink(): void
    {
        self::assertNull($this->release(new Format(ReleaseFormat::FLAC))->findFormat(ReleaseFormat::FLAC)?->link);
    }

    // ─────────────────────────── ReleaseFormat ───────────────────────────

    /**
     * @return iterable
     */
    public static function losslessProvider(): iterable
    {
        yield [ReleaseFormat::FLAC, true];
        yield [ReleaseFormat::WAV, true];
        yield [ReleaseFormat::AIFF, true];
        yield [ReleaseFormat::STEMS, true];
        yield [ReleaseFormat::MP3, false];
        yield [ReleaseFormat::OGG, false];
    }

    /**
     * @param ReleaseFormat $format
     * @param bool $expected
     * @return void
     */
    #[DataProvider('losslessProvider')]
    public function testIsLossless(ReleaseFormat $format, bool $expected): void
    {
        self::assertSame($expected, $format->isLossless());
    }

    /**
     * @return void
     */
    public function testEveryFormatHasANonEmptyLabelAndALowercaseUrlSafeValue(): void
    {
        foreach (ReleaseFormat::cases() as $format) {
            self::assertNotSame('', $format->label());
            self::assertMatchesRegularExpression('/^[a-z0-9]+$/', $format->value);
        }
    }

    /**
     * @return iterable
     */
    public static function mimeTypeProvider(): iterable
    {
        yield [ReleaseFormat::FLAC, 'audio/flac'];
        yield [ReleaseFormat::WAV, 'audio/wav'];
        yield [ReleaseFormat::MP3, 'audio/mpeg'];
        yield [ReleaseFormat::AIFF, 'audio/aiff'];
        yield [ReleaseFormat::OGG, 'audio/ogg'];
        yield [ReleaseFormat::STEMS, 'application/octet-stream'];
    }

    /**
     * The type a file in each format is uploaded as. Stems are an archive of several sounds rather
     * than one, so they have no audio type and go as bytes.
     *
     * @param ReleaseFormat $format
     * @param string $expected
     * @return void
     */
    #[DataProvider('mimeTypeProvider')]
    public function testEachFormatIsSentAsItsOwnType(ReleaseFormat $format, string $expected): void
    {
        self::assertSame($expected, $format->mimeType()->render());
    }

    // ───────────────────── MusicalKey / Genre ─────────────────────

    /**
     * @return void
     */
    public function testThereAreExactlyTwentyFourKeys(): void
    {
        self::assertCount(24, MusicalKey::cases());
    }

    /**
     * @return void
     */
    public function testKeyAndGenreValuesAreUniqueAndNonEmpty(): void
    {
        foreach ([MusicalKey::cases(), Genre::cases()] as $cases) {
            $values = array_map(static fn($c) => $c->value, $cases);
            self::assertSame($values, array_unique($values));
            self::assertNotContains('', $values);
        }
    }

    // ───────────────────────────── Platform ─────────────────────────────

    /**
     * @return void
     */
    public function testEveryPlatformHasALabelDisplayNameAndVendoredIcon(): void
    {
        foreach (Platform::cases() as $platform) {
            self::assertNotSame('', $platform->label(), "{$platform->value} has no label");
            self::assertNotSame('', $platform->displayName(), "{$platform->value} has no display name");
            self::assertGreaterThan(0, $platform->iconHeight(), "{$platform->value} has no height");
        }
    }

    /**
     * Icons are vendored, never hot-linked — a remote URL here would fire a request to the
     * platform on page load and make us a joint controller (CJEU C-40/17, "Fashion ID").
     *
     * @return void
     */
    public function testEveryPlatformIconIsALocalPathAndTheFileExists(): void
    {
        foreach (Platform::cases() as $platform) {
            $src = $platform->iconSrc();

            self::assertStringStartsWith('/assets/img/brand/', $src, "{$platform->value} icon is not vendored");
            self::assertStringNotContainsString('//', substr($src, 1), "{$platform->value} icon looks remote");
            self::assertFileExists(
                NEUROSYS_ROOT . '/public' . $src,
                "{$platform->value} icon is referenced but not committed",
            );
        }
    }

    // ──────────────────────────── HostedFile ────────────────────────────

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostedFileProvider(): iterable
    {
        yield 'two dots' => ['ill/ill..flac', '/files/ill/ill..flac'];
        yield 'a space'  => ['ill/ill. cover.png', '/files/ill/ill.%20cover.png'];
        // A '#' left as it is would end the path there, and ask for "140 D".
        yield 'a hash'   => ['ill/140 D#Min ill.zip', '/files/ill/140%20D%23Min%20ill.zip'];
    }

    /**
     * @param string $path
     * @param string $url
     * @return void
     */
    #[DataProvider('hostedFileProvider')]
    public function testAHostedFileIsServedUnderFilesWithItsNameEncoded(string $path, string $url): void
    {
        self::assertSame($url, new HostedFile($path)->url());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badPathProvider(): iterable
    {
        yield 'empty'            => [''];
        yield 'no slug'          => ['ill..flac'];
        yield 'no name'          => ['ill/'];
        yield 'absolute'         => ['/ill/ill..flac'];
        yield 'climbs out'       => ['../ill..flac'];
        yield 'climbs from slug' => ['ill/../x.flac'];
        yield 'a dotfile'        => ['ill/.htaccess'];
        yield 'a directory more' => ['ill/wav/ill..wav'];
        yield 'a whole url'      => ['https://my.hidrive.com/x'];
        yield 'a backslash'      => ['ill/a\\b.flac'];
        yield 'newline'          => ["ill/ill..flac\n"];
        yield 'unicode'          => ['ill/é.flac'];
    }

    /**
     * @param string $path
     * @return void
     */
    #[DataProvider('badPathProvider')]
    public function testRejectsAPathThatIsNotASlugAndAName(string $path): void
    {
        $this->expectException(ReleaseVerificationException::class);
        new HostedFile($path);
    }

    /**
     * A narrower collection is still a collection of formats.
     *
     * The guard asks `is_a()` rather than `!==`, so a `Collection` of any subclass of
     * {@link Format} is accepted — {@link Release::verify()} carries the argument, which is that
     * the collection's immutability is what makes covariance sound here. `Format` is the only one
     * of the element types those guards name that is not `final`, so this is the only property on
     * which the direction is reachable at all.
     *
     * @return void
     */
    public function testAReleaseAcceptsASubclassOfWhatItsFormatsHold(): void
    {
        $format = new readonly class (ReleaseFormat::FLAC) extends Format {};

        $release = new Release(
            title:       'ill.',
            bpm:         140,
            key:         MusicalKey::DSharpMinor,
            genre:       Genre::Dubstep,
            description: 'second single',
            cover:       null,
            formats:     new Collection($format::class)->with($format),
        );

        self::assertSame($format, $release->findFormat(ReleaseFormat::FLAC));
    }

    /**
     * The other direction, which had no test at all: an unrelated element type is still refused.
     *
     * @return void
     */
    public function testAReleaseRefusesFormatsThatAreNotFormats(): void
    {
        $this->expectException(ReleaseVerificationException::class);
        $this->expectExceptionMessage('Release::formats must be a Collection of \\Format.');

        new Release(
            title:       'ill.',
            bpm:         140,
            key:         MusicalKey::DSharpMinor,
            genre:       Genre::Dubstep,
            description: 'second single',
            cover:       null,
            formats:     new Collection(HostedFile::class),
        );
    }
}
