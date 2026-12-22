#!/usr/bin/env bash
# ==============================================================================
# Regression test: release package discovery must survive a stale dev manifest
# ==============================================================================
# Reproduces the "Build Production Package" failure
#   Class "Laravel\Pail\PailServiceProvider" not found
# and proves the release build's discovery step fixes it.
#
#   1. Builds a clean staging tree from the tracked Git archive.
#   2. Installs Composer dependencies with --no-dev --no-scripts.
#   3. Plants a stale development manifest set (packages.php, services.php,
#      events.php, config.php, routes-v7.php) and confirms that WITHOUT the
#      fix `php artisan package:discover` fails on the missing dev provider.
#   4. Runs the release build's discovery step (scripts/lib/laravel-package-discovery.sh).
#   5. Confirms the production manifest has no Pail, Sail, PHPUnit, Mockery or
#      Collision providers and keeps the required production providers.
#
# Usage: tests/Release/package-discovery-regression.sh [commit]   (default: HEAD)
# Requires git, php and composer (network or a warm Composer cache).
# ==============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
COMMIT="${1:-HEAD}"
# shellcheck source=SCRIPTDIR/../../scripts/lib/laravel-package-discovery.sh
source "${ROOT}/scripts/lib/laravel-package-discovery.sh"

STAGING="$(mktemp -d "${TMPDIR:-/tmp}/payyearth-discovery-test.XXXXXX")"
trap 'rm -rf "${STAGING}"' EXIT

pass() { printf 'PASS  %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }

# ── 1. Clean staging tree from the tracked Git archive ────────────────────────
git -C "${ROOT}" archive "${COMMIT}" | tar -x -C "${STAGING}"
[[ -f "${STAGING}/artisan" ]] || fail "git archive of ${COMMIT} did not produce an application tree"

tracked_cache="$(find "${STAGING}/bootstrap/cache" -maxdepth 1 -type f -name '*.php' -printf '%f ' 2>/dev/null || true)"
[[ -z "${tracked_cache}" ]] || fail "generated manifests are tracked in Git: ${tracked_cache}"
[[ -f "${STAGING}/bootstrap/cache/.gitignore" ]] || fail "bootstrap/cache/.gitignore is missing from the archive"
pass "Git archive contains no generated bootstrap/cache/*.php manifests and keeps bootstrap/cache/.gitignore"

# ── 2. Production-only Composer install (same flags as the release build) ─────
(cd "${STAGING}" && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-scripts --quiet)
for dev in laravel/pail laravel/sail phpunit/phpunit mockery/mockery nunomaduro/collision; do
    [[ ! -d "${STAGING}/vendor/${dev}" ]] || fail "development package installed by --no-dev: ${dev}"
done
pass "composer install --no-dev --no-scripts installed no development packages"

# ── 3. Plant a stale development manifest and reproduce the failure ───────────
cat > "${STAGING}/bootstrap/cache/packages.php" <<'PHP'
<?php return array (
  'laravel/pail' => array ('providers' => array (0 => 'Laravel\\Pail\\PailServiceProvider')),
  'laravel/sail' => array ('providers' => array (0 => 'Laravel\\Sail\\SailServiceProvider')),
  'nunomaduro/collision' => array ('providers' => array (0 => 'NunoMaduro\\Collision\\Adapters\\Laravel\\CollisionServiceProvider')),
  'nesbot/carbon' => array ('providers' => array (0 => 'Carbon\\Laravel\\ServiceProvider')),
);
PHP
cat > "${STAGING}/bootstrap/cache/services.php" <<'PHP'
<?php return array ('providers' => array (0 => 'Laravel\\Pail\\PailServiceProvider'), 'eager' => array (0 => 'Laravel\\Pail\\PailServiceProvider'), 'deferred' => array (), 'when' => array ());
PHP
for stale in events.php config.php routes-v7.php; do
    printf '<?php return [];\n' > "${STAGING}/bootstrap/cache/${stale}"
done

if output="$(cd "${STAGING}" && php artisan package:discover --ansi 2>&1)"; then
    fail "stale dev manifest did not reproduce the failure (test would not catch a regression)"
fi
grep -q 'PailServiceProvider' <<< "${output}" || fail "unexpected failure without the fix: ${output}"
pass "without the fix, package:discover fails: Class \"Laravel\\Pail\\PailServiceProvider\" not found"

# ── 4. Release build discovery step ───────────────────────────────────────────
payyearth_discover_packages "${STAGING}" >/dev/null || fail "release discovery step failed on a stale manifest"
pass "release discovery step removed stale manifests and ran package:discover"

remaining="$(find "${STAGING}/bootstrap/cache" -maxdepth 1 -type f -printf '%f\n' | sort | tr '\n' ' ')"
[[ "${remaining}" == ".gitignore packages.php " ]] || fail "unexpected files left in bootstrap/cache: ${remaining}"
pass "bootstrap/cache contains only .gitignore and the fresh packages.php"

# ── 5. Manifest contents ──────────────────────────────────────────────────────
# shellcheck disable=SC2016  # single quotes on purpose: PHP code, $vars are PHP's
(cd "${STAGING}" && php -r '
    require "vendor/autoload.php";
    $m = require "bootstrap/cache/packages.php";
    $providers = array_merge(...array_values(array_map(fn ($p) => $p["providers"] ?? [], $m)));
    $forbidden = [
        "laravel/pail" => "Laravel\\Pail\\",
        "laravel/sail" => "Laravel\\Sail\\",
        "phpunit/phpunit" => "PHPUnit\\",
        "mockery/mockery" => "Mockery\\",
        "nunomaduro/collision" => "NunoMaduro\\Collision\\",
    ];
    foreach ($forbidden as $package => $namespace) {
        if (isset($m[$package])) { fwrite(STDERR, "dev package in manifest: $package\n"); exit(1); }
        foreach ($providers as $provider) {
            if (str_starts_with($provider, $namespace)) { fwrite(STDERR, "dev provider in manifest: $provider\n"); exit(1); }
        }
    }
    foreach (["Laravel\\Tinker\\TinkerServiceProvider", "Carbon\\Laravel\\ServiceProvider", "Termwind\\Laravel\\TermwindServiceProvider"] as $required) {
        if (! in_array($required, $providers, true)) { fwrite(STDERR, "required production provider missing: $required\n"); exit(1); }
        if (! class_exists($required)) { fwrite(STDERR, "required provider class not autoloadable: $required\n"); exit(1); }
    }
') || fail "production manifest check failed"
pass "manifest has no Pail, Sail, PHPUnit, Mockery or Collision providers; Tinker, Carbon and Termwind providers present"

(cd "${STAGING}" && php artisan --version >/dev/null) || fail "artisan does not boot with the production manifest"
pass "artisan boots with the production-only vendor/ and manifest"

echo "OK    release package discovery regression test passed"
