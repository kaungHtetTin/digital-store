<?php

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});
Broadcast::channel('support', fn ($user) => in_array($user->role, ['admin', 'super_admin', 'support']) && $user->status === 'active' && (! app()->environment('production') || $user->two_factor_confirmed_at));
Broadcast::channel('chat.{id}', function ($user, $id) {
    $c = DB::table('conversations')->find($id);

    return $c && ($c->user_id === $user->id || (in_array($user->role, ['admin', 'super_admin', 'support']) && $user->status === 'active' && (! app()->environment('production') || $user->two_factor_confirmed_at)));
});
