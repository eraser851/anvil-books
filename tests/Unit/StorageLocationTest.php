<?php

namespace Tests\Unit;

use Anvil\Platform\Support\StorageLocation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whether a folder is on this computer's own disk, as far as the app can tell
 * cheaply: from the path itself, from the environment (where OneDrive says its
 * folder is) and, on Linux, from the list of mounted file systems. A SQLite
 * database on a network drive or in a folder a sync program copies can be
 * damaged, so the app keeps write-ahead logging off there and the pages say so.
 */
class StorageLocationTest extends TestCase
{
    private const MOUNTS = <<<'MOUNTS'
        22 1 8:2 / / rw,relatime shared:1 - ext4 /dev/sda2 rw
        23 22 0:21 / /proc rw,nosuid shared:5 - proc proc rw
        31 22 8:3 / /home rw,relatime shared:9 - ext4 /dev/sda3 rw
        40 31 0:45 / /home/robin/share rw,relatime shared:20 - cifs //nas/share rw,vers=3.0
        41 22 0:46 / /srv/nfs rw,relatime shared:21 - nfs4 nas:/export rw
        42 22 0:47 / /mnt/c rw,noatime - 9p C:\134 rw,aname=drvfs
        43 31 0:48 / /home/robin/remote rw,nosuid,nodev - fuse.sshfs robin@host:/ rw
        44 22 0:49 / /mnt/with\040space rw - nfs nas:/x rw
        MOUNTS;

    /** @return array<string, array{string, string|null, string|null}> path, kind, the word the reason must hold */
    public static function folders(): array
    {
        return [
            'the Windows data folder' => ['C:\Users\Robin\AppData\Local\anvil-books', null, null],
            'a UNC share' => ['\\\\nas\share\anvil-books', 'network', 'network share'],
            'a UNC share with forward slashes' => ['//nas/share/anvil-books', 'network', 'network share'],
            'OneDrive' => ['C:\Users\Robin\OneDrive\Documents\anvil-books', 'sync', 'OneDrive'],
            'OneDrive for work' => ['C:\Users\Robin\OneDrive - Juniper Lane\anvil-books', 'sync', 'OneDrive - Juniper Lane'],
            'Dropbox on Windows' => ['D:\Dropbox\anvil-books', 'sync', 'Dropbox'],
            'Dropbox for a team' => ['C:\Users\Robin\Dropbox (Juniper Lane)\books', 'sync', 'Dropbox (Juniper Lane)'],
            'Google Drive' => ['C:\Users\Robin\Google Drive\books', 'sync', 'Google Drive'],
            'Google Drive, as a drive letter folder' => ['G:\My Drive\books', 'sync', 'My Drive'],
            'iCloud on Windows' => ['C:\Users\Robin\iCloudDrive\books', 'sync', 'iCloudDrive'],
            'Dropbox on Linux' => ['/home/robin/Dropbox/anvil-books', 'sync', 'Dropbox'],
            'Nextcloud' => ['/home/robin/Nextcloud/anvil-books', 'sync', 'Nextcloud'],
            'Syncthing' => ['/home/robin/Syncthing/books', 'sync', 'Syncthing'],
            'iCloud on a Mac' => ['/Users/robin/Library/Mobile Documents/com~apple~CloudDocs/books', 'sync', 'Mobile Documents'],
            'the Linux data folder' => ['/home/robin/.local/share/anvil-books', null, null],
            'a folder that only sounds like one' => ['/home/robin/Boxes/Synced notes/Dropbox-old/books', null, null],
            'a Windows share mounted on Linux' => ['/home/robin/share/anvil-books', 'network', 'cifs'],
            'NFS' => ['/srv/nfs/anvil-books', 'network', 'nfs4'],
            'a Windows disk seen from WSL' => ['/mnt/c/Users/Robin/anvil-books', 'network', '9p'],
            'a folder over SSH' => ['/home/robin/remote/books', 'network', 'fuse.sshfs'],
            'a mount point with a space in its name' => ['/mnt/with space/books', 'network', 'nfs'],
            'beside a mount point, not inside it' => ['/home/robin/shared-notes/books', null, null],
        ];
    }

    #[DataProvider('folders')]
    public function test_it_tells_a_network_or_synced_folder_from_the_computers_own_disk(string $path, ?string $kind, ?string $word): void
    {
        $risk = StorageLocation::risk($path, [], self::MOUNTS);

        if ($kind === null) {
            $this->assertNull($risk, $risk['reason'] ?? '');

            return;
        }

        $this->assertNotNull($risk, 'nothing was found');
        $this->assertSame($kind, $risk['kind']);
        $this->assertStringContainsString($word, $risk['reason']);
    }

    public function test_the_folder_onedrive_names_in_the_environment_counts_whatever_it_is_called(): void
    {
        $environment = ['OneDrive' => 'D:\Cloud\Files', 'OneDriveCommercial' => 'D:\Work Files'];

        $this->assertSame('sync', StorageLocation::risk('D:\Cloud\Files\anvil-books', $environment, '')['kind'] ?? null);
        $this->assertSame('sync', StorageLocation::risk('d:\work files\books\data', $environment, '')['kind'] ?? null, 'Windows paths are compared without regard to case');
        $this->assertNull(StorageLocation::risk('D:\Cloud\Filestore\anvil-books', $environment, ''), 'a folder that only starts with the same letters');
        $this->assertNull(StorageLocation::risk('D:\Other\anvil-books', $environment, ''));
    }

    public function test_the_reason_is_a_plain_sentence_about_the_folder(): void
    {
        $this->assertSame('It is in a folder a sync program copies (OneDrive).', StorageLocation::risk('C:\Users\Robin\OneDrive\books', [], '')['reason']);
        $this->assertSame('It is on a network share.', StorageLocation::risk('\\\\nas\share\books', [], '')['reason']);
        $this->assertSame('It is on a network file system (nfs4).', StorageLocation::risk('/srv/nfs/books', [], self::MOUNTS)['reason']);
    }

    public function test_with_no_list_of_mounts_only_the_path_and_the_environment_are_looked_at(): void
    {
        $this->assertNull(StorageLocation::risk('/srv/nfs/anvil-books', [], ''));
        $this->assertNull(StorageLocation::risk('/srv/nfs/anvil-books', [], null), 'this computer\'s own mounts do not hold the made-up folder');
    }
}
