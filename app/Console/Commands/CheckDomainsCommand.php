<?php

namespace App\Console\Commands;

use App\Support\Domains;
use App\Support\TrustedProxyConfiguration;
use Illuminate\Console\Command;

class CheckDomainsCommand extends Command
{
    protected $signature = 'payyearth:domains';

    protected $description = 'Validate the portal hostnames and show what each one serves';

    public function handle(): int
    {
        // An invalid configuration never gets this far: Domains::assertValid()
        // stops the application at start-up with the reason.
        if (! Domains::enabled()) {
            $this->info('Single-host mode: every page is served on '.config('app.url'));
        } else {
            $this->table(['Portal', 'Origin', 'Session cookie'], array_map(fn (string $portal) => [
                $portal,
                Domains::origin($portal),
                in_array($portal, [Domains::WWW, Domains::API], true) ? '-' : Domains::sessionCookie($portal, config('session.cookie')),
            ], array_keys(config('domains.hosts'))));
        }

        // Throws on a wildcard or malformed value, which would fail every request.
        $proxies = TrustedProxyConfiguration::addresses(config('proxy.trusted_proxies'));
        $this->line('Trusted proxies: '.($proxies === [] ? 'none' : implode(', ', $proxies)));

        if (! Domains::routesMatchConfiguration()) {
            $this->error('The route cache was built for another host configuration. Run: php artisan route:cache');

            return self::FAILURE;
        }
        $this->info('Configuration and routes agree.');

        return self::SUCCESS;
    }
}
