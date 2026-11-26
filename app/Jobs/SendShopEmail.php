<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendShopEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $eventKey)
    {
        $this->onConnection('database');
    }

    public function handle(): void
    {
        $n = DB::table('shop_notifications')->where('event_key', $this->eventKey)->first();
        if (! $n || $n->emailed_at || $n->read_at) {
            return;
        }
        $user = User::find($n->user_id);
        if (! $user || ! $user->email_verified_at || $user->status !== 'active' || ! $user->allowsNotificationEmail($n->link)) {
            return;
        }
        if (str_starts_with($this->eventKey, 'chat:')) {
            $message = DB::table('messages')->find((int) substr($this->eventKey, 5));
            if (! $message || $message->private || ! DB::table('conversations')->where('id', $message->conversation_id)->where('user_id', $user->id)->exists()) {
                return;
            }
            $lock = Cache::lock('email:chat:'.$user->id.':'.$message->conversation_id, 120);
            if (! $lock->get()) {
                self::dispatch($this->eventKey)->delay(now()->addSeconds(15));

                return;
            }
            try {
                $this->supportReply($user, $message->conversation_id);
            } finally {
                $lock->release();
            }

            return;
        }
        $storeName = Settings::storeName();
        Mail::raw($n->title."\n\n".$n->body."\n\n".url($n->link)."\n\n".$storeName.' support', fn ($m) => $m->to($user->email)->subject($n->title.' · '.$storeName));
        DB::table('shop_notifications')->where('id', $n->id)->update(['emailed_at' => now()]);
    }

    private function supportReply(User $user, int $conversation): void
    {
        $read = DB::table('conversation_reads')->where('conversation_id', $conversation)->where('user_id', $user->id)->value('last_message_id') ?? 0;
        $pending = DB::table('shop_notifications as notices')->join('messages', 'notices.event_key', '=', DB::raw("'chat:' || messages.id"))
            ->where('notices.user_id', $user->id)->whereNull('notices.emailed_at')->whereNull('notices.read_at')
            ->where('messages.conversation_id', $conversation)->where('messages.private', false)->whereNull('messages.redacted_at')
            ->where('messages.sender_id', '!=', $user->id)->where('messages.id', '>', $read);
        $latest = (clone $pending)->orderByDesc('messages.id')->first(['notices.*', 'messages.id as chat_id']);
        if (! $latest) {
            return;
        }
        $due = CarbonImmutable::parse($latest->created_at)->addMinutes(Settings::supportReplyEmailDelay());
        if ($due->isFuture()) {
            self::dispatch($latest->event_key)->delay($due);

            return;
        }
        $storeName = Settings::storeName();
        Mail::raw($latest->title."\n\n".$latest->body."\n\nConversation #".$conversation."\n\n".url($latest->link)."\n\n".$storeName.' support', fn ($m) => $m->to($user->email)->subject($latest->title.' · '.$storeName));
        DB::table('shop_notifications')->whereIn('id', (clone $pending)->select('notices.id')->where('messages.id', '<=', $latest->chat_id))->update(['emailed_at' => now()]);
    }
}
