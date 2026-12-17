<?php

declare(strict_types=1);

namespace Porta\SshPlugin;

use Porta\Filesystem\CommandTransport;
use Porta\Filesystem\RemoteEntry;
use Porta\Filesystem\RemoteFile;
use Porta\Filesystem\RemoteSpec;
use Porta\Filesystem\RemoteStamp;
use Porta\Support\Files;

/**
 * A server's project over ssh: each verb is one `ssh` running a short POSIX
 * shell script on the server, so the server needs nothing installed — only
 * `sh`, `find` or `stat`, `cat`, `mv`, `mkdir`, `rm` and `mktemp`.
 *
 * Every call shares one connection: ssh's ControlMaster keeps it open for ten
 * minutes after the last use, so a verb costs a round trip, not a handshake.
 * BatchMode means a password or a host key nobody accepted yet is a failure,
 * not a prompt — the IDE owns the terminal. `porta ssh` is where a person
 * answers those, once, before the IDE starts.
 *
 * The server's login shell parses the command line ssh sends, so every word
 * of it is single-quoted, the one quoting every shell agrees on. The script
 * reads its paths as `$1`, `$2`: a file name is never part of the script.
 */
final class SshTransport extends CommandTransport
{
    /**
     * Prints a stamp — `size mtime` — for "$1": GNU and busybox `stat -c`,
     * else BSD `stat -f`. Through a link (`-L`): a link's own stamp never
     * moves, so an edit of its target by someone else went unseen and the
     * next save overwrote it without a word.
     */
    private const string STAT = 'stamp() { stat -L -c \'%s %Y\' -- "$1" 2>/dev/null || stat -L -f \'%z %m\' -- "$1"; }';

    /** The entries of "$1": `type<TAB>size<TAB>mtime<TAB>name<NUL>` each, by GNU find when there is one. */
    private const string LIST = self::STAT.'
cd -- "$1" || exit 2
if find . -maxdepth 0 -printf "" >/dev/null 2>&1; then
  exec find -L . -mindepth 1 -maxdepth 1 -printf "%Y\t%s\t%T@\t%f\0"
fi
for f in .[!.]* ..?* *; do
  [ -e "$f" ] || continue
  if [ -d "$f" ]; then t=d; else t=f; fi
  s=$(stamp "$f") || continue
  printf "%s\t%s\t%s\t%s\0" "$t" "${s% *}" "${s#* }" "$f"
done';

    /** The stamp of "$1" on a line, then its content. */
    private const string FETCH = self::STAT.'
s=$(stamp "$1") || exit 2
printf "%s\n" "$s"
exec cat -- "$1"';

    /**
     * Stdin into "$1", through a temporary beside it so a reader never sees
     * half a file, keeping its mode — unless "$2" is a stamp the file no
     * longer has, which exits 3 and writes nothing. Prints the new stamp.
     *
     * Only when all "$3" bytes came: a connection cut mid-upload ends stdin
     * as if the file were whole, and `cat` succeeds — the count is what
     * keeps half a file from being moved over the whole one. Exits 4.
     *
     * A new file gets the mode the server's umask gives one — `mktemp` makes
     * its temporary 0600, and a page a web server could not read was the
     * result. A symbolic link is written THROUGH, not replaced: `mv` put a
     * plain file where a deploy's shared `.env` link was, with the link's own
     * mode, 0777 on Linux. A folder where the file was is refused: a forced
     * save over one moved the content INTO it, under a name nothing lists,
     * and said it was saved.
     */
    private const string PUT = self::STAT.'
d=$(dirname -- "$1")
mkdir -p -- "$d" || exit 2
if [ "$2" = absent ]; then if [ -e "$1" ] || [ -h "$1" ]; then cat >/dev/null; exit 3; fi
elif [ -n "$2" ] && [ "$(stamp "$1" 2>/dev/null)" != "$2" ]; then cat >/dev/null; exit 3; fi
if [ -d "$1" ]; then cat >/dev/null; echo "$1 is a folder on the server now" >&2; exit 2; fi
t=$(mktemp "$d/.porta.XXXXXX") || exit 2
cat > "$t" || { rm -f -- "$t"; exit 2; }
[ "$(wc -c < "$t" | tr -d " ")" = "$3" ] || { rm -f -- "$t"; echo "the upload was cut short" >&2; exit 4; }
if [ -h "$1" ]; then cat -- "$t" > "$1" || { rm -f -- "$t"; exit 2; }; rm -f -- "$t"; stamp "$1"; exit 0; fi
if [ -e "$1" ]; then chmod "$(stat -c %a -- "$1" 2>/dev/null || stat -f %Lp -- "$1")" "$t" 2>/dev/null
else chmod "$(printf %o $((0666 & ~$(umask))))" "$t" 2>/dev/null; fi
mv -f -- "$t" "$1" || { rm -f -- "$t"; exit 2; }
stamp "$1"';

    /**
     * Every entry under "$1", as {@see LIST} prints them but named by their
     * path below it; `{prune}` is where the skipped directories are pruned.
     */
    private const string WALK = self::STAT.'
cd -- "$1" || exit 2
if find . -maxdepth 0 -printf "" >/dev/null 2>&1; then
  exec find . -mindepth 1 {prune} -printf "%Y\t%s\t%T@\t%P\0"
fi
find . -mindepth 1 {prune} -print | while IFS= read -r f; do
  f=${f#./}
  if [ -d "$f" ]; then printf "d\t0\t0\t%s\0" "$f"; continue; fi
  s=$(stamp "$f") || continue
  printf "f\t%s\t%s\t%s\0" "${s% *}" "${s#* }" "$f"
done';

    /** The rest of the arguments, run as a command in "$1". */
    private const string IN_DIRECTORY = 'cd -- "$1" && shift && exec "$@"';

    private const string MKDIR = 'mkdir -p -- "$1"';

    /** {@see MKDIR} where nothing is: anything there — a folder, a file, a link to nothing — is refused, not made into. */
    private const string MKDIR_ONTO_NOTHING = 'mkdir -p -- "$(dirname -- "$1")" || exit
if [ -e "$1" ] || [ -h "$1" ]; then echo "$1 is on the server: not made over" >&2; exit 1; fi
mkdir -- "$1"';
    /** The device and inode of entry "$1" itself, a link's not followed: empty where stat says nothing. */
    private const string ENTRY = 'entry() { stat -c %d:%i -- "$1" 2>/dev/null || stat -f %d:%i -- "$1" 2>/dev/null; }';
    /**
     * `aside` renames entry "$1" to a name no listing shows ({@see
     * TEMPORARY}), `$t`, in the same folder — a folder moved to another
     * needs leave to write in it too; `back` puts it at "$1" again — over
     * nothing only: what was made there meanwhile is not moved into nor
     * over, and the error says where what was set aside is, as it does when
     * it cannot be put back.
     */
    private const string SET_ASIDE = 'aside() { t=$(mktemp -u "$(dirname -- "$1")/.porta.XXXXXX") || exit; mv -- "$1" "$t" || exit 1; }
back() {
  if [ -e "$1" ] || [ -h "$1" ]; then echo "$1 was made meanwhile; what was there is at $t" >&2; exit 1; fi
  mv -- "$t" "$1" || { echo "what was at $1 is at $t" >&2; exit 1; }
}';
    /**
     * A folder onto a folder that is there REPLACES it, as the rename here
     * did — reached only once the user answered "Overwrite". `mv` alone moved
     * it inside, `dst/src`, and the cache then followed that layout. The one
     * there is set aside first, in a folder no listing shows ({@see
     * TEMPORARY}), removed once the move is made, put back if it is not. A
     * cross-disk `mv` cut short may leave the target whole and the source
     * half removed: nothing is deleted then, and the error says where the
     * folder set aside is. A link to a folder, which every listing shows as
     * one, is replaced the same — the link set aside, never what it leads to.
     *
     * What was set aside may be the folder itself: on a disk that ignores
     * case, under the name renamed only in case — then it is put at the new
     * name, the rename made — or under another path, through a link above
     * it — then it is put back, and refused. Told by the folder's name gone
     * with it, not by stat, which may say nothing or give every entry one
     * inode — and by the name still found once it is put back, so one gone
     * meanwhile is no rename made. Put back over nothing only: what was made
     * there meanwhile is not moved into, and the error says where what was
     * set aside is. A link left leading nowhere led into what was set aside — onto
     * the folder it leads to, or one that holds it: put back, and refused, as
     * the replace would delete what it leads to. Anything else onto a folder, or a link to one, is
     * refused too: put there since it was listed, `mv` moved it INTO it,
     * under a name no listing here shows.
     */
    private const string RENAME = 'mkdir -p -- "$(dirname -- "$2")" || exit
'.self::SET_ASIDE.'
if [ -d "$1" ] && [ -d "$2" ]; then
  aside "$2"
  if [ ! -e "$1" ]; then
    d=0; [ -h "$1" ] && d=1
    back "$2"
    if [ "$d" = 1 ]; then echo "$2 holds what $1 leads to: not moved over" >&2; exit 1; fi
    if [ "$(dirname -- "$1")" = "$(dirname -- "$2")" ] && [ -e "$1" ]; then exit 0; fi
    echo "$2 is $1 under another path, or $1 is gone: not moved over" >&2; exit 1
  fi
  if mv -- "$1" "$2"; then rm -rf -- "$t"; exit 0; fi
  if [ -e "$2" ] || [ -h "$2" ]; then echo "$2 is partly moved; what was there is at $t" >&2; exit 1; fi
  mv -- "$t" "$2"; exit 1
fi
if [ -d "$2" ]; then echo "$2 is a folder on the server now: not moved over" >&2; exit 1; fi
mv -f -- "$1" "$2"';
    /**
     * {@see RENAME} onto a name where nothing may be: anything there — a link
     * to nothing too, a link to the file itself too — is refused, untouched;
     * but not the entry itself, renamed only in case on a disk that ignores
     * case: in the same folder, told by its own device and inode, a link's
     * not followed. Where stat tells nothing — says nothing, or gives every
     * entry one inode — a name that differs from it only in ASCII case is
     * set aside, and was that entry if the old name went with it: put back
     * under the new name, the rename made if the old name finds it again;
     * else put back, refused. Anything else is refused, untouched. Asked,
     * then moved: what lands there between the two is replaced, as between
     * a stamp's check and its upload.
     */
    private const string RENAME_ONTO_NOTHING = self::ENTRY.'
'.self::SET_ASIDE.'
if [ -e "$2" ] || [ -h "$2" ]; then
  e=$(entry "$1")
  if [ "$(dirname -- "$1")" != "$(dirname -- "$2")" ]; then echo "$2 is on the server: not moved over" >&2; exit 1; fi
  if [ -n "$e" ] && [ "${e##*:}" != 0 ]; then
    if [ "$e" != "$(entry "$2")" ]; then echo "$2 is on the server: not moved over" >&2; exit 1; fi
  else
    lower() { basename -- "$1" | tr "[:upper:]" "[:lower:]"; }
    if [ "$(lower "$1")" != "$(lower "$2")" ]; then echo "$2 is on the server: not moved over" >&2; exit 1; fi
    aside "$2"
    if [ -e "$1" ] || [ -h "$1" ]; then back "$2"; echo "$2 is on the server: not moved over" >&2; exit 1; fi
    back "$2"
    if [ -e "$1" ] || [ -h "$1" ]; then exit 0; fi
    echo "$1 is gone: not moved over" >&2; exit 1
  fi
fi
'.self::RENAME;
    /**
     * A file removed only where it is not a folder now: someone's folder put
     * there since the last listing went whole with `rm -rf`. A link is
     * removed, never followed.
     */
    private const string REMOVE_FILE = 'if [ -d "$1" ] && [ ! -h "$1" ]; then echo "$1 is a folder on the server now: not removed" >&2; exit 1; fi
rm -f -- "$1"';
    /** {@see REMOVE_FILE} only where the file is as stamp "$2" says: someone's save since is not removed; nothing there is nothing to refuse. */
    private const string REMOVE_UNCHANGED = self::STAT.'
if [ ! -d "$1" ] && { [ -e "$1" ] || [ -h "$1" ]; } && [ "$(stamp "$1" 2>/dev/null)" != "$2" ]; then echo "$1 changed on the server: not removed" >&2; exit 1; fi
'.self::REMOVE_FILE;
    /** A folder removed with all it holds, only where it is not a file now: someone's file put there since is not taken for it. */
    private const string REMOVE_FOLDER = 'if [ -e "$1" ] && [ ! -d "$1" ]; then echo "$1 is a file on the server now: not removed" >&2; exit 1; fi
rm -rf -- "$1"';

    /** How long the shared connection outlives its last use, in seconds. */
    private const int PERSIST = 600;

    /**
     * How long to wait to connect, and how a dead connection is noticed: a
     * keepalive every 15 seconds, three unanswered and it is closed. Without
     * them a connection that died with the network — a laptop asleep, a
     * Wi-Fi changed — lingers as the shared one, and every call hangs on it.
     */
    private const array LIVENESS = ['-o', 'ConnectTimeout=10', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=3'];

    /** What mktemp names the temporary an upload goes through: one left behind by a cut is never listed. */
    private const string TEMPORARY = '/^\.porta\.[A-Za-z0-9]{6}$/';

    /** The longest socket path the kernel takes (macOS's is the shortest, 104 with its NUL). */
    private const int SOCKET_PATH_MAX = 103;

    /**
     * @param string|null $controlDir where the shared connections' sockets live — private to this user; null shares none
     * @param string      $ssh        the ssh binary
     */
    public function __construct(
        private readonly RemoteSpec $spec,
        private readonly ?string $controlDir,
        private readonly string $ssh = 'ssh',
    ) {}

    #[\Override]
    public function list(string $path, \Closure $done): void
    {
        $this->script(self::LIST, [$this->spec->remotePath($path)], stdin: null, done: static function (int $code, string $out, string $err) use ($done): void {
            $done(0 === $code ? self::entries($out) : self::failure($code, $err));
        });
    }

    #[\Override]
    public function fetch(string $path, \Closure $done): void
    {
        $this->script(self::FETCH, [$this->spec->remotePath($path)], stdin: null, done: static function (int $code, string $out, string $err) use ($done): void {
            $parts = \explode("\n", $out, limit: 2);
            $stamp = self::stamp($parts[0]);
            $done(0 === $code && null !== $stamp ? new RemoteFile($parts[1] ?? '', $stamp) : self::failure($code, $err));
        });
    }

    #[\Override]
    public function put(string $path, string $bytes, ?RemoteStamp $expected, \Closure $done): void
    {
        $stamp = match (true) {
            null === $expected => '',
            $expected->isAbsent() => 'absent',
            default => $expected->size.' '.$expected->mtime,
        };
        $this->script(self::PUT, [$this->spec->remotePath($path), $stamp, (string) \strlen($bytes)], $bytes, static function (int $code, string $out, string $err) use ($done): void {
            // @noinspection ProperNullCoalescingOperatorUsageInspection -- done() takes the stamp, or the sentence saying why there is none
            $done(match (true) {
                3 === $code => null,
                0 === $code => self::stamp($out) ?? 'the server did not say what it wrote',
                default => self::failure($code, $err),
            });
        });
    }

    /** The put script refuses at once — exit 3 — when anything is at the name. */
    #[\Override]
    public function refusesOverwrite(): bool
    {
        return true;
    }

    /** The rename script sets the folder there aside, moves, then removes it — or puts it back. */
    #[\Override]
    public function replacesFolders(): bool
    {
        return true;
    }

    /** What ssh says when no key, password or agent got in: `user@host: Permission denied (publickey).` */
    #[\Override]
    public function refusesLogin(string $failure): bool
    {
        return \str_contains($failure, 'Permission denied (');
    }

    #[\Override]
    public function remoteCommand(array $argv): array
    {
        return $this->command(self::IN_DIRECTORY, [$this->spec->remotePath(''), ...$argv]);
    }

    #[\Override]
    public function walk(string $path, array $skip, \Closure $done): bool
    {
        return $this->walkSkipping($path, $skip, [], $done);
    }

    /** One `find` for the whole tree, pruning by name and by path: GNU's `-printf` where there is one, else a `stat` per file. */
    #[\Override]
    public function walkSkipping(string $path, array $skip, array $skipPaths, \Closure $done): bool
    {
        $tests = [
            ...\array_map(static fn (string $name): string => '-name '.self::quote($name), $skip),
            // find names what it walks `./a/b`, from the `cd` into "$1"; -path
            // reads a glob, so a `*`, `?` or `[` in a name is matched as itself
            ...\array_map(static fn (string $dir): string => '-path '.self::quote('./'.\addcslashes($dir, characters: '*?[\\')), $skipPaths),
        ];
        $prune = [] === $tests ? '' : '\\( -type d \\( '.\implode(' -o ', $tests).' \\) \\) -prune -o';
        $this->script(\str_replace('{prune}', $prune, self::WALK), [$this->spec->remotePath($path)], stdin: null, done: static function (int $code, string $out, string $err) use ($done): void {
            // 1 is find saying a folder refused it — a database volume owned by
            // another user — after printing everything else: the walk is whole
            // but for that folder. Refused outright, it threw the tree away for
            // the session. The script's own failures are 2, ssh's 255.
            $done(0 === $code || 1 === $code ? self::entries($out) : self::failure($code, $err));
        });

        return true;
    }

    #[\Override]
    public function mkdir(string $path, \Closure $done): void
    {
        $this->script(self::MKDIR, [$this->spec->remotePath($path)], stdin: null, done: self::outcome($done));
    }

    #[\Override]
    public function mkdirOntoNothing(string $path, \Closure $done): void
    {
        $this->script(self::MKDIR_ONTO_NOTHING, [$this->spec->remotePath($path)], stdin: null, done: self::outcome($done));
    }

    #[\Override]
    public function rename(string $from, string $to, \Closure $done): void
    {
        $this->script(self::RENAME, [$this->spec->remotePath($from), $this->spec->remotePath($to)], stdin: null, done: self::outcome($done));
    }

    #[\Override]
    public function renameOntoNothing(string $from, string $to, \Closure $done): void
    {
        $this->script(self::RENAME_ONTO_NOTHING, [$this->spec->remotePath($from), $this->spec->remotePath($to)], stdin: null, done: self::outcome($done));
    }

    /** What is there now must be of the kind removed here: a file is never taken for a folder, nor a folder for a file. */
    #[\Override]
    public function remove(string $path, bool $isDir, \Closure $done): void
    {
        $this->script([self::REMOVE_FILE, self::REMOVE_FOLDER][(int) $isDir], [$this->spec->remotePath($path)], stdin: null, done: self::outcome($done));
    }

    #[\Override]
    public function removeUnchanged(string $path, RemoteStamp $expected, \Closure $done): void
    {
        $this->script(self::REMOVE_UNCHANGED, [$this->spec->remotePath($path), $expected->size.' '.$expected->mtime], stdin: null, done: self::outcome($done));
    }

    /**
     * The ssh command line that runs $script on the server with $arguments
     * as its `$1`, `$2`…
     *
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    public function command(string $script, array $arguments): array
    {
        $remote = \implode(' ', ['sh', '-c', self::quote($script), 'sh', ...\array_map(self::quote(...), $arguments)]);

        return [$this->ssh, '-o', 'BatchMode=yes', ...self::LIVENESS, ...self::sharing($this->spec, $this->controlDir), '--', self::target($this->spec), $remote];
    }

    /**
     * Where shared connections' sockets live under $home: made, private to
     * this user, when it is not there — or null when it cannot be made, as
     * ssh exits rather than connect when its socket's folder is missing.
     */
    public static function controlDir(string $home): ?string
    {
        $dir = $home.'/.porta/ssh';
        // A folder that cannot be made only costs the shared connection, which the null says.
        if (!Files::ensureDir($dir, permissions: 0o700)) {
            return null;
        }

        return $dir;
    }

    /**
     * The options that make ssh share one connection to $spec's server, and
     * reach it on its port. No $controlDir, or one too deep for the kernel's
     * socket path limit — the socket is named by a 40-character hash — shares
     * no connection rather than failing every call.
     *
     * @return list<string>
     */
    public static function sharing(RemoteSpec $spec, ?string $controlDir): array
    {
        $options =
            null !== $controlDir && (\strlen($controlDir) + 41) <= self::SOCKET_PATH_MAX
                ? ['-o', 'ControlMaster=auto', '-o', 'ControlPath='.$controlDir.'/%C', '-o', 'ControlPersist='.self::PERSIST]
                : [];

        return null === $spec->port ? $options : [...$options, '-p', (string) $spec->port];
    }

    /** `user@host`, or the host alone — whose user then comes from ~/.ssh/config, as ssh's own would. */
    public static function target(RemoteSpec $spec): string
    {
        return (null === $spec->user ? '' : $spec->user.'@').$spec->host;
    }

    /** $word as one single-quoted shell word: a `'` inside closes the quote, is escaped, and reopens it. */
    public static function quote(string $word): string
    {
        return "'".\str_replace("'", replace: "'\\''", subject: $word)."'";
    }

    /**
     * @param list<string>                         $arguments
     * @param \Closure(int, string, string): void $done
     */
    private function script(string $script, array $arguments, ?string $stdin, \Closure $done): void
    {
        $this->run($this->command($script, $arguments), $stdin, $done);
    }

    /**
     * @param \Closure(?string): void $done
     *
     * @return \Closure(int, string, string): void
     */
    private static function outcome(\Closure $done): \Closure
    {
        return static function (int $code, string $out, string $err) use ($done): void {
            $done(0 === $code ? null : self::failure($code, $err));
        };
    }

    /** @return list<RemoteEntry> */
    private static function entries(string $listing): array
    {
        $entries = [];
        foreach (\explode("\0", $listing) as $record) {
            $fields = \explode("\t", $record, limit: 4);
            if (4 !== \count($fields) || 1 === \preg_match(self::TEMPORARY, \basename($fields[3]))) {
                continue;
            }
            $entries[] = new RemoteEntry($fields[3], 'd' === $fields[0], new RemoteStamp((int) $fields[1], (int) $fields[2]));
        }

        return $entries;
    }

    /** `size mtime` — what the scripts print — or null when it is not that. */
    private static function stamp(string $line): ?RemoteStamp
    {
        $match = [];

        return 1 === \preg_match('/^(\d+) (\d+)(?:\.\d+)?\s*$/', $line, $match) ? new RemoteStamp((int) $match[1], (int) $match[2]) : null;
    }
}
