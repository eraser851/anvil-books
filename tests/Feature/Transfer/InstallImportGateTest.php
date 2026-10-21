<?php

namespace Tests\Feature\Transfer;

use Anvil\Platform\SetupCode;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\StartsUninstalled;
use Tests\TestCase;

/**
 * The import page is behind the same gates as the rest of setup: the setup
 * code first, and then the database step.
 */
class InstallImportGateTest extends TestCase
{
    use StartsUninstalled;

    private function upload(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('export.zip', 'whatever');
    }

    public function test_it_is_closed_until_the_setup_code_has_been_entered(): void
    {
        $this->get(route('install.import'))->assertRedirect(route('install.welcome'));
        $this->post(route('install.import.store'), ['export' => $this->upload()])->assertRedirect(route('install.welcome'));
    }

    public function test_it_is_closed_until_the_database_step_is_done(): void
    {
        $this->post(route('install.unlock'), ['code' => app(SetupCode::class)->current()])->assertRedirect(route('install.database'));

        $this->get(route('install.import'))->assertRedirect(route('install.database'));
        $this->post(route('install.import.store'), ['export' => $this->upload()])->assertRedirect(route('install.database'));
    }

    public function test_a_wrong_code_does_not_open_it(): void
    {
        app(SetupCode::class)->current();

        $this->post(route('install.unlock'), ['code' => 'AAAA-AAAA-AAAA-AAAA']);

        $this->get(route('install.import'))->assertRedirect(route('install.welcome'));
    }
}
