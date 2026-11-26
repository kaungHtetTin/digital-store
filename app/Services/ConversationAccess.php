<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class ConversationAccess
{
    public static function staff(User $user): bool
    {
        return in_array('chat.manage', Permissions::abilities($user), true);
    }

    public static function unread(User $user): int
    {
        $query = DB::table('messages as message')->join('conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->leftJoin('conversation_reads as receipt', function ($join) use ($user): void {
                $join->on('receipt.conversation_id', '=', 'conversation.id')->where('receipt.user_id', $user->id);
            })
            ->where('message.sender_id', '!=', $user->id)->whereRaw('message.id>COALESCE(receipt.last_message_id,0)');
        if (! self::staff($user)) {
            $query->where('conversation.user_id', $user->id)->where('message.private', false);
        }

        return $query->count();
    }
}
