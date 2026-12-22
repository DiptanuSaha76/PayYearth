#!/usr/bin/env bash
# ==============================================================================
# PayYearth — Laravel package discovery for production (--no-dev) trees
# ==============================================================================
# Sourced by scripts/build-release.sh and tests/Release/package-discovery-regression.sh.
#
# Laravel loads bootstrap/cache/packages.php (and services.php) while booting,
# BEFORE `php artisan package:discover` can rebuild them. If a manifest written
# by a development install is present, it lists dev-only providers such as
# Laravel\Pail\PailServiceProvider; after `composer install --no-dev` those
# classes do not exist and every artisan command fails with
#   Class "Laravel\Pail\PailServiceProvider" not found
#
# payyearth_discover_packages <app-dir>
#   1. Deletes every generated PHP manifest in <app-dir>/bootstrap/cache
#      (packages.php, services.php, events.php, config.php, routes-v7.php, …),
#      preserving bootstrap/cache/.gitignore.
#   2. Runs `php artisan package:discover` against the installed vendor/.
#   3. Fails if packages.php was not produced, or if it registers a provider
#      from any package listed under "packages-dev" in composer.lock.
#   4. Leaves only the fresh packages.php (no services/config/route caches).
# ==============================================================================

payyearth_clear_laravel_manifests() {
    local app_dir="$1"
    local cache_dir="${app_dir}/bootstrap/cache"

    [[ -d "${cache_dir}" ]] || return 0
    find "${cache_dir}" -maxdepth 1 -type f -name '*.php' -delete
}

payyearth_discover_packages() {
    local app_dir="$1"

    if [[ -z "${app_dir}" || ! -f "${app_dir}/artisan" ]]; then
        echo "[ERROR] payyearth_discover_packages: '${app_dir}' is not a Laravel application directory." >&2
        return 1
    fi
    if [[ ! -f "${app_dir}/vendor/autoload.php" ]]; then
        echo "[ERROR] payyearth_discover_packages: vendor/ is not installed in '${app_dir}'." >&2
        return 1
    fi

    mkdir -p "${app_dir}/bootstrap/cache"
    payyearth_clear_laravel_manifests "${app_dir}"

    (cd "${app_dir}" && php artisan package:discover --ansi) || return 1

    if [[ ! -f "${app_dir}/bootstrap/cache/packages.php" ]]; then
        echo "[ERROR] Laravel package discovery did not create bootstrap/cache/packages.php." >&2
        return 1
    fi

    # Reject any provider that belongs to a development-only package.
    # shellcheck disable=SC2016  # single quotes on purpose: PHP code, $vars are PHP's
    (cd "${app_dir}" && php -r '
        $manifest = require "bootstrap/cache/packages.php";
        $lock = json_decode((string) file_get_contents("composer.lock"), true);
        if (! is_array($manifest) || ! is_array($lock)) {
            fwrite(STDERR, "[ERROR] Unable to read packages.php or composer.lock.\n");
            exit(1);
        }
        $dev = array_column($lock["packages-dev"] ?? [], "name");
        $leaked = array_values(array_intersect(array_keys($manifest), $dev));
        if ($leaked !== []) {
            fwrite(STDERR, "[ERROR] Development-only packages in production manifest: ".implode(", ", $leaked)."\n");
            exit(1);
        }
    ') || return 1

    # Only the package manifest belongs in a release; the rest are rebuilt per server.
    find "${app_dir}/bootstrap/cache" -maxdepth 1 -type f -name '*.php' ! -name 'packages.php' -delete
    return 0
}
