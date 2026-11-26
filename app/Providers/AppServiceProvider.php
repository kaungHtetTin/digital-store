<?php

namespace App\Providers;

use App\Services\Settings;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mime\Address;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            $from = $event->message->getFrom();
            if (count($from) === 1 && $from[0]->getAddress() === config('mail.from.address') && $from[0]->getName() === config('mail.from.name')) {
                $event->message->from(new Address($from[0]->getAddress(), Settings::shellBranding()['name']));
            }
        });
        if ($this->app->environment('testing')) {
            Vite::useHotFile(storage_path('framework/testing/vite-disabled.hot'));
        }
    }
}
