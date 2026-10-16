<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The design page is registered only when config('anvil.design_page') is
 * true. Routes are registered while the application starts, so this test
 * starts the application with the setting off.
 */
class DesignPageDisabledTest extends TestCase
{
    public function createApplication()
    {
        $_SERVER['ANVIL_DESIGN_PAGE'] = $_ENV['ANVIL_DESIGN_PAGE'] = 'false';

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        unset($_SERVER['ANVIL_DESIGN_PAGE'], $_ENV['ANVIL_DESIGN_PAGE']);
    }

    public function test_the_design_page_is_not_registered(): void
    {
        $this->assertFalse(config('anvil.design_page'));
        $this->assertFalse($this->app['router']->has('design'));

        $this->get('/design')->assertNotFound();
    }

    public function test_the_rest_of_the_application_still_works_and_the_sidebar_has_no_link_to_it(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('/design', $html);
        $this->assertStringNotContainsString('Design system', $html);

        $this->get('/settings/appearance')->assertOk();
    }
}
