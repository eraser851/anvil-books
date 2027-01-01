<?php

namespace Tests\Feature\Auth;

use Anvil\Platform\Console\Commands\PasswordResetCommand;
use Anvil\Platform\Console\Terminal;
use Anvil\Platform\InstallState;
use Anvil\Platform\Password\ResetNotice;
use Anvil\Platform\Password\ResetPass;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\User;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Process\Process;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\TestCase;

/**
 * "php artisan anvil:password:reset": the way back in on a server. It asks in a terminal,
 * hides what is typed, and refuses without one.
 */
class PasswordResetCommandTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;

    private const OLD = 'the old long password';

    private const NEW = 'a brand new password';

    private const FIRST = 'New password, at least 12 characters (what you type is not shown)';

    private const AGAIN = 'The new password again';

    private function accounts(int $how = 1): void
    {
        foreach (array_slice([[1, 'Odile Brandt', 'odile@example.test'], [2, 'Sam Second', 'sam']], 0, $how) as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make(self::OLD)]);
        }
    }

    private function inATerminal(bool $there = true): void
    {
        $this->app->bind(Terminal::class, static fn (): Terminal => new class($there) extends Terminal
        {
            public function __construct(private readonly bool $there) {}

            public function isThere(): bool
            {
                return $this->there;
            }
        });
    }

    private static function is(string $password, int $id = 1): bool
    {
        return Hash::check($password, (string) DB::table('users')->where('id', $id)->value('password'));
    }

    public function test_it_says_whose_password_it_is_asks_twice_and_sets_it(): void
    {
        $this->accounts();
        $this->inATerminal();
        $user = User::query()->findOrFail(1);
        ResetPass::make($user);
        DB::table('sessions')->insert(['id' => 'one', 'user_id' => 1, 'payload' => '', 'last_activity' => 1]);
        config(['session.driver' => 'database']);

        $this->artisan('anvil:password:reset')
            ->expectsOutputToContain('This sets a new password for Odile Brandt (odile@example.test).')
            ->expectsQuestion(self::FIRST, self::NEW)
            ->expectsQuestion(self::AGAIN, self::NEW)
            ->doesntExpectOutputToContain(self::NEW)
            ->expectsOutputToContain('The password was changed. Sign in with the new one.')
            ->assertSuccessful();

        $this->assertTrue(self::is(self::NEW));
        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertFileDoesNotExist(ResetPass::path());

        $line = HistoryEntry::query()->sole();
        $this->assertSame([Action::PASSWORD_RESET, 1, null, ['name' => 'Odile Brandt', 'how' => 'server', 'signed_out' => 'all']], [$line->action, $line->subject_id, $line->user_id, $line->new_values]);

        $this->post(route('login.store'), ['email' => 'odile@example.test', 'password' => self::NEW])->assertRedirect(route('home'));
        $this->get('/')->assertSee('by a command on the server. If that was not you, change it now.');
        $this->assertFileDoesNotExist(ResetNotice::path(1));
    }

    public function test_on_a_computer_with_the_desktop_app_it_says_so(): void
    {
        config(['anvil.update.install_dir' => '/opt/the-app']);
        $this->accounts();
        $this->inATerminal();

        $this->artisan('anvil:password:reset')->expectsQuestion(self::FIRST, self::NEW)->expectsQuestion(self::AGAIN, self::NEW)->assertSuccessful();

        $this->assertSame('computer', HistoryEntry::query()->sole()->new_values['how']);
        $this->assertStringEndsWith(', by a command on this computer', ResetNotice::words('2028-03-29T14:14:00Z', 'computer'));
    }

    public function test_it_refuses_without_a_terminal(): void
    {
        $this->accounts();
        $this->inATerminal(false);

        [$exit, $printed] = $this->artisanRun('anvil:password:reset');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('has to be run in a terminal', $printed);
        $this->assertStringContainsString('Nothing was changed.', $printed);
        $this->inATerminal();
        [$exit] = $this->artisanRun('anvil:password:reset', ['--no-interaction' => true]);
        $this->assertSame(1, $exit);
        $this->assertTrue(self::is(self::OLD));
    }

    /** As the pages take it: a space at either end is part of a password, and the end of the line is not. */
    public function test_what_is_typed_is_taken_as_it_is(): void
    {
        $this->accounts();
        $this->inATerminal();
        $asked = [];
        $this->app->bind(OutputStyle::class, function ($app, array $given) use (&$asked): OutputStyle {
            return new class($given['input'], $given['output'], $asked) extends OutputStyle
            {
                /** @param  list<Question>  $asked */
                public function __construct(InputInterface $input, OutputInterface $output, private array &$asked)
                {
                    parent::__construct($input, $output);
                }

                public function askQuestion(Question $question): mixed
                {
                    $this->asked[] = $question;
                    $typed = "  twelve letters \t".(count($this->asked) === 1 ? "\r\n" : "\n");

                    return $question->isTrimmable() ? trim($typed) : $typed;
                }
            };
        });

        $this->assertSame(0, $this->artisanRun('anvil:password:reset')[0]);

        $this->assertTrue(self::is("  twelve letters \t"));
        $this->assertFalse(self::is('twelve letters'));
        $this->assertSame([self::FIRST, self::AGAIN], array_map(static fn (Question $question): string => $question->getQuestion(), $asked));

        foreach ($asked as $question) {
            $this->assertTrue($question->isHidden());
            $this->assertFalse($question->isHiddenFallback());
        }
    }

    /** The real question, asked of a real process whose input is a pipe with two passwords in it. */
    public function test_a_password_piped_into_it_is_not_taken(): void
    {
        $code = 'require '.var_export(base_path('vendor/autoload.php'), true).'; exit((new Anvil\Platform\Console\Terminal)->isThere() ? 1 : 0);';
        $process = new Process([PHP_BINARY, '-r', $code], input: self::NEW."\n".self::NEW."\n");

        $this->assertSame(0, $process->run(), $process->getErrorOutput());
    }

    public function test_no_argument_or_option_takes_a_password(): void
    {
        $definition = app(PasswordResetCommand::class)->getDefinition();

        $this->assertSame([], array_keys($definition->getArguments()));
        $this->assertSame(['account', 'launcher'], array_keys($definition->getOptions()));
    }

    public function test_a_refused_password_changes_nothing(): void
    {
        $this->accounts();
        $this->inATerminal();

        foreach ([['short', 'short', 'Use at least 12 characters for the new password.'], [self::NEW, 'another new password', 'The two new passwords do not match.'], ['', '', 'Use at least 12 characters']] as [$first, $again, $says]) {
            $this->artisan('anvil:password:reset')->expectsQuestion(self::FIRST, $first)->expectsQuestion(self::AGAIN, $again)->expectsOutputToContain($says)->assertFailed();
        }

        $this->assertTrue(self::is(self::OLD));
        $this->assertSame(0, HistoryEntry::query()->count());
        $this->assertFileDoesNotExist(ResetNotice::path(1));
    }

    public function test_with_several_accounts_it_asks_which(): void
    {
        $this->accounts(2);
        $this->inATerminal();

        $this->artisan('anvil:password:reset')->expectsOutputToContain('There is more than one account.')->assertFailed();
        $this->artisan('anvil:password:reset', ['--account' => 'nobody'])->expectsOutputToContain('No account has that')->assertFailed();
        $this->artisan('anvil:password:reset', ['--account' => 'Sam'])
            ->expectsOutputToContain('Sam Second (sam)')
            ->expectsQuestion(self::FIRST, self::NEW)
            ->expectsQuestion(self::AGAIN, self::NEW)
            ->assertSuccessful();

        $this->assertTrue(self::is(self::NEW, 2));
        $this->assertTrue(self::is(self::OLD, 1));
    }

    public function test_with_nothing_to_reset_the_launcher_opens_the_app_as_usual(): void
    {
        config(['anvil.update.install_dir' => '/opt/the-app']);

        $this->assertSame(3, $this->artisanRun('anvil:password:reset', ['--launcher' => true])[0], 'no account');
        $this->assertSame(1, $this->artisanRun('anvil:password:reset')[0]);

        $this->accounts();
        unlink(app(InstallState::class)->path());
        $this->assertSame(3, $this->artisanRun('anvil:password:reset', ['--launcher' => true])[0], 'setup not finished');
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertFileDoesNotExist(ResetPass::path());
    }

    public function test_the_menus_pass_is_for_the_owner(): void
    {
        config(['anvil.update.install_dir' => '/opt/the-app']);
        $this->accounts(2);

        $this->assertSame(0, $this->artisanRun('anvil:password:reset', ['--launcher' => true])[0]);
        $this->assertSame(['odile@example.test'], DB::table('password_reset_tokens')->pluck('email')->all());
    }
}
