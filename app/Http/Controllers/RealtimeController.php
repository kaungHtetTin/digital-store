<?php

namespace App\Http\Controllers;

class RealtimeController extends Controller
{
    public function __invoke()
    {
        return ['enabled' => config('broadcasting.default') === 'reverb', 'key' => config('broadcasting.connections.reverb.key'), 'host' => config('broadcasting.connections.reverb.options.host'), 'port' => config('broadcasting.connections.reverb.options.port'), 'tls' => config('broadcasting.connections.reverb.options.useTLS')];
    }
}
