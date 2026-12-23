<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\ImportChoices;
use App\Banking\ImportTicks;
use App\Banking\WaitingFiles;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ImportsBankFiles;
use Tests\TestCase;

/**
 * Where a statement file waits (App\Banking\WaitingFiles): sealed, one
 * person's, for a day, in no export and no backup, and gone once it is
 * imported or put away.
 */
class WaitingFilesTest extends TestCase
{
    use ImportsBankFiles;
    use RunsOnEngines;

    private const BYTES = "Date,Description,Check No.,Amount\n05/06/2027,PELLBROOK HOSTING,,-1.00\n";

    private function files(): WaitingFiles
    {
        return app(WaitingFiles::class);
    }

    private function path(string $id): string
    {
        return $this->dataDirectory().'/bank-import/'.$id;
    }

    public function test_a_file_waits_sealed_and_comes_back_whole(): void
    {
        $bytes = "\x00\xff".self::BYTES;
        $waiting = $this->files()->put(7, 'checking.csv', $bytes);
        $found = $this->files()->find($waiting->id);
        $this->assertSame([7, 'checking.csv', $bytes], [$found?->accountId, $found?->name, $found?->bytes]);

        $sealed = (string) file_get_contents($this->path($waiting->id));
        foreach (['PELLBROOK', 'checking.csv', base64_encode('PELLBROOK HOSTING')] as $plain) {
            $this->assertStringNotContainsString($plain, $sealed);
        }

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $waiting->id);
        $this->assertStringNotContainsString('public', $this->path($waiting->id));
        $this->files()->forget($waiting->id);
        $this->files()->forget($waiting->id);
        $this->assertNull($this->files()->find($waiting->id));
    }

    public function test_only_the_person_who_gave_it_can_open_it(): void
    {
        $this->actingAs($this->signedInUser());
        $id = $this->files()->put(7, 'a', self::BYTES)->id;
        $other = new User(['name' => 'Someone Else', 'email' => 'else@example.test']);
        $other->id = 2;
        $this->actingAs($other);
        $this->assertNull($this->files()->find($id));

        // Nor can someone signed out.
        auth()->forgetUser();
        $this->assertNull($this->files()->find($id));
        $this->actingAs($other);

        // Nor can they put it away.
        app(BankImports::class)->cancel($id);
        $this->assertSame([$id], $this->filesWaiting());
    }

    public function test_no_name_leads_out_of_the_folder_and_a_changed_file_is_not_opened(): void
    {
        file_put_contents($this->dataDirectory().'/keep.txt', 'x');

        foreach (['../keep.txt', '..\\keep.txt', '', 'x', str_repeat('g', 40), str_repeat('f', 40)."\n"] as $name) {
            $this->assertNull($this->files()->find($name));
            $this->files()->forget($name);
        }

        $this->assertFileExists($this->dataDirectory().'/keep.txt');
        $id = $this->files()->put(7, 'a', self::BYTES)->id;
        file_put_contents($this->path($id), 'damaged');
        $this->assertNull($this->files()->find($id));
    }

    public function test_a_file_waits_a_day_and_is_then_swept(): void
    {
        $this->travelTo('2027-05-10 12:00:00');
        $old = $this->files()->put(7, 'a', self::BYTES)->id;
        $this->travelTo('2027-05-10 18:00:00');
        $new = $this->files()->put(7, 'b', self::BYTES)->id;
        file_put_contents($this->path('someone-elses.txt'), 'x');

        $this->travelTo('2027-05-11 11:59:59');
        $this->assertSame([0, 'a'], [$this->files()->sweep(), $this->files()->find($old)?->name]);
        $this->travelTo('2027-05-11 12:00:00');
        $this->assertNull($this->files()->find($old), 'too old, swept or not');
        $this->assertSame(1, $this->files()->sweep());
        $this->assertSame([$new, 'someone-elses.txt'], $this->filesWaiting(), 'only what this wrote is deleted');

        // The next file given sweeps too, and the schedule does where one runs.
        $this->travelTo('2027-05-13 12:00:00');
        $last = $this->files()->put(7, 'c', self::BYTES)->id;
        $this->assertSame([$last, 'someone-elses.txt'], $this->filesWaiting());
        $sweeps = array_values(array_filter(app(Schedule::class)->events(), static fn (Event $event): bool => str_contains((string) $event->description, 'bank files')));
        $this->assertCount(1, $sweeps);
        $this->assertSame('0 * * * *', $sweeps[0]->expression);
        $this->travelTo('2027-05-15 12:00:00');
        $sweeps[0]->run($this->app);
        $this->assertSame(['someone-elses.txt'], $this->filesWaiting());
    }

    public function test_a_refused_file_leaves_and_a_refused_form_keeps_it(): void
    {
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
        $service = app(BankImports::class);
        $id = $service->offer($this->accountId('1010'), 'a.csv', self::BYTES)->id;

        try {
            $service->import($id, new ImportChoices, new ImportTicks, md5('x'));
            $this->fail('Its columns were not answered.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::FILE_NEEDS_ANSWERS], $refused->reasons());
        }

        $this->assertSame([$id], $this->filesWaiting(), 'the person can still answer');

        // An import undone by its caller keeps the file as well.
        try {
            DB::transaction(function () use ($service, $id): void {
                $service->import($id, new ImportChoices(columns: $this->columns()), new ImportTicks, md5('x'));
                throw new RuntimeException('Undone');
            });
        } catch (RuntimeException) {
            $this->assertSame([$id], $this->filesWaiting());
        }

        // One that brings in nothing lets it go.
        $service->import($id, new ImportChoices(columns: $this->columns()), new ImportTicks([1]), md5('x'));
        $this->assertSame([], $this->filesWaiting());
    }
}
