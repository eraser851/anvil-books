<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AppBootsTest extends TestCase
{
    public function test_the_application_boots(): void
    {
        $this->assertTrue($this->app->isBooted());
        $this->assertSame('testing', $this->app->environment());
    }

    public function test_the_database_connection_matches_the_engine_chosen_for_the_tests(): void
    {
        $this->assertSame($_ENV['ANVIL_TEST_DB_ENGINE'], config('database.default'));
        $this->assertSame(1, (int) DB::selectOne('select 1 as one')->one);
    }
}
