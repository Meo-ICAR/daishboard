<?php

namespace App\Listeners;

use App\Jobs\WarmWidgetCache;
use Illuminate\Auth\Events\Login;

class WarmWidgetCacheOnLogin
{
    /**
     * Dopo la risposta di login esegue le query dei widget e ne riscalda la cache.
     */
    public function handle(Login $event): void
    {
        if (config('data_navigator.widget_cache_ttl', 0) <= 0) {
            return;
        }

        WarmWidgetCache::dispatchAfterResponse($event->user->getAuthIdentifier());
    }
}
