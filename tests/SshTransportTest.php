<?php

declare(strict_types=1);

namespace Porta\SshPlugin\Tests;

use PHPUnit\Framework\TestCase;
use Porta\Filesystem\RemoteEntry;
use Porta\Filesystem\RemoteFile;
use Porta\Filesystem\RemoteSpec;
use Porta\Filesystem\RemoteStamp;
use Porta\SshPlugin\SshTransport;
use Porta\Tests\Support\MeetsTheStructuralVerbs;
use Porta\Tests\Support\PreservesPath;
use Porta\Tests\Support\Probe;
use Porta\Tests\Support\TempProject;

/**
 * The scripts the server runs, run for real — by `sh`, with a fake ssh that
 * drops the destination — so the quoting, the stamps and the conflict check
 * are the ones a server would see.
 */
final class SshTransportTest extends TestCase
{
    use MeetsTheStructuralVerbs;
    use PreservesPath;

    private const string FAKE_SSH = __DIR__.'/fixtures/fake-ssh';

    private TempProject $server;
    /** Held for the test's length: dropped, a TempProject deletes its tree — and the commands put on PATH with it. */
    private ?TempProject $bin = null;
    private SshTransport $transport;

    protected function setUp(): void
    {
        $this->server = new TempProject(['README.md' => "# hi\n", 'src/App.php' => "<?php\n", "it's a \"name\" with spaces.txt" => 'quoted']);
        $this->transport = new SshTransport(new RemoteSpec('ssh', 'example.org', $this->server->dir), '/tmp', self::FAKE_SSH);
    }

    private function transportUnderTest(): SshTransport
    {
        return $this->transport;
    }

    private function serverUnderTest(): TempProject
    {
        return $this->server;
    }

    public function testItListsADirectory(): void
    {
        $entries = $this->answer(fn (\Closure $done) => $this->transport->list('', $done));

        $this->assertIsArray($entries);
        $byName = [];
        foreach ($entries as $entry) {
            $this->assertInstanceOf(RemoteEntry::class, $entry);
            $byName[$entry->name] = $entry;
        }
        \ksort($byName);
        $this->assertSame(['README.md', 'it\'s a "name" with spaces.txt', 'src'], \array_keys($byName));
        $this->assertTrue($byName['src']->isDir);
        $this->assertFalse($byName['README.md']->isDir);
        $this->assertEquals($this->stampOf($this->server, relative: 'README.md'), $byName['README.md']->stamp);
    }

    public function testListingAMissingDirectorySaysWhy(): void
    {
        $answer = $this->answer(fn (\Closure $done) => $this->transport->list('nope', $done));

        $this->assertIsString($answer);
        $this->assertStringContainsString('nope', $answer);
    }

    public function testItFetchesAFileWithItsStamp(): void
    {
        $file = $this->answer(fn (\Closure $done) => $this->transport->fetch('it\'s a "name" with spaces.txt', $done));

        $this->assertInstanceOf(RemoteFile::class, $file);
        $this->assertSame('quoted', $file->bytes);
        $this->assertEquals($this->stampOf($this->server, relative: 'it\'s a "name" with spaces.txt'), $file->stamp);
    }

    public function testAFileWhoseContentStartsLikeAStampIsStillItsContent(): void
    {
        $this->server->write('odd.txt', content: "12 34\nmore\n");

        $file = $this->answer(fn (\Closure $done) => $this->transport->fetch('odd.txt', $done));

        $this->assertInstanceOf(RemoteFile::class, $file);
        $this->assertSame("12 34\nmore\n", $file->bytes);
    }

    public function testItWalksTheWholeTreeSkippingWhatItIsTold(): void
    {
        $this->server->write('vendor/x/Skipped.php', content: '');
        $this->server->write('deep/er/Found.php', content: '<?php');
        $this->server->write('lib/vendor/Nested.php', content: '');

        $entries = $this->answer(fn (\Closure $done): bool => $this->transport->walk('', ['vendor', "it's"], $done));

        $this->assertIsArray($entries);
        $byPath = [];
        foreach ($entries as $entry) {
            $this->assertInstanceOf(RemoteEntry::class, $entry);
            $byPath[$entry->name] = $entry;
        }
        \ksort($byPath);
        $this->assertSame(
            ['README.md', 'deep', 'deep/er', 'deep/er/Found.php', 'it\'s a "name" with spaces.txt', 'lib', 'src', 'src/App.php'],
            \array_keys($byPath),
            'a skipped name is skipped at any depth — as a directory only',
        );
        $this->assertTrue($byPath['deep/er']->isDir);
        $this->assertEquals($this->stampOf($this->server, relative: 'deep/er/Found.php'), $byPath['deep/er/Found.php']->stamp);
    }

    /** A path is pruned by find, not listed and dropped: a folder of its name elsewhere, and one a glob would match, stay. */
    public function testItPrunesAPathAndNothingElseOfItsName(): void
    {
        $this->server->write('lib/deps/x/Skipped.php', content: '');
        $this->server->write('lib/deps[1]/Kept.php', content: '');
        $this->server->write('lib/depsx/Kept.php', content: '');
        $this->server->write('src/lib/deps/Kept.php', content: '');
        $this->server->write('g[1]/Skipped.php', content: '');

        $entries = $this->answer(fn (\Closure $done): bool => $this->transport->walkSkipping('', [], ['lib/deps', 'g[1]'], $done));

        $this->assertIsArray($entries);
        $names = \array_map(static fn (RemoteEntry $entry): string => $entry->name, $entries);
        \sort($names);
        $this->assertSame(
            [
                'README.md',
                'it\'s a "name" with spaces.txt',
                'lib',
                'lib/deps[1]',
                'lib/deps[1]/Kept.php',
                'lib/depsx',
                'lib/depsx/Kept.php',
                'src',
                'src/App.php',
                'src/lib',
                'src/lib/deps',
                'src/lib/deps/Kept.php',
            ],
            $names,
        );
    }

    public function testAWalkWithNothingToSkipAndOneThatFails(): void
    {
        $this->assertCount(4, (array) $this->answer(fn (\Closure $done): bool => $this->transport->walk('', [], $done)));
        $this->assertIsString($this->answer(fn (\Closure $done): bool => $this->transport->walk('nope', [], $done)));
    }

    /**
     * One folder nobody may read leaves the rest of the walk standing. GNU find
     * (a Linux server's) prints the rest and exits 1 over it; this Mac's BSD
     * find takes the script's other branch, so a find that answers as GNU's
     * does stands in for it.
     */
    public function testAWalkPassesOverAFolderItMayNotRead(): void
    {
        $bin = new TempProject();
        $bin->write(
            'find',
            content: "#!/bin/sh\ncase \"$*\" in *'-maxdepth 0'*) exit 0;; esac\nprintf 'f\\t5\\t1700000000.0\\tREADME.md\\0d\\t0\\t1700000000.0\\tsrc\\0'\necho \"find: './mysql-data': Permission denied\" >&2\nexit 1\n",
        );
        \chmod($bin->path('find'), permissions: 0o755);
        \putenv('PATH='.$bin->dir.':'.(string) \getenv('PATH'));

        $entries = $this->answer(fn (\Closure $done): bool => $this->transport->walk('', [], $done));

        $this->assertIsArray($entries, 'not refused');
        $this->assertCount(2, $entries, 'everything it printed is kept');
    }

    public function testACommandRunsInTheProjectsDirectoryOnTheServer(): void
    {
        $this->server->write('sub/x.txt', content: "it's here");

        $command = $this->transport->remoteCommand(['grep', '-rlF', '--', "it's", 'sub']);

        $this->assertSame([self::FAKE_SSH, '-o', 'BatchMode=yes'], \array_slice($command, offset: 0, length: 3));
        $this->assertSame("sub/x.txt\n", \shell_exec(\implode(' ', \array_map(\escapeshellarg(...), $command))));
    }

    public function testFetchingAMissingFileSaysWhy(): void
    {
        $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->fetch('missing.txt', $done)));
    }

    public function testItWritesAFileAndAnswersItsNewStamp(): void
    {
        $stamp = $this->answer(fn (\Closure $done) => $this->transport->put('new dir/new.txt', bytes: "fresh\n", expected: null, done: $done));

        $this->assertSame("fresh\n", \file_get_contents($this->server->path('new dir/new.txt')), 'the directory it needs is made');
        $this->assertEquals($this->stampOf($this->server, relative: 'new dir/new.txt'), $stamp);
        $this->assertSame([], \glob($this->server->path('new dir/.porta.*')), 'no temporary left behind');
    }

    public function testAWriteOverTheStampItWasFetchedAtReplacesTheFileAndKeepsItsMode(): void
    {
        \chmod($this->server->path('README.md'), permissions: 0o640);

        $stamp = $this->answer(fn (\Closure $done) => $this->transport->put('README.md', bytes: 'mine', expected: $this->stampOf($this->server, relative: 'README.md'), done: $done));

        $this->assertInstanceOf(RemoteStamp::class, $stamp);
        $this->assertSame('mine', \file_get_contents($this->server->path('README.md')));
        \clearstatcache();
        $this->assertSame(0o640, \fileperms($this->server->path('README.md')) & 0o777);
    }

    public function testANewFileGetsTheModeTheServersUmaskGives(): void
    {
        $this->answer(fn (\Closure $done) => $this->transport->put('page.html', bytes: '<p>', expected: null, done: $done));

        \clearstatcache();
        $umask = \umask();
        $this->assertSame(0o666 & ~$umask, \fileperms($this->server->path('page.html')) & 0o777, 'not mktemp\'s 0600');
    }

    public function testAWriteToALinkGoesThroughItAndKeepsTheLink(): void
    {
        $this->server->write('shared/.env', content: "A=1\n");
        \chmod($this->server->path('shared/.env'), permissions: 0o600);
        \symlink('shared/.env', $this->server->path('.env'));

        $fetched = $this->answer(fn (\Closure $done) => $this->transport->fetch('.env', $done));
        $this->assertInstanceOf(RemoteFile::class, $fetched);
        $this->assertSame("A=1\n", $fetched->bytes);

        $stamp = $this->answer(fn (\Closure $done) => $this->transport->put('.env', bytes: "A=2\n", expected: $fetched->stamp, done: $done));

        $this->assertInstanceOf(RemoteStamp::class, $stamp);
        $this->assertTrue(\is_link($this->server->path('.env')), 'still the link');
        $this->assertSame("A=2\n", \file_get_contents($this->server->path('shared/.env')), 'its target written');
        \clearstatcache();
        $this->assertSame(0o600, \fileperms($this->server->path('shared/.env')) & 0o777);
        $this->assertSame([], \glob($this->server->path('.porta.*')), 'no temporary left behind');

        // Someone else edits the target: a save made from what was had is refused.
        \file_put_contents($this->server->path('shared/.env'), data: "A=3 # theirs\n");
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->put('.env', bytes: "A=4\n", expected: $stamp, done: $done)), "the target's stamp moved, not the link's");
        $this->assertSame("A=3 # theirs\n", \file_get_contents($this->server->path('shared/.env')), 'their edit kept');
    }

    public function testAWriteOverAChangedFileIsRefusedAndWritesNothing(): void
    {
        $stale = new RemoteStamp(1, 1);

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->put('README.md', bytes: 'mine', expected: $stale, done: $done)));
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->put('gone.txt', bytes: 'mine', expected: $stale, done: $done)), 'nor over a file deleted since');
        $this->assertFileDoesNotExist($this->server->path('gone.txt'));
    }

    /** Against nothing, a write is refused over anything at its name — a dangling link too — and made where nothing is. */
    public function testAWriteAgainstNothingIsRefusedOverAnythingThere(): void
    {
        \symlink($this->server->path('nowhere'), $this->server->path('dangling'));
        $this->assertTrue($this->transport->refusesOverwrite());
        $this->assertTrue($this->transport->replacesFolders());

        foreach (['README.md', 'dangling', 'src'] as $there) {
            $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->put($there, bytes: 'mine', expected: RemoteStamp::absent(), done: $done)), $there);
        }
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')));
        $this->assertFileDoesNotExist($this->server->path('nowhere'), 'nothing written through the link');

        $this->assertInstanceOf(RemoteStamp::class, $this->answer(fn (\Closure $done) => $this->transport->put('deep/new.txt', bytes: 'mine', expected: RemoteStamp::absent(), done: $done)));
        $this->assertSame('mine', \file_get_contents($this->server->path('deep/new.txt')));
    }

    public function testAWriteThatCannotHappenSaysWhy(): void
    {
        $this->server->write('file', content: 'x');

        $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->put('file/under.txt', bytes: 'x', expected: null, done: $done)));
    }

    /** A forced save over what has become a folder on the server is refused, not moved inside it. */
    public function testASaveOverWhatIsNowAFolderIsRefused(): void
    {
        $this->server->write('page.html/index.html', content: 'theirs');

        $why = $this->answer(fn (\Closure $done) => $this->transport->put('page.html', bytes: 'mine', expected: null, done: $done));

        $this->assertIsString($why);
        $this->assertStringContainsString('is a folder on the server now', $why);
        $this->assertSame(['index.html'], \array_values(\array_diff((array) \scandir($this->server->path('page.html')), ['.', '..'])), 'nothing left inside it');
    }

    /** A folder dropped onto one with "Overwrite" replaces it on the server, as it does here — not nested inside. */
    public function testAFolderRenamedOntoAFolderReplacesIt(): void
    {
        $this->server->write('new/a.txt', content: 'mine');
        $this->server->write('old/b.txt', content: 'gone');

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('new', to: 'old', done: $done)));

        $this->assertSame('mine', \file_get_contents($this->server->path('old/a.txt')));
        $this->assertFileDoesNotExist($this->server->path('old/new'), 'not nested');
        $this->assertFileDoesNotExist($this->server->path('old/b.txt'), 'replaced, as the local rename replaces');
        $this->assertSame([], \glob($this->server->path('.porta.*')), 'what it replaced is gone');
    }

    /** The folder a move would replace is set aside, not removed, until the move is made: refused, it is as it was. */
    public function testAFolderNotMovedOntoAFolderLeavesItAsItWas(): void
    {
        if (0 === \posix_geteuid()) {
            $this->markTestSkipped('run as root: nothing is read-only');
        }
        $this->server->write('locked/new/a.txt', content: 'mine');
        $this->server->write('old/b.txt', content: 'kept');
        \chmod($this->server->path('locked'), permissions: 0o500); // new cannot leave it
        try {
            $why = $this->answer(fn (\Closure $done) => $this->transport->rename('locked/new', to: 'old', done: $done));
        } finally {
            \chmod($this->server->path('locked'), permissions: 0o755);
        }

        $this->assertIsString($why);
        $this->assertSame('kept', \file_get_contents($this->server->path('old/b.txt')), 'put back');
        $this->assertSame([], \glob($this->server->path('.porta.*')), 'nothing left aside');
    }

    /** Onto nothing, a move is refused over anything there — a link to nothing too — and made where nothing is. */
    public function testAMoveOntoNothingIsRefusedOverAnythingThere(): void
    {
        $this->server->write('mine.txt', content: 'mine');
        $this->server->write('theirs.txt', content: 'theirs');
        \symlink('/nonexistent', $this->server->path('dangling'));

        \symlink($this->server->path('mine.txt'), $this->server->path('alias'));
        foreach (['theirs.txt', 'dangling', 'alias'] as $there) {
            $this->assertStringContainsString(
                "/{$there} is on the server: not moved over",
                (string) $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: $there, done: $done)),
            );
        }
        $this->assertSame(['theirs', 'mine'], [\file_get_contents($this->server->path('theirs.txt')), \file_get_contents($this->server->path('mine.txt'))]);
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: 'deep/mine.txt', done: $done)));
        $this->assertSame('mine', \file_get_contents($this->server->path('deep/mine.txt')));
        $this->assertNull(
            $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('deep/mine.txt', to: 'deep/MINE.txt', done: $done)),
            'itself, under another case: on a disk that ignores case, the same file',
        );
        \symlink('/nonexistent', $this->server->path('deep/link'));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('deep/link', to: 'deep/LINK', done: $done)), 'a link renamed in case: itself too');
    }

    /** Onto a folder put there since, or a link to one, a file is refused — not moved into it; nothing moved, theirs untouched. */
    public function testAFileMovedOntoAFolderPutThereIsRefusedNotMovedInto(): void
    {
        $this->server->write('mine.txt', content: 'mine');
        $this->server->write('theirs/in.txt', content: 'theirs');
        \symlink($this->server->path('theirs'), $this->server->path('shared'));

        $this->assertStringContainsString(
            '/theirs is a folder on the server now: not moved over',
            (string) $this->answer(fn (\Closure $done) => $this->transport->rename('mine.txt', to: 'theirs', done: $done)),
        );
        $this->assertStringContainsString(
            '/shared is a folder on the server now: not moved over',
            (string) $this->answer(fn (\Closure $done) => $this->transport->rename('mine.txt', to: 'shared', done: $done)),
        );
        $this->assertSame('mine', \file_get_contents($this->server->path('mine.txt')), 'left where it was');
        $this->assertSame(['in.txt'], $this->namesIn('theirs'), 'nothing moved into theirs');
    }

    /** A link to a folder is shown as one: a folder, or a link to one, moved over it replaces the link — never moved into what it leads to, nor that touched. */
    public function testAFolderOrALinkMovedOntoALinkToAFolderReplacesTheLink(): void
    {
        $this->server->write('lib/x.php', content: 'x');
        $this->server->write('rel5/app.php', content: 'app');
        $this->server->write('theirs/in.txt', content: 'theirs');
        \symlink($this->server->path('rel5'), $this->server->path('current'));
        \symlink($this->server->path('rel5'), $this->server->path('latest'));
        \symlink($this->server->path('theirs'), $this->server->path('shared'));

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('current', to: 'latest', done: $done)));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('lib', to: 'shared', done: $done)));

        $this->assertFalse(\is_link($this->server->path('current')) || \file_exists($this->server->path('current')), 'moved');
        $this->assertTrue(\is_link($this->server->path('latest')), 'the link moved there');
        $this->assertSame(['app.php'], $this->namesIn('rel5'), 'not moved into what it leads to');
        $this->assertFalse(\is_link($this->server->path('shared')), 'the link replaced by the folder');
        $this->assertSame(['x.php'], $this->namesIn('shared'));
        $this->assertSame(['in.txt'], $this->namesIn('theirs'), 'what the link led to untouched');
        $this->assertSame([], \array_values(\array_filter($this->namesIn(''), static fn (string $name): bool => \str_starts_with($name, '.porta.'))), 'nothing set aside left');
    }

    /**
     * A link to a folder renamed only in case is itself, on a disk that ignores
     * case — moved by its own name, not into the folder: a GNU `mv` takes the
     * new name for the folder it leads to. Under GNU `mv` where one is installed.
     */
    public function testALinkToAFolderRenamedInCaseIsItself(): void
    {
        $this->server->write('theirs/in.txt', content: 'theirs');
        \symlink($this->server->path('theirs'), $this->server->path('link'));
        $bin = new TempProject();
        $gnu = \array_values(\array_filter(['/opt/homebrew/bin/gmv', '/usr/local/bin/gmv'], \is_executable(...)));
        \array_map(static fn (string $mv): bool => \symlink($mv, $bin->path('mv')), \array_slice($gnu, offset: 0, length: 1));
        \putenv('PATH='.$bin->dir.':'.(string) \getenv('PATH')); // put back after the test: PreservesPath

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('link', to: 'LINK', done: $done)));
        $this->assertTrue(\is_link($this->server->path('LINK')), 'still a link');
        $this->assertSame(['in.txt'], $this->namesIn('theirs'), 'not moved into what it leads to');
    }

    /** On a mount that gives every entry inode 0, two folders are not taken for one: replaced as asked, not moved into it. */
    public function testAFolderMovedOntoAnotherOnAMountWithNoInodesReplacesIt(): void
    {
        $this->server->write('lib/x.php', content: 'x');
        $this->server->write('theirs/in.txt', content: 'theirs');
        $this->stat("#!/bin/sh\necho 1:0\n");

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('lib', to: 'theirs', done: $done)));
        $this->assertSame(['x.php'], $this->namesIn('theirs'));
    }

    /** A link onto the folder it leads to, or one holding it, is refused — the replace would delete what it leads to — and nothing is set aside. */
    public function testALinkMovedOntoTheFolderItLeadsToIsRefused(): void
    {
        $this->server->write('rel5/app.php', content: 'app');
        \symlink($this->server->path('rel5'), $this->server->path('current'));

        $this->assertStringContainsString('/rel5 holds what', (string) $this->answer(fn (\Closure $done) => $this->transport->rename('current', to: 'rel5', done: $done)));
        $this->assertSame(['app.php'], $this->namesIn('rel5'));
        $this->assertTrue(\is_link($this->server->path('current')));
        $this->server->write('rel/sub/in.php', content: 'in');
        \symlink($this->server->path('rel/sub'), $this->server->path('cur'));
        $this->assertStringContainsString('/rel holds what', (string) $this->answer(fn (\Closure $done) => $this->transport->rename('cur', to: 'rel', done: $done)), 'nor onto one that holds it');
        $this->assertSame(['in.php'], $this->namesIn('rel/sub'));
        $this->assertSame([], \array_values(\array_filter($this->namesIn(''), static fn (string $name): bool => \str_starts_with($name, '.porta.'))));
    }

    /** A server whose stat says nothing tells no entry from another: a file is not moved into a folder, nor onto anything there. */
    public function testWithNoStatNothingIsTakenForTheSameEntry(): void
    {
        $this->server->write('mine.txt', content: 'mine');
        $this->server->write('theirs/in.txt', content: 'theirs');
        $this->server->write('other.txt', content: 'other');
        $this->stat("#!/bin/sh\nexit 1\n");

        $this->assertStringContainsString('/theirs is a folder on the server now', (string) $this->answer(fn (\Closure $done) => $this->transport->rename('mine.txt', to: 'theirs', done: $done)));
        $this->assertStringContainsString(
            '/other.txt is on the server: not moved over',
            (string) $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: 'other.txt', done: $done)),
        );
        $this->assertSame(['in.txt'], $this->namesIn('theirs'));
        $this->assertSame(['mine', 'other'], [\file_get_contents($this->server->path('mine.txt')), \file_get_contents($this->server->path('other.txt'))]);
        $this->server->write('lib/x.php', content: 'x');
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('lib', to: 'theirs', done: $done)));
        $this->assertSame(['x.php'], $this->namesIn('theirs'), 'a folder over a folder replaced as asked, not moved into it');
    }

    /** Two names of one file, hard linked, are not one renamed in case: moved as any file is, nothing set aside left. */
    public function testAHardLinkMovedOntoItsOtherNameLeavesNothingSetAside(): void
    {
        $this->server->write('a.txt', content: 'one');
        \link($this->server->path('a.txt'), $this->server->path('b.txt'));

        $this->transport->rename('a.txt', to: 'b.txt', done: static fn (): null => null);
        $this->answer(fn (\Closure $done) => $this->transport->list('', $done));

        $this->assertSame([], \array_values(\array_filter($this->namesIn(''), static fn (string $name): bool => \str_starts_with($name, '.porta.'))));
        $this->assertSame('one', \file_get_contents($this->server->path('b.txt')));
    }

    /** One folder reached by two paths, through a link above it, is not moved onto itself: put back as it was, and refused. */
    public function testAFolderMovedOntoItselfThroughALinkAboveIsRefused(): void
    {
        $this->server->write('a/dir/x.php', content: 'x');
        \symlink($this->server->path('a'), $this->server->path('b'));

        $this->assertStringContainsString(
            '/b/dir is '.$this->server->path('a/dir').' under another path',
            (string) $this->answer(fn (\Closure $done) => $this->transport->rename('a/dir', to: 'b/dir', done: $done)),
        );
        $this->assertSame(['x.php'], $this->namesIn('a/dir'));
        $this->assertSame(['dir'], $this->namesIn('a'), 'nothing set aside left');
    }

    /** Where stat gives every entry one inode, a link to a folder renamed only in case is still renamed, and said so — where case is ignored. */
    public function testALinkRenamedInCaseOnAMountWithNoInodesIsRenamed(): void
    {
        $this->server->write('theirs/in.txt', content: 'theirs');
        \symlink($this->server->path('theirs'), $this->server->path('link'));
        $this->stat("#!/bin/sh\necho 1:0\n");

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('link', to: 'LINK', done: $done)));
        $this->assertTrue(\is_link($this->server->path('LINK')));
        $this->assertSame(['in.txt'], $this->namesIn('theirs'));
    }

    /** A folder gone meanwhile, while the one it replaces was set aside, is no rename made: put back, and said. */
    public function testAFolderGoneWhileTheOneItReplacesWasSetAsideIsNotSaidMoved(): void
    {
        $this->server->write('lib/x.php', content: 'x');
        $this->server->write('theirs/in.txt', content: 'theirs');

        $answer = $this->racing(fn (\Closure $done) => $this->transport->rename('lib', to: 'theirs', done: $done), afterSetAside: 'rm -rf '.\escapeshellarg($this->server->path('lib')));

        $this->assertStringContainsString('/lib is gone: not moved over', (string) $answer);
        $this->assertSame(['in.txt'], $this->namesIn('theirs'));
        $this->assertSame([], \array_values(\array_filter($this->namesIn(''), static fn (string $name): bool => \str_starts_with($name, '.porta.'))), 'nothing set aside left');
    }

    /** Something made meanwhile where the folder set aside goes back is not moved into: said, with where that folder is. */
    public function testAFolderSetAsideIsNotPutBackIntoOneMadeMeanwhile(): void
    {
        $this->server->write('lib/x.php', content: 'x');
        $this->server->write('theirs/in.txt', content: 'theirs');
        $race = 'rm -rf '.\escapeshellarg($this->server->path('lib')).' && mkdir '.\escapeshellarg($this->server->path('theirs'));

        $answer = (string) $this->racing(fn (\Closure $done) => $this->transport->rename('lib', to: 'theirs', done: $done), afterSetAside: $race);

        $this->assertStringContainsString('/theirs was made meanwhile; what was there is at ', $answer);
        $this->assertSame([], $this->namesIn('theirs'), 'nothing moved into it');
        $at = [];
        $this->assertSame(1, \preg_match('/ is at (\\S+)$/', \trim($answer), $at), 'said where');
        $this->assertSame(['in.txt'], \array_values(\array_diff((array) \scandir($at[1]), ['.', '..'])), 'theirs whole there');
    }

    /** A link to nothing made meanwhile where the folder set aside goes back is someone's too: not replaced. */
    public function testAFolderSetAsideIsNotPutBackOverALinkMadeMeanwhile(): void
    {
        $this->server->write('lib/x.php', content: 'x');
        $this->server->write('theirs/in.txt', content: 'theirs');
        $race = 'rm -rf '.\escapeshellarg($this->server->path('lib')).' && ln -s /nonexistent '.\escapeshellarg($this->server->path('theirs'));

        $answer = (string) $this->racing(fn (\Closure $done) => $this->transport->rename('lib', to: 'theirs', done: $done), afterSetAside: $race);

        $this->assertStringContainsString('/theirs was made meanwhile', $answer);
        $this->assertTrue(\is_link($this->server->path('theirs')), 'the link left');
    }

    /** A folder set aside that cannot be put back is said, with where it is: no listing shows it. */
    public function testAFolderSetAsideThatCannotBePutBackIsSaidWhereItIs(): void
    {
        $this->server->write('lib/x.php', content: 'x');
        $this->server->write('theirs/in.txt', content: 'theirs');

        $answer = (string) $this->racing(
            fn (\Closure $done) => $this->transport->rename('lib', to: 'theirs', done: $done),
            afterSetAside: 'rm -rf '.\escapeshellarg($this->server->path('lib')),
            failing: 2,
        );

        $this->assertStringContainsString('what was at '.$this->server->path('theirs').' is at ', $answer);
    }

    /**
     * $call's answer with a `mv` that runs $afterSetAside once its first call
     * — the set-aside — is made, and fails its call number $failing.
     */
    private function racing(\Closure $call, string $afterSetAside, int $failing = 0): mixed
    {
        $bin = new TempProject();
        $count = $bin->path('count');
        $bin->write('mv', content: \sprintf(
            "#!/bin/sh\nn=\$((\$(cat %1\$s 2>/dev/null || echo 0) + 1)); echo \$n > %1\$s\n[ \"\$n\" = %2\$d ] && { echo refused >&2; exit 1; }\n/bin/mv \"\$@\" || exit\n[ \"\$n\" = 1 ] && { %3\$s; }\nexit 0\n",
            \escapeshellarg($count),
            $failing,
            $afterSetAside,
        ));
        \chmod($bin->path('mv'), permissions: 0o755);
        \putenv('PATH='.$bin->dir.':'.(string) \getenv('PATH')); // put back after the test: PreservesPath

        return $this->answer($call);
    }

    /** A `stat` on the server's PATH that runs $script instead — put back after the test: PreservesPath. */
    private function stat(string $script): void
    {
        $this->bin = new TempProject();
        $this->bin->write('stat', content: $script);
        \chmod($this->bin->path('stat'), permissions: 0o755);
        \putenv('PATH='.$this->bin->dir.':'.(string) \getenv('PATH'));
    }

    /** @return list<string> */
    private function namesIn(string $relative): array
    {
        return \array_values(\array_diff((array) \scandir('' === $relative ? $this->server->dir : $this->server->path($relative)), ['.', '..']));
    }

    /** A removal is of the kind removed here: someone's folder where a file was, or file where a folder was, stays — a link is removed, not followed. */
    public function testARemovalOfAFileOrFolderReplacedSinceIsRefused(): void
    {
        $this->server->write('was-file/theirs.txt', content: 'theirs');
        $this->server->write('was-folder', content: 'theirs');
        $this->server->write('target/kept.txt', content: 'kept');
        \symlink($this->server->path('target'), $this->server->path('link'));
        $this->assertStringContainsString(
            '/was-file is a folder on the server now: not removed',
            (string) $this->answer(fn (\Closure $done) => $this->transport->remove('was-file', isDir: false, done: $done)),
        );
        $this->assertStringContainsString(
            '/was-folder is a file on the server now: not removed',
            (string) $this->answer(fn (\Closure $done) => $this->transport->remove('was-folder', isDir: true, done: $done)),
        );
        $this->assertFileExists($this->server->path('was-file/theirs.txt'));
        $this->assertFileExists($this->server->path('was-folder'));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->remove('link', isDir: false, done: $done)));
        $this->assertFalse(\is_link($this->server->path('link')), 'the link removed');
        $this->assertFileExists($this->server->path('target/kept.txt'), 'not what it points at');
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->remove('gone', isDir: false, done: $done)), 'nothing there: nothing to refuse');
    }

    /** Onto nothing, a folder is made with those above it, and refused over anything there — someone's folder too. */
    public function testAFolderMadeOntoNothingIsRefusedOverAnythingThere(): void
    {
        $this->server->write('theirs/in.txt', content: 'theirs');
        $this->server->write('file.txt', content: 'theirs');
        \symlink('/nonexistent', $this->server->path('dangling'));
        foreach (['theirs', 'file.txt', 'dangling'] as $there) {
            $this->assertStringContainsString(
                "/{$there} is on the server: not made over",
                (string) $this->answer(fn (\Closure $done) => $this->transport->mkdirOntoNothing($there, $done)),
            );
        }
        $this->assertSame(['in.txt'], \array_values(\array_diff((array) \scandir($this->server->path('theirs')), ['.', '..'])));
        $this->assertTrue(\is_link($this->server->path('dangling')));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->mkdirOntoNothing('deep/new', $done)));
        $this->assertDirectoryExists($this->server->path('deep/new'), 'the folder above made too');
    }

    /** A mount that gives every file inode 0 tells no file from another: what is there is refused, untouched. */
    public function testAMoveOntoNothingOnAMountWithNoInodesIsRefused(): void
    {
        $this->server->write('mine.txt', content: 'mine');
        $this->server->write('theirs.txt', content: 'theirs');
        $this->stat("#!/bin/sh\necho 1:0\n");

        $this->assertStringContainsString(
            '/theirs.txt is on the server: not moved over',
            (string) $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: 'theirs.txt', done: $done)),
        );
        $this->assertSame(['theirs', 'mine'], [\file_get_contents($this->server->path('theirs.txt')), \file_get_contents($this->server->path('mine.txt'))]);
    }

    /** With no stat to say anything, a folder and a link renamed only in case onto nothing are still renamed — where case is ignored. */
    public function testWithNoStatARenameInCaseOntoNothingIsMade(): void
    {
        $this->server->write('lib/x.php', content: 'x');
        \symlink($this->server->path('lib'), $this->server->path('link'));
        $this->stat("#!/bin/sh\nexit 1\n");

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('lib', to: 'Lib', done: $done)));
        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('link', to: 'LINK', done: $done)));
        $this->assertSame(['x.php'], $this->namesIn('Lib'));
        $this->assertTrue(\is_link($this->server->path('LINK')));
        $this->assertSame([], \array_values(\array_filter($this->namesIn(''), static fn (string $name): bool => \str_starts_with($name, '.porta.'))));
    }

    /** A link to nothing, or the same file through a link above it, is not the entry at the new name renamed in case: refused, nothing moved. */
    public function testAMoveOntoNothingIsNotTakenForACaseChangeOfAnotherEntry(): void
    {
        $this->server->write('theirs.txt', content: 'theirs');
        $this->server->write('a/x.txt', content: 'x');
        \symlink('/nonexistent', $this->server->path('ghost'));
        \symlink($this->server->path('a'), $this->server->path('b'));

        $this->assertStringContainsString('/theirs.txt is on the server', (string) $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('ghost', to: 'theirs.txt', done: $done)));
        $this->assertStringContainsString('/b/x.txt is on the server', (string) $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('a/x.txt', to: 'b/x.txt', done: $done)));
        $this->assertSame('theirs', \file_get_contents($this->server->path('theirs.txt')));
        $this->assertTrue(\is_link($this->server->path('ghost')));
        $this->assertSame(['x.txt'], $this->namesIn('a'));
    }

    /** A rename refused onto what is there leaves it untouched — not set aside for a moment, as no rename in case could be it. */
    public function testAMoveOntoNothingRefusedTouchesNothingThere(): void
    {
        $this->server->write('mine.txt', content: 'mine');
        $this->server->write('config.php', content: 'theirs');
        $this->server->write('sub/mine.txt', content: 'theirs');

        foreach (['config.php', 'sub/mine.txt'] as $there) {
            $this->assertStringContainsString(
                '/'.$there.' is on the server: not moved over',
                (string) $this->racing(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: $there, done: $done), afterSetAside: 'true', failing: 1),
            );
        }
        $this->stat("#!/bin/sh\nexit 1\n");
        $this->assertStringContainsString(
            '/config.php is on the server: not moved over',
            (string) $this->racing(fn (\Closure $done) => $this->transport->renameOntoNothing('mine.txt', to: 'config.php', done: $done), afterSetAside: 'true', failing: 1),
            'nor where stat says nothing',
        );
    }

    /** A folder one may not write in is renamed in case all the same: set aside in its own folder, not moved into another. */
    public function testAReadOnlyFolderIsRenamedInCase(): void
    {
        $this->server->write('Docs/a.txt', content: 'a');
        \chmod($this->server->path('Docs'), permissions: 0o555);
        try {
            $answer = $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('Docs', to: 'docs', done: $done));
        } finally {
            \chmod($this->server->path('docs'), permissions: 0o755);
        }

        $this->assertNull($answer);
        $this->assertSame(['a.txt'], $this->namesIn('docs'));
    }

    /**
     * Where stat says nothing, a name in another case holding another entry
     * is put back and refused; and one gone meanwhile — while what is at its
     * name in another case was set aside — is no rename made: put back, and
     * said. Only a disk that tells case apart holds both names.
     */
    public function testAMoveOntoNothingOfOneGoneMeanwhileIsNotSaidMade(): void
    {
        $this->server->write('lib/x.php', content: 'x');
        $this->server->write('LIB/in.txt', content: 'theirs');
        if (!\is_file($this->server->path('lib/x.php')) || \is_file($this->server->path('LIB/x.php'))) {
            $this->markTestSkipped('a disk that ignores case holds one of lib and LIB');
        }
        $this->stat("#!/bin/sh\nexit 1\n");
        $this->assertStringContainsString(
            '/LIB is on the server: not moved over',
            (string) $this->answer(fn (\Closure $done) => $this->transport->renameOntoNothing('lib', to: 'LIB', done: $done)),
            'both there: another entry, put back',
        );
        $this->assertSame(['in.txt'], $this->namesIn('LIB'));

        $answer = (string) $this->racing(
            fn (\Closure $done) => $this->transport->renameOntoNothing('lib', to: 'LIB', done: $done),
            afterSetAside: 'rm -rf '.\escapeshellarg($this->server->path('lib')),
        );

        $this->assertStringContainsString('/lib is gone: not moved over', $answer);
        $this->assertSame(['in.txt'], $this->namesIn('LIB'));
    }

    /** A folder renamed only in case is moved, not set aside: on a disk that ignores case, both names are the one folder. */
    public function testAFolderRenamedOnlyInCaseIsMoved(): void
    {
        $this->server->write('Docs/a.txt', content: 'a');

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('Docs', to: 'docs', done: $done)));

        $this->assertSame(['docs'], \array_values(\array_filter((array) \scandir($this->server->dir), static fn (string $name): bool => 0 === \strcasecmp($name, 'docs'))));
        $this->assertSame('a', \file_get_contents($this->server->path('docs/a.txt')));
    }

    public function testAFailedRenameSaysWhy(): void
    {
        $this->assertIsString($this->answer(fn (\Closure $done) => $this->transport->rename('missing', to: 'there', done: $done)));
    }

    public function testAnSshThatCannotRunSaysSo(): void
    {
        $transport = new SshTransport(new RemoteSpec('ssh', 'h', '/'), '/tmp', '/nonexistent/ssh');

        $this->assertSame('/nonexistent/ssh: command not found', $this->answer(static fn (\Closure $done) => $transport->mkdir('x', $done)));
    }

    public function testTheCommandLineQuotesEveryWordAndSharesTheConnection(): void
    {
        $transport = new SshTransport(new RemoteSpec('ssh', 'example.org', '/srv', 'deploy', 2222), '/home/me/.porta/ssh');

        $this->assertSame(
            [
                'ssh',
                '-o',
                'BatchMode=yes',
                '-o',
                'ConnectTimeout=10',
                '-o',
                'ServerAliveInterval=15',
                '-o',
                'ServerAliveCountMax=3',
                '-o',
                'ControlMaster=auto',
                '-o',
                'ControlPath=/home/me/.porta/ssh/%C',
                '-o',
                'ControlPersist=600',
                '-p',
                '2222',
                '--',
                'deploy@example.org',
                "sh -c 'echo \"\$1\"' sh 'it'\\''s' ''",
            ],
            $transport->command('echo "$1"', ["it's", '']),
        );
    }

    public function testADirectoryTooDeepForASocketSharesNoConnection(): void
    {
        $deep = '/'.\str_repeat('d', times: 61);
        $this->assertContains('ControlMaster=auto', SshTransport::sharing(new RemoteSpec('ssh', 'h', '/'), $deep), 'just short enough');
        $this->assertSame([], SshTransport::sharing(new RemoteSpec('ssh', 'h', '/'), $deep.'d'));
        $this->assertSame('h', SshTransport::target(new RemoteSpec('ssh', 'h', '/')));
    }

    public function testQuotingSurvivesTheShell(): void
    {
        foreach (["it's", '$HOME', '`id`', 'a b', "new\nline", '', '\\'] as $word) {
            $this->assertSame($word, \shell_exec('printf %s '.SshTransport::quote($word)) ?? '', $word.' reaches the program as it is');
        }
    }

    public function testClosingCancelsWhatIsInFlight(): void
    {
        $answered = false;
        $this->transport->list('', static function () use (&$answered): void {
            $answered = true;
        });

        $this->transport->close();
        $this->pump(0.2);

        $this->assertFalse($answered);
    }

    public function testTheControlDirectoryIsMadePrivate(): void
    {
        $home = new TempProject();

        $dir = SshTransport::controlDir($home->dir);

        $this->assertSame($home->path('.porta/ssh'), $dir);
        $this->assertSame(0o700, \fileperms($dir) & 0o777);
        $this->assertSame($dir, SshTransport::controlDir($home->dir));
    }

    public function testAControlDirectoryThatCannotBeMadeSharesNoConnection(): void
    {
        // A file holds the name the folder needs: ssh would exit, not connect, over a missing one.
        $home = new TempProject(['.porta' => 'not a folder']);

        $dir = SshTransport::controlDir($home->dir);

        $this->assertNull($dir);
        $this->assertSame([], SshTransport::sharing(new RemoteSpec('ssh', 'h', '/'), $dir));
        $this->assertSame(['-p', '2222'], SshTransport::sharing(new RemoteSpec('ssh', 'h', '/', port: 2222), $dir), 'the port still goes');
    }

    public function testAnUploadCutShortNeverReplacesTheFile(): void
    {
        $put = Probe::getStatic(SshTransport::class, member: 'PUT');
        $this->assertIsString($put);
        $command = $this->transport->command($put, [$this->server->path('README.md'), '', '1000']);
        $pipes = [];
        $process = \proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        \fwrite($pipes[0], data: 'only the first part');
        \fclose($pipes[0]); // the connection cut: stdin ends early
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        $this->assertSame(4, \proc_close($process));
        $this->assertSame("the upload was cut short\n", $stderr);
        $this->assertSame("# hi\n", \file_get_contents($this->server->path('README.md')), 'the whole file stays');
        $this->assertSame([], \glob($this->server->path('.porta.*')), 'and no temporary is left');
    }

    public function testATemporaryLeftBehindIsNeverListed(): void
    {
        $this->server->write('.porta.Ab12Cd', content: 'half');
        $this->server->write('src/.porta.Zz99zZ', content: 'half');

        $listed = $this->answer(fn (\Closure $done) => $this->transport->list('', $done));
        $walked = $this->answer(fn (\Closure $done): bool => $this->transport->walk('', [], $done));

        $this->assertIsArray($listed);
        $this->assertIsArray($walked);
        $names = static fn (array $entries): array => \array_map(static fn (RemoteEntry $e): string => $e->name, $entries);
        $this->assertNotContains('.porta.Ab12Cd', $names($listed));
        $this->assertNotContains('src/.porta.Zz99zZ', $names($walked));
        $this->assertContains('README.md', $names($listed));
    }

    public function testALoginRefusalIsKnownForOne(): void
    {
        $this->assertTrue($this->transport->refusesLogin('deploy@example.org: Permission denied (publickey,password).'));
        $this->assertFalse($this->transport->refusesLogin('ssh: connect to host example.org port 22: Connection refused'));
        $this->assertFalse($this->transport->refusesLogin('mkdir: /srv/x: Permission denied'), 'the server refusing a file is not refusing us');
    }

    public function testADirectoryMovedOntoAFullOneReplacesIt(): void
    {
        $this->server->write('lib/old.txt', content: 'old');

        $this->assertNull($this->answer(fn (\Closure $done) => $this->transport->rename('src', to: 'lib', done: $done)));
        $this->assertSame(['App.php'], \array_values(\array_diff((array) \scandir($this->server->path('lib')), ['.', '..'])));
        $this->assertDirectoryDoesNotExist($this->server->path('src'));
        $this->assertSame([], \glob($this->server->dir.'/.porta*'), 'nothing set aside left beside it');
    }
}
