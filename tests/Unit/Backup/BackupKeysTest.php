<?php

namespace Tests\Unit\Backup;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupSecret;
use Anvil\Platform\Backup\KdfParams;
use Anvil\Platform\Backup\KeySource;
use Error;
use LogicException;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Symfony\Component\VarDumper\Dumper\HtmlDumper;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * The key file, the passphrase, the cost of turning a passphrase into a key,
 * and where the secret comes from.
 */
class BackupKeysTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;

    private function file(string $name = 'key.txt'): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.$name;
    }

    /** What serializing a secret gives: nothing, because it refuses. */
    private function tryToSerialize(BackupSecret $secret): string
    {
        try {
            return serialize($secret);
        } catch (LogicException) {
            return '';
        }
    }

    // The key file ---------------------------------------------------------------

    public function test_a_new_key_file_holds_one_random_key_and_explains_itself(): void
    {
        $text = BackupKeyFile::newContents();

        $this->assertStringStartsWith('# Anvil Books backup key.', $text);
        $this->assertStringContainsString('Keep a copy somewhere other than this computer', $text);
        $this->assertMatchesRegularExpression('/^anvil-backup-key:1:[A-Za-z0-9+\/]{43}=$/m', $text);
        $this->assertNotSame($text, BackupKeyFile::newContents(), 'every key file is new');
        $this->assertSame(32, strlen(BackupKeyFile::parse($text)));
    }

    public function test_a_key_file_is_made_once_private_and_never_replaced(): void
    {
        $this->assertTrue(BackupKeyFile::create($this->file()));

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0600, fileperms($this->file()) & 0777);
        }

        $before = file_get_contents($this->file());

        $this->assertFalse(BackupKeyFile::create($this->file()));
        $this->assertSame($before, file_get_contents($this->file()));
        $this->assertSame(32, strlen(BackupKeyFile::read($this->file())));
    }

    public function test_a_key_file_that_is_damaged_is_refused(): void
    {
        $good = BackupKeyFile::newContents();
        $line = trim(substr($good, (int) strrpos($good, "\n", -2)));

        $cases = [
            'empty' => '',
            'only comments' => "# nothing\n",
            'not a key' => "hello\n",
            'two keys' => $good.$line."\n",
            'cut short' => substr($good, 0, -10)."\n",
            'bad base64' => "anvil-backup-key:1:!!!!\n",
            'another version' => str_replace(':1:', ':2:', $good),
            'text after the key' => $good."and more\n",
        ];

        foreach ($cases as $what => $text) {
            try {
                BackupKeyFile::parse($text);
                $this->fail("accepted: {$what}");
            } catch (BackupException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_reading_a_key_file_refuses_a_missing_or_huge_file(): void
    {
        try {
            BackupKeyFile::read($this->file('missing'));
            $this->fail('read a file that is not there');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('could not be found', $exception->getMessage());
        }

        file_put_contents($this->file('huge'), str_repeat('x', 5000));

        $this->expectException(BackupException::class);
        BackupKeyFile::read($this->file('huge'));
    }

    public function test_an_error_about_a_key_file_never_repeats_what_it_held(): void
    {
        file_put_contents($this->file('bad'), "anvil-backup-key:1:SECRETSECRETSECRET\n");

        try {
            BackupKeyFile::read($this->file('bad'));
            $this->fail('accepted');
        } catch (BackupException $exception) {
            $this->assertStringNotContainsString('SECRETSECRET', $exception->getMessage());
        }
    }

    // The secret itself ----------------------------------------------------------

    public function test_a_passphrase_must_be_long_enough_but_not_absurd(): void
    {
        $this->assertSame('passphrase', BackupSecret::passphrase('twelve chars')->kind());
        $this->assertSame('passphrase', BackupSecret::passphrase('日本語日本語日本語日本語')->kind(), 'characters, not bytes, are counted');

        foreach (['', 'a-b-c', 'eleven char'] as $short) {
            try {
                BackupSecret::passphrase($short);
                $this->fail("accepted: {$short}");
            } catch (BackupException $exception) {
                $this->assertStringContainsString('too short', $exception->getMessage());

                if ($short !== '') {
                    $this->assertStringNotContainsString($short, $exception->getMessage());
                }
            }
        }

        $this->expectException(BackupException::class);
        BackupSecret::passphrase(str_repeat('a', 1025));
    }

    public function test_a_key_must_be_exactly_32_bytes(): void
    {
        $this->assertSame('keyfile', BackupSecret::keyFile(random_bytes(32))->kind());

        $this->expectException(BackupException::class);
        BackupSecret::keyFile(random_bytes(31));
    }

    public function test_a_secret_cannot_be_printed_dumped_serialized_or_copied(): void
    {
        $secret = BackupSecret::passphrase('this must never be printed');

        ob_start();
        var_dump($secret);
        print_r($secret);
        var_export($secret);
        $dumped = (string) ob_get_clean();

        $this->assertStringNotContainsString('never be printed', $dumped);
        $this->assertStringContainsString('passphrase', $dumped);

        $this->assertStringNotContainsString('never be printed', json_encode($secret) ?: '');
        $this->assertStringNotContainsString('never be printed', (string) json_encode(get_object_vars($secret)));

        try {
            serialize($secret);
            $this->fail('serialized');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        // Not even copied: a copy would share the value, and wiping one would wipe the other.
        $this->expectException(Error::class);
        $copy = clone $secret;
    }

    public function test_the_same_secret_makes_the_same_wrapping_key_and_another_makes_another(): void
    {
        $kdf = ['salt' => str_repeat('s', 16), 'opslimit' => 4, 'memlimit' => 16 * 1024 * 1024];

        $one = BackupSecret::passphrase('the very same passphrase')->wrapKey($kdf);

        $this->assertSame(32, strlen($one));
        $this->assertSame($one, BackupSecret::passphrase('the very same passphrase')->wrapKey($kdf));
        $this->assertNotSame($one, BackupSecret::passphrase('the very same passphrase!')->wrapKey($kdf));
        $this->assertNotSame($one, BackupSecret::passphrase('the very same passphrase')->wrapKey([...$kdf, 'salt' => str_repeat('t', 16)]));

        $key = random_bytes(32);
        $wrap = BackupSecret::keyFile($key)->wrapKey(null);
        $this->assertSame(32, strlen($wrap));
        $this->assertNotSame($key, $wrap, 'the key from the file is never used as it is');
        $this->assertSame($wrap, BackupSecret::keyFile($key)->wrapKey(null));
    }

    // The cost -------------------------------------------------------------------

    public function test_the_cost_profiles_and_the_default(): void
    {
        $this->assertSame(['low-memory', 'interactive', 'moderate', 'sensitive'], KdfParams::profiles());

        $moderate = KdfParams::profile('moderate');
        $this->assertSame(3, $moderate->opslimit);
        $this->assertSame(256 * 1024 * 1024, $moderate->memlimit);

        $this->assertSame(2, KdfParams::profile('interactive')->opslimit);
        $this->assertSame(1024 * 1024 * 1024, KdfParams::profile('sensitive')->memlimit);

        foreach (KdfParams::profiles() as $name) {
            $profile = KdfParams::profile($name);
            $this->assertTrue(KdfParams::acceptable($profile->opslimit, $profile->memlimit), $name.' is not acceptable to a reader');
        }

        config(['anvil.backup.kdf' => null]);
        $this->assertSame(256 * 1024 * 1024, KdfParams::fromConfig()->memlimit, 'the default is moderate');

        config(['anvil.backup.kdf' => 'interactive']);
        $this->assertSame(2, KdfParams::fromConfig()->opslimit);
    }

    public function test_a_cost_profile_that_does_not_exist_is_refused_with_the_names_that_do(): void
    {
        config(['anvil.backup.kdf' => 'cheap']);

        try {
            KdfParams::fromConfig();
            $this->fail('accepted');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('low-memory, interactive, moderate, sensitive', $exception->getMessage());
        }
    }

    public function test_a_reader_accepts_only_costs_within_bounds(): void
    {
        $this->assertTrue(KdfParams::acceptable(1, 8 * 1024 * 1024));
        $this->assertTrue(KdfParams::acceptable(16, 1024 * 1024 * 1024));
        $this->assertFalse(KdfParams::acceptable(0, 64 * 1024 * 1024));
        $this->assertFalse(KdfParams::acceptable(17, 64 * 1024 * 1024));
        $this->assertFalse(KdfParams::acceptable(3, 8 * 1024 * 1024 - 1));
        $this->assertFalse(KdfParams::acceptable(3, 1024 * 1024 * 1024 + 1));
    }

    // Where the secret comes from -------------------------------------------------

    private function describe(): array
    {
        return app(KeySource::class)->describe();
    }

    public function test_with_nothing_set_there_is_no_key_and_the_page_can_offer_to_make_one(): void
    {
        $status = $this->describe();

        $this->assertFalse($status['set']);
        $this->assertTrue($status['canCreate']);
        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key', $status['defaultPath']);

        try {
            app(KeySource::class)->resolve();
            $this->fail('a key came from nowhere');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('No backup key is set', $exception->getMessage());
            $this->assertStringContainsString('anvil:backup:key', $exception->getMessage());
            $this->assertStringContainsString('ANVIL_BACKUP_PASSPHRASE', $exception->getMessage());
        }
    }

    public function test_the_default_key_file_in_the_data_folder_is_used_when_it_exists(): void
    {
        $path = $this->useKeyFile();
        $status = $this->describe();

        $this->assertTrue($status['set']);
        $this->assertSame('key file', $status['kind']);
        $this->assertSame($path, $status['path']);
        $this->assertNull($status['problem']);
        $this->assertFalse($status['canCreate']);
        $this->assertSame('keyfile', app(KeySource::class)->resolve()->kind());
    }

    public function test_the_order_is_passphrase_then_passphrase_file_then_key_file_then_the_default_and_the_rest_are_named_as_ignored(): void
    {
        $this->useKeyFile();
        $named = $this->file('named.key');
        BackupKeyFile::create($named);
        $phraseFile = $this->file('phrase.txt');
        file_put_contents($phraseFile, "a passphrase in a file\n");

        // The default alone.
        $this->assertSame('key file', $this->describe()['kind']);

        // A named key file beats the default one.
        config(['anvil.backup.key_file' => $named]);
        $status = $this->describe();
        $this->assertSame($named, $status['path']);

        // A passphrase file beats both.
        config(['anvil.backup.passphrase_file' => $phraseFile]);
        $status = $this->describe();
        $this->assertSame('passphrase', $status['kind']);
        $this->assertSame($phraseFile, $status['path']);
        $this->assertCount(1, $status['ignored']);

        // The passphrase in the environment beats everything.
        config(['anvil.backup.passphrase' => 'a passphrase in the environment']);
        $status = $this->describe();
        $this->assertSame('passphrase', $status['kind']);
        $this->assertNull($status['path']);
        $this->assertCount(2, $status['ignored']);
        $this->assertStringContainsString('ANVIL_BACKUP_PASSPHRASE', (string) $status['label']);
    }

    public function test_a_passphrase_file_loses_one_line_break_and_nothing_else(): void
    {
        $kdf = ['salt' => str_repeat('s', 16), 'opslimit' => 4, 'memlimit' => 16 * 1024 * 1024];
        $expected = BackupSecret::passphrase('words go here and here')->wrapKey($kdf);

        foreach (["words go here and here\n", "words go here and here\r\n", 'words go here and here'] as $contents) {
            file_put_contents($this->file('p.txt'), $contents);

            $this->assertSame($expected, KeySource::fromPassphraseFile($this->file('p.txt'))->wrapKey($kdf));
        }

        file_put_contents($this->file('p.txt'), "words go here and here\n\n");
        $this->assertNotSame($expected, KeySource::fromPassphraseFile($this->file('p.txt'))->wrapKey($kdf), 'a second line break is part of the passphrase');
    }

    public function test_a_passphrase_file_saved_by_a_windows_editor_gives_the_passphrase_that_was_typed(): void
    {
        $kdf = ['salt' => str_repeat('s', 16), 'opslimit' => 4, 'memlimit' => 16 * 1024 * 1024];
        $expected = BackupSecret::passphrase('words go here and here')->wrapKey($kdf);

        // UTF-8 with a byte order mark, with CRLF, as PowerShell 5.1 and Notepad write it.
        foreach ([
            "\xEF\xBB\xBFwords go here and here\r\n",
            "\xEF\xBB\xBFwords go here and here",
            "\xEF\xBB\xBFwords go here and here\n",
        ] as $contents) {
            file_put_contents($this->file('p.txt'), $contents);

            $this->assertSame($expected, KeySource::fromPassphraseFile($this->file('p.txt'))->wrapKey($kdf));
        }
    }

    public function test_a_passphrase_file_saved_as_utf_16_is_refused_with_a_reason(): void
    {
        $text = "words go here and here\r\n";

        foreach ([
            "\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'),
            "\xFE\xFF".mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'),
        ] as $contents) {
            file_put_contents($this->file('p.txt'), $contents);

            try {
                KeySource::fromPassphraseFile($this->file('p.txt'));
                $this->fail('a UTF-16 file was taken as a passphrase');
            } catch (BackupException $exception) {
                $this->assertStringContainsString('saved as UTF-16', $exception->getMessage());
                $this->assertStringContainsString('UTF-8', $exception->getMessage());
            }
        }
    }

    public function test_a_key_file_with_a_byte_order_mark_still_reads(): void
    {
        $text = BackupKeyFile::newContents();
        $key = BackupKeyFile::parse($text);

        $this->assertSame($key, BackupKeyFile::parse("\xEF\xBB\xBF".$text));
        $this->assertSame($key, BackupKeyFile::parse("\xEF\xBB\xBF".str_replace("\n", "\r\n", $text)));
    }

    public function test_the_dumpers_of_symfony_and_tinker_show_only_the_kind_of_a_secret(): void
    {
        $secret = BackupSecret::passphrase('this phrase must never be dumped');

        $cloner = new VarCloner;
        $dumper = new CliDumper(null, null, 0);
        $output = (string) $dumper->dump($cloner->cloneVar($secret), true);

        $this->assertStringContainsString('BackupSecret', $output);
        $this->assertStringNotContainsString('never be dumped', $output);

        $html = new HtmlDumper;
        $this->assertStringNotContainsString('never be dumped', (string) $html->dump($cloner->cloneVar($secret), true));

        $this->assertStringNotContainsString('never be dumped', (string) json_encode((array) $secret));
        $this->assertStringNotContainsString('never be dumped', $this->tryToSerialize($secret));
    }

    public function test_an_exception_trace_does_not_print_a_secret_that_was_passed_in(): void
    {
        try {
            BackupSecret::passphrase('short one');
            $this->fail('accepted');
        } catch (BackupException $exception) {
            $this->assertStringNotContainsString('short one', $exception->getTraceAsString());
        }

        try {
            BackupSecret::keyFile('not 32 bytes of key material');
            $this->fail('accepted');
        } catch (BackupException $exception) {
            $this->assertStringNotContainsString('key material', $exception->getTraceAsString());
        }
    }

    public function test_a_key_that_cannot_be_used_is_reported_without_its_value(): void
    {
        config(['anvil.backup.passphrase' => 'too short']);
        $status = $this->describe();

        $this->assertTrue($status['set']);
        $this->assertStringContainsString('too short', (string) $status['problem']);
        $this->assertStringNotContainsString('too short"', (string) json_encode($status));

        config(['anvil.backup.passphrase' => null, 'anvil.backup.key_file' => $this->file('missing.key')]);
        $this->assertStringContainsString('could not be found', (string) $this->describe()['problem']);

        file_put_contents($this->file('bad.key'), "garbage\n");
        config(['anvil.backup.key_file' => $this->file('bad.key')]);
        $this->assertNotNull($this->describe()['problem']);

        config(['anvil.backup.key_file' => null, 'anvil.backup.passphrase_file' => $this->file('missing.txt')]);
        $this->assertStringContainsString('could not be found', (string) $this->describe()['problem']);
    }

    public function test_the_description_of_the_key_never_holds_the_key(): void
    {
        $path = $this->useKeyFile();
        $key = BackupKeyFile::read($path);

        $dump = json_encode($this->describe(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString(base64_encode($key), $dump);
        $this->assertStringNotContainsString(bin2hex($key), $dump);

        config(['anvil.backup.passphrase' => 'a passphrase nobody may see']);
        $this->assertStringNotContainsString('nobody may see', (string) json_encode($this->describe(), JSON_THROW_ON_ERROR));
    }
}
