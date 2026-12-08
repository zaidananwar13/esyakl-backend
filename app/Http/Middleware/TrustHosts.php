<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustHosts as Middleware;

class TrustHosts extends Middleware
{
    public function hosts()
    {
        return config('app-settings.trusted_hosts', ['^api\.arabic-go\.com$']);
    }
}
