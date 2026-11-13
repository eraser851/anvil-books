<?php

namespace Tests\Feature\Hosting;

use Anvil\Platform\Http\Middleware\LimitRequestSize;
use Tests\TestCase;

/**
 * What can be said about the container's templates without building an image
 * (the Docker job of the desktop trial does that, on GitHub): the server's
 * settings hold the host-name rule and the size rule, with the app's own list
 * of addresses, and the Compose file and the entry point hand the settings on.
 */
class DockerTemplatesTest extends TestCase
{
    private function template(string $name): string
    {
        $text = file_get_contents(base_path('build/docker/'.$name));

        $this->assertIsString($text, $name.' cannot be read');

        return str_replace("\r\n", "\n", $text);
    }

    /** The template without its comment lines. */
    private function settings(string $name): string
    {
        return implode("\n", array_filter(
            explode("\n", $this->template($name)),
            static fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
        ));
    }

    public function test_the_server_answers_only_for_its_own_names_and_the_ones_in_anvil_host(): void
    {
        $caddyfile = $this->settings('Caddyfile.template');

        $this->assertMatchesRegularExpression('~^\t@other_name not host 127\.0\.0\.1 localhost \{\$ANVIL_HOST\}$~m', $caddyfile);
        $this->assertMatchesRegularExpression('~^\thandle @other_name \{\n\t\trespond "[^"\n]+" 421\n\t\}$~m', $caddyfile);

        // The app itself is only inside the other branch, so a refused name never reaches PHP.
        $this->assertSame(1, substr_count($caddyfile, 'php_server'));
        $this->assertMatchesRegularExpression('~^\thandle \{\n(?:\t\t.*\n|\n)+\t\tphp_server\n\t\}$~m', $caddyfile);
    }

    public function test_the_server_takes_ten_megabytes_except_at_the_apps_own_upload_addresses(): void
    {
        $caddyfile = $this->settings('Caddyfile.template');
        $paths = implode(' ', array_map(static fn (string $path): string => '/'.$path, LimitRequestSize::LARGE_UPLOADS));

        $this->assertStringContainsString("\t\t@large_upload path ".$paths."\n\t\trequest_body @large_upload {\n\t\t\tmax_size 1030MB\n\t\t}", $caddyfile);
        $this->assertStringContainsString("\t\t@ordinary not path ".$paths."\n\t\trequest_body @ordinary {\n\t\t\tmax_size 10MB\n\t\t}", $caddyfile);
        $this->assertSame(10 * 1048576, LimitRequestSize::BYTES);

        // PHP's own limits stay raised, for those three addresses.
        $this->assertStringContainsString('php_ini post_max_size 1030M', $caddyfile);
    }

    public function test_the_compose_file_hands_both_settings_to_the_container_and_keeps_the_port_on_this_computer(): void
    {
        $compose = $this->settings('compose.yml.template');

        $this->assertStringContainsString('ANVIL_HOST: "${ANVIL_HOST:-}"', $compose);
        $this->assertStringContainsString('ANVIL_TRUSTED_PROXIES: "${ANVIL_TRUSTED_PROXIES:-}"', $compose);
        $this->assertStringContainsString('- "127.0.0.1:${ANVIL_HOST_PORT:-{{PORT}}}:{{CONTAINER_PORT}}"', $compose);
    }

    public function test_the_entry_point_lets_only_names_and_addresses_through_to_the_servers_settings(): void
    {
        $entrypoint = $this->settings('entrypoint.sh.template');

        // Checked first, exported after: the server's settings file takes ANVIL_HOST as it is.
        $check = strpos($entrypoint, '*[!A-Za-z0-9.\\ -]*) fail "ANVIL_HOST');
        $export = strpos($entrypoint, 'export ANVIL_HOST="$hosts"');
        $server = strpos($entrypoint, 'exec frankenphp') ?: strpos($entrypoint, 'frankenphp run');

        $this->assertNotFalse($check);
        $this->assertNotFalse($export);
        $this->assertNotFalse($server, 'the line that starts the server was not found');
        $this->assertLessThan($export, $check);
        $this->assertLessThan($server, $export);
        $this->assertStringContainsString('*[!0-9A-Fa-f.:/,\\ ]*) fail "ANVIL_TRUSTED_PROXIES', $entrypoint);
    }

    public function test_the_compose_trial_sends_a_wrong_name_and_an_oversized_sign_in(): void
    {
        $trial = (string) file_get_contents(base_path('build/docker/compose-trial.sh'));

        $this->assertStringContainsString('wrong_name_refused', $trial);
        $this->assertStringContainsString('oversized_sign_in_refused', $trial);
        $this->assertStringContainsString('[ "$status" = 413 ]', $trial);
        $this->assertStringContainsString('= 421 ]', $trial);
    }
}
