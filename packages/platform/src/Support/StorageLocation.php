<?php

namespace Anvil\Platform\Support;

/**
 * Whether a folder is on this computer's own disk, as far as that can be told
 * cheaply. The data folder holds the SQLite database; on a network drive, or in
 * a folder a sync program copies (OneDrive, Dropbox and the like), a database can
 * be damaged: such places do not keep SQLite's locks, and a sync program copies
 * the file while it is being written. So the app keeps write-ahead logging off
 * there (see SqliteSafety) and the launchers warn.
 *
 * What is looked at, and nothing else:
 *
 *  - the path itself: a network share's name (\\server\share), and a folder on
 *    the way whose name is a sync program's own folder name (SYNC_FOLDERS);
 *  - the environment: the folders OneDrive says are its own (OneDrive,
 *    OneDriveConsumer, OneDriveCommercial), whatever they are called;
 *  - on Linux, the list of mounted file systems (/proc/self/mountinfo): the kind
 *    of file system the folder is on (NETWORK_FILE_SYSTEMS).
 *
 * What this cannot see, and never claims to: a network drive that has a drive
 * letter on Windows (Z:), which PHP cannot tell from a disk (the Windows launcher
 * can, and does); a sync or backup program that watches an ordinary folder with
 * a name of its own (Syncthing on any folder, a backup agent, rsync); a network
 * or sync folder on a Mac, beyond its name; and a container's volume that is
 * really a folder on another computer. No answer here means "nothing was
 * found", not "this is safe".
 *
 * Nothing is started and nothing is written: it reads the path, the environment
 * and one small file.
 */
final class StorageLocation
{
    /**
     * Folder names that sync programs give their own folders. A name is matched
     * whole, without regard to case; "OneDrive - Name" and "Dropbox (Name)" are
     * the forms those two use for a second account.
     */
    private const SYNC_FOLDERS = '/^(?:OneDrive(?: - .+)?|Dropbox(?: \(.+\))?|Google Drive|GoogleDrive|My Drive|iCloudDrive|iCloud Drive|Mobile Documents|Nextcloud|ownCloud|pCloud Drive|pCloudDrive|Box|Box Sync|MEGA|MEGAsync|Syncthing|Seafile|Tresorit|Proton Drive)$/iD';

    /** The environment variables OneDrive sets to its folders on Windows. */
    private const SYNC_ENVIRONMENT = ['OneDrive', 'OneDriveConsumer', 'OneDriveCommercial'];

    /**
     * File systems that are another computer's disk, or a folder shared with
     * another system (9p and drvfs are a Windows disk seen from Linux under WSL;
     * vboxsf, virtiofs and the vmhgfs one are a host's folder seen from a
     * virtual machine).
     */
    private const NETWORK_FILE_SYSTEMS = [
        'nfs', 'nfs4', 'cifs', 'smb', 'smb2', 'smb3', 'smbfs', 'afs', 'ceph', 'glusterfs', 'lustre', 'ncpfs', 'davfs', '9p', 'v9fs', 'drvfs',
        'vboxsf', 'virtiofs', 'fuse.sshfs', 'fuse.rclone', 'fuse.davfs2', 'fuse.glusterfs', 'fuse.gvfsd-fuse', 'fuse.vmhgfs-fuse', 'fuse.s3fs', 'fuse.cephfs',
    ];

    /**
     * Why a folder is not this computer's own disk, or null when nothing says so.
     *
     * @param  array<string, string>|null  $environment  the environment to read OneDrive's folders from (null: this process's)
     * @param  string|null  $mounts  the text of /proc/self/mountinfo (null: read it, where there is one)
     * @return array{kind: 'network'|'sync', reason: string}|null
     */
    public static function risk(string $path, ?array $environment = null, ?string $mounts = null): ?array
    {
        $path = trim($path);

        if ($path === '') {
            return null;
        }

        $slashed = str_replace('\\', '/', $path);

        // \\server\share\folder, however the slashes lean.
        if (preg_match('~^//[^/]+/[^/]+~', $slashed) === 1) {
            return ['kind' => 'network', 'reason' => 'It is on a network share.'];
        }

        foreach (self::SYNC_ENVIRONMENT as $name) {
            $folder = $environment === null ? getenv($name) : ($environment[$name] ?? false);

            if (is_string($folder) && trim($folder) !== '' && self::isInside($slashed, str_replace('\\', '/', trim($folder)))) {
                return ['kind' => 'sync', 'reason' => 'It is in a folder a sync program copies (OneDrive).'];
            }
        }

        foreach (explode('/', $slashed) as $part) {
            if (preg_match(self::SYNC_FOLDERS, $part) === 1) {
                return ['kind' => 'sync', 'reason' => 'It is in a folder a sync program copies ('.$part.').'];
            }
        }

        $type = self::fileSystem($slashed, $mounts ?? self::mounts());

        if ($type !== null && in_array(strtolower($type), self::NETWORK_FILE_SYSTEMS, true)) {
            return ['kind' => 'network', 'reason' => 'It is on a network file system ('.$type.').'];
        }

        return null;
    }

    /** Whether $path is $folder or inside it. Compared without regard to case, as Windows does. */
    private static function isInside(string $path, string $folder): bool
    {
        $path = rtrim(strtolower($path), '/').'/';
        $folder = rtrim(strtolower($folder), '/').'/';

        return $folder !== '/' && str_starts_with($path, $folder);
    }

    /**
     * The kind of file system a folder is on, from the text of mountinfo: the
     * mount point that is the longest start of the path wins. Null when the path
     * is not an absolute Unix path or the list does not say.
     */
    private static function fileSystem(string $path, string $mounts): ?string
    {
        if ($mounts === '' || ! str_starts_with($path, '/')) {
            return null;
        }

        $path = rtrim($path, '/').'/';
        $best = null;
        $bestLength = -1;

        foreach (explode("\n", $mounts) as $line) {
            // "... <mount point> <options> [optional fields] - <file system> <source> <options>"
            $halves = explode(' - ', trim($line), 2);
            $fields = preg_split('/\s+/', $halves[0]);

            if (count($halves) !== 2 || $fields === false || count($fields) < 5) {
                continue;
            }

            // A space in a mount point is written as \040 (and a tab, a line break and a backslash likewise).
            $point = (string) preg_replace_callback('/\\\\([0-7]{3})/', static fn (array $match): string => chr((int) octdec($match[1])), $fields[4]);
            $point = rtrim($point, '/').'/';

            if (str_starts_with($path, $point) && strlen($point) > $bestLength) {
                $best = explode(' ', $halves[1])[0];
                $bestLength = strlen($point);
            }
        }

        return $best === null || $best === '' ? null : $best;
    }

    /** This computer's list of mounted file systems, or an empty string where there is none to read (Windows, a Mac). */
    private static function mounts(): string
    {
        $file = '/proc/self/mountinfo';

        if (DIRECTORY_SEPARATOR !== '/' || ! @is_readable($file)) {
            return '';
        }

        $text = @file_get_contents($file, false, null, 0, 1048576);

        return is_string($text) ? $text : '';
    }
}
