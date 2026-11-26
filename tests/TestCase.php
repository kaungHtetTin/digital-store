<?php

namespace Tests;

use App\Services\SessionIdentity;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function be(Authenticatable $user, mixed $guard = null): static
    {
        parent::be($user, $guard);
        $current = $user instanceof Model ? ($user->fresh() ?? $user) : $user;
        $this->withSession([]);
        SessionIdentity::bind($this->app['session.store'], $current);

        return $this;
    }
}
