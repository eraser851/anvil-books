<?php

namespace Tests\Unit\Backup;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\SealedSecrets;
use Anvil\Platform\Transfer\TransferException;
use LogicException;
use Tests\Support\RecordingSecretKeeper;
use Tests\TestCase;

/**
 * The secrets entry of a backup as text: how it is written, that only exactly
 * that is read back, and its limits. (Backups that carry it are tested in
 * Tests\Feature\Backup\SealedSecretsTest.)
 */
class SealedSecretsEntryTest extends TestCase
{
    protected function tearDown(): void
    {
        RecordingSecretKeeper::reset();

        parent::tearDown();
    }

    public function test_an_entry_is_one_line_of_json_in_name_order_and_reads_back_byte_for_byte(): void
    {
        $secrets = ['vault_key' => "\x00\xff key \n", 'a_second' => random_bytes(SealedSecrets::MAX_SECRET_BYTES), 'z' => 'x'];

        $entry = SealedSecrets::encode($secrets);

        $this->assertSame('{"a_second":"'.base64_encode($secrets['a_second']).'","vault_key":"AP8ga2V5IAo=","z":"eA=="}'."\n", $entry);
        $this->assertSame(['a_second', 'vault_key', 'z'], array_keys(SealedSecrets::decode($entry)));

        foreach (SealedSecrets::decode($entry) as $name => $bytes) {
            $this->assertSame(bin2hex($secrets[$name]), bin2hex($bytes), $name);
        }
    }

    public function test_the_limits_hold_exactly_at_their_edges(): void
    {
        $sixteen = [];
        foreach (range(1, SealedSecrets::MAX_SECRETS) as $index) {
            $sixteen['secret_'.$index] = str_repeat('k', SealedSecrets::MAX_SECRET_BYTES);
        }

        $entry = SealedSecrets::encode($sixteen);
        $this->assertLessThanOrEqual(SealedSecrets::MAX_ENTRY_BYTES, strlen($entry), 'the largest entry a backup can write is one a restore reads');
        $this->assertCount(SealedSecrets::MAX_SECRETS, SealedSecrets::decode($entry));

        $this->assertTrue(SealedSecrets::isName('a'));
        $this->assertTrue(SealedSecrets::isName('a'.str_repeat('b', 31)));
        $this->assertFalse(SealedSecrets::isName('a'.str_repeat('b', 32)));
        foreach (['', '1key', '_key', 'Key', 'vault-key', 'vault key', 'vault.key', "key\n", 'ключ', '../key'] as $name) {
            $this->assertFalse(SealedSecrets::isName($name), $name);
        }
    }

    public function test_what_an_application_must_not_put_in_a_backup_is_its_mistake(): void
    {
        foreach ([
            [],
            ['vault_key' => ''],
            ['vault_key' => str_repeat('k', SealedSecrets::MAX_SECRET_BYTES + 1)],
            ['Vault' => 'x'],
            ['vault_key' => 12],
            array_fill_keys(array_map(static fn (int $i): string => 's'.$i, range(1, SealedSecrets::MAX_SECRETS + 1)), 'x'),
        ] as $index => $secrets) {
            try {
                SealedSecrets::encode($secrets);
                $this->fail("Case {$index} was written.");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_damaged_entry_is_a_transfer_error_that_never_quotes_a_secret(): void
    {
        $good = base64_encode('the real key bytes');

        foreach ([
            '{"vault_key":"'.$good.'"}',            // no line end
            '{"vault_key":"'.$good.'"}'."\r\n",
            ' {"vault_key":"'.$good.'"}'."\n",
            '{"vault_key":"'.$good.'","x":null}'."\n",
            '{"vault_key":["'.$good.'"]}'."\n",
            '{"0":"'.$good.'"}'."\n",
            '"'.$good.'"'."\n",
            'null',
            '',
        ] as $index => $entry) {
            try {
                SealedSecrets::decode($entry);
                $this->fail("Case {$index} was read.");
            } catch (TransferException $exception) {
                $this->assertStringStartsWith('The secrets in this backup (data/secrets.json) are damaged', $exception->getMessage(), "case {$index}");
                $this->assertStringNotContainsString($good, $exception->getMessage());
                $this->assertStringNotContainsString('the real key bytes', $exception->getMessage());
            }
        }
    }

    public function test_a_restore_needs_a_keeper_for_every_secret_and_any_keeper_may_hear_none(): void
    {
        config(['anvil.backup_secrets' => ['vault_key' => RecordingSecretKeeper::class]]);

        $this->assertSame(['vault_key'], array_keys(SealedSecrets::keepersFor(['vault_key' => 'x'])));
        $this->assertSame(['vault_key'], array_keys(SealedSecrets::keepersFor([])));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('holds a secret of a kind ("other_key") that this version of');

        SealedSecrets::keepersFor(['vault_key' => 'x', 'other_key' => 'y']);
    }

    public function test_gather_asks_each_keeper_and_leaves_out_one_with_nothing_to_carry(): void
    {
        config(['anvil.backup_secrets' => ['vault_key' => RecordingSecretKeeper::class]]);

        RecordingSecretKeeper::$give = null;
        $this->assertSame([], SealedSecrets::gather());

        RecordingSecretKeeper::$give = 'bytes';
        $this->assertSame(['vault_key' => 'bytes'], SealedSecrets::gather());
        $this->assertSame(2, RecordingSecretKeeper::$asked);
    }

    public function test_forget_overwrites_and_empties_the_list(): void
    {
        $secrets = ['vault_key' => str_repeat('k', 32)];

        SealedSecrets::forget($secrets);

        $this->assertSame([], $secrets);
    }
}
