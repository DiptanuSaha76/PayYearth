<?php

namespace Tests\Concerns;

use Illuminate\Support\Env;

/**
 * Boots the application with every portal on its own hostname. Environment
 * variables are used, not config(), so the real config and route files run.
 */
trait SeparatesPortalHosts
{
    /** @return array<string, string> */
    protected function portalEnvironment(): array
    {
        return [
            'APP_URL' => 'https://pay.test',
            'PAYYEARTH_MAIN_DOMAIN' => 'pay.test',
            'PAYYEARTH_WWW_DOMAIN' => 'www.pay.test',
            'PAYYEARTH_API_DOMAIN' => 'api.pay.test',
            'PAYYEARTH_MERCHANT_DOMAIN' => 'merchant.pay.test',
            'PAYYEARTH_OPS_DOMAIN' => 'ops.pay.test',
            'PAYYEARTH_CHECKOUT_DOMAIN' => 'checkout.pay.test',
            'PAYYEARTH_DOCS_DOMAIN' => 'docs.pay.test',
        ];
    }

    public function createApplication()
    {
        $restore = [];
        foreach ($this->portalEnvironment() as $key => $value) {
            $restore[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        // Dotenv overwrites every key it has loaded before in this process, such as
        // the empty PAYYEARTH_*_DOMAIN lines of .env.example. A new repository
        // sees the values above as real environment variables and keeps them.
        Env::enablePutenv();

        try {
            return parent::createApplication();
        } finally {
            // Other test classes must keep running in single-host mode.
            foreach ($restore as $key => [$env, $server]) {
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
            }
        }
    }
}
