<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Regression protection for the production package build failure
 *   Class "Laravel\Pail\PailServiceProvider" not found
 * raised by `php artisan package:discover` after `composer install --no-dev`
 * because a development bootstrap/cache/packages.php was tracked in Git.
 *
 * The end-to-end check (git archive → composer install --no-dev --no-scripts →
 * stale manifest → package:discover) lives in
 * tests/Release/package-discovery-regression.sh. It needs Composer downloads,
 * so it runs in the "Build Production Package" workflow and here only when
 * RUN_RELEASE_PACKAGE_TESTS=true.
 */
class ReleasePackageDiscoveryTest extends TestCase
{
    private function git(string ...$args): ?string
    {
        if (! file_exists(base_path('.git'))) {
            return null;
        }

        $process = new Process(['git', ...$args], base_path());
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
    }

    public function test_generated_laravel_manifests_are_not_tracked(): void
    {
        $tracked = $this->git('ls-files', 'bootstrap/cache');
        if ($tracked === null) {
            $this->markTestSkipped('Not a Git checkout.');
        }

        $this->assertSame(['bootstrap/cache/.gitignore'], array_values(array_filter(explode("\n", $tracked))));
    }

    public function test_generated_laravel_manifests_are_ignored(): void
    {
        $this->assertSame("*\n!.gitignore\n", file_get_contents(base_path('bootstrap/cache/.gitignore')));
        $this->assertStringContainsString("\n/bootstrap/cache/*.php\n", file_get_contents(base_path('.gitignore')));

        if ($this->git('rev-parse', '--git-dir') === null) {
            return;
        }
        foreach (['packages.php', 'services.php', 'events.php', 'config.php', 'routes-v7.php'] as $file) {
            $this->assertNotNull($this->git('check-ignore', '-q', '--no-index', "bootstrap/cache/{$file}"), "bootstrap/cache/{$file} is not ignored");
        }
        $this->assertNull($this->git('check-ignore', '-q', '--no-index', 'bootstrap/cache/.gitignore'), 'bootstrap/cache/.gitignore must stay tracked');
    }

    public function test_tracked_vendor_metadata_is_a_production_install(): void
    {
        $installed = json_decode(file_get_contents(base_path('vendor/composer/installed.json')), true);
        $lock = json_decode(file_get_contents(base_path('composer.lock')), true);

        if (($installed['dev'] ?? null) === true && is_dir(base_path('vendor/phpunit/phpunit'))) {
            // A local development install (composer install) is fine to test with;
            // the tracked copy is checked by the build workflow and the Git checks above.
            $this->assertNotEmpty($installed['packages']);

            return;
        }

        $this->assertFalse($installed['dev'], 'vendor/composer/installed.json must come from composer install --no-dev');
        $this->assertSame(
            array_column($lock['packages'], 'version', 'name'),
            array_column($installed['packages'], 'version', 'name'),
            'Tracked vendor/ does not match the production packages in composer.lock',
        );
    }

    public function test_release_script_clears_stale_manifests_before_discovery(): void
    {
        $script = file_get_contents(base_path('scripts/build-release.sh'));
        $helper = file_get_contents(base_path('scripts/lib/laravel-package-discovery.sh'));

        $install = strpos($script, '--no-dev');
        $discover = strpos($script, 'payyearth_discover_packages "${TMP_STAGING_DIR}"');
        $this->assertNotFalse($install);
        $this->assertNotFalse($discover, 'build-release.sh must use the shared discovery helper');
        $this->assertGreaterThan($install, $discover, 'Discovery must run after the --no-dev Composer install');
        $this->assertStringContainsString('source "${PROJECT_ROOT}/scripts/lib/laravel-package-discovery.sh"', $script);
        $this->assertStringNotContainsString("php artisan package:discover --ansi\n)", $script, 'Raw discovery without clearing manifests');

        $clear = strpos($helper, 'payyearth_clear_laravel_manifests "${app_dir}"');
        $run = strpos($helper, 'php artisan package:discover --ansi');
        $this->assertNotFalse($clear);
        $this->assertNotFalse($run);
        $this->assertLessThan($run, $clear, 'Stale manifests must be removed before package:discover runs');
        $this->assertStringContainsString("-name '*.php' -delete", $helper);
        $this->assertStringContainsString('packages-dev', $helper, 'Helper must reject dev-only providers');
    }

    public function test_workflow_no_longer_republishes_the_package_manifest_to_main(): void
    {
        $workflow = file_get_contents(base_path('.github/workflows/build-package.yml'));

        $this->assertStringNotContainsString('git add vendor public/build bootstrap/cache/packages.php', $workflow);
        $this->assertStringNotContainsString('"public/build/*" "bootstrap/cache/packages.php"', $workflow);
        $this->assertStringContainsString('tests/Release/package-discovery-regression.sh', $workflow);
    }

    public function test_end_to_end_release_discovery_survives_a_stale_dev_manifest(): void
    {
        if (! filter_var(env('RUN_RELEASE_PACKAGE_TESTS', false), FILTER_VALIDATE_BOOL)) {
            $this->markTestSkipped('Set RUN_RELEASE_PACKAGE_TESTS=true to run the end-to-end release discovery test (needs Composer downloads).');
        }

        $process = new Process(['bash', base_path('tests/Release/package-discovery-regression.sh'), 'HEAD'], base_path(), null, null, 600);
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('OK    release package discovery regression test passed', $process->getOutput());
    }
}
