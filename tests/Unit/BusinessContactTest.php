<?php

namespace Tests\Unit;

use Anvil\Platform\BusinessContact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules for the business's phone and email (Anvil\Platform\BusinessContact), which the
 * Branding page, settings.json and the columns of issued documents all go by.
 */
class BusinessContactTest extends TestCase
{
    /** @return array<string, array{string, string, string|null}> field, what is typed, what is kept (null: nothing) */
    public static function kept(): array
    {
        return [
            'a phone' => ['phone', '(555) 555-0142', '(555) 555-0142'],
            'a country code and an extension' => ['phone', '+44 20 5550 0142 ext. 7', '+44 20 5550 0142 ext. 7'],
            'words' => ['phone', '555-TUNE, ask for Jo', '555-TUNE, ask for Jo'],
            'spaces around it' => ['phone', "  555-0142 \t\r\n", '555-0142'],
            'the unseen marks a contact card copies around a number' => ['phone', "\u{202A}555-0142\u{202C}", '555-0142'],
            'as long as it may be' => ['phone', str_repeat('5', BusinessContact::PHONE_LIMIT), str_repeat('5', BusinessContact::PHONE_LIMIT)],
            'letters of two bytes, as long as it may be' => ['phone', str_repeat('é', BusinessContact::PHONE_LIMIT), str_repeat('é', BusinessContact::PHONE_LIMIT)],
            'no phone' => ['phone', " \u{00A0}\u{200B} ", null],
            'an email' => ['email', 'office@example.com', 'office@example.com'],
            'a tag and a longer host' => ['email', ' first.last+books@mail.example.co.uk ', 'first.last+books@mail.example.co.uk'],
            'another alphabet' => ['email', 'büro@müller.example', 'büro@müller.example'],
            'an email as long as it may be' => ['email', str_repeat('a', BusinessContact::EMAIL_LIMIT - 12).'@example.com', str_repeat('a', BusinessContact::EMAIL_LIMIT - 12).'@example.com'],
            'no email' => ['email', '', null],
        ];
    }

    #[DataProvider('kept')]
    public function test_what_may_be_kept(string $field, string $typed, ?string $kept): void
    {
        $this->assertSame($kept, BusinessContact::clean($typed));

        if ($kept !== null) {
            $this->assertNull(BusinessContact::problem($field, $kept));
        }
    }

    /** @return array<string, array{string, string, string}> field, what is typed, what is said */
    public static function refused(): array
    {
        $onePhone = 'Type the phone on one line, with no tabs or hidden characters in it.';
        $oneEmail = 'Type the email on one line, with no tabs or hidden characters in it.';
        $address = 'Type the email as one address, such as office@example.com, or leave it empty.';

        return [
            'two phones on two lines' => ['phone', "555-0142\n555-0143", $onePhone],
            'a tab' => ['phone', "555\t0142", $onePhone],
            'a null byte' => ['phone', "555\x000142", $onePhone],
            'a mark that turns the text around' => ['phone', "555\u{202E}0142", $onePhone],
            'a line separator' => ['phone', "555\u{2028}0142", $onePhone],
            'bytes that are not text' => ['phone', "555\xC3\x28", $onePhone],
            'a phone too long' => ['phone', str_repeat('5', BusinessContact::PHONE_LIMIT + 1), 'Use a phone of 40 characters or fewer.'],
            'two emails on two lines' => ['email', "a@example.com\nb@example.com", $oneEmail],
            'an email too long' => ['email', str_repeat('a', BusinessContact::EMAIL_LIMIT - 11).'@example.com', 'Use an email of 255 characters or fewer.'],
            'no @' => ['email', 'office.example.com', $address],
            'two @' => ['email', 'office@@example.com', $address],
            'nothing before the @' => ['email', '@example.com', $address],
            'no dot in the host' => ['email', 'office@localhost', $address],
            'a dot at the end' => ['email', 'office@example.com.', $address],
            'two addresses' => ['email', 'a@example.com, b@example.com', $address],
            'a name around it' => ['email', 'Office <office@example.com>', $address],
            'a space in it' => ['email', 'the office@example.com', $address],
            'a web address' => ['email', 'https://example.com', $address],
        ];
    }

    #[DataProvider('refused')]
    public function test_what_is_refused_and_what_it_says(string $field, string $typed, string $says): void
    {
        $this->assertSame($says, BusinessContact::problem($field, (string) BusinessContact::clean($typed)));
    }
}
