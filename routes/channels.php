<?php

use App\Models\Call;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
| Who may listen to which live channel. Checked by /api/broadcasting/auth.
*/

// Your own updates: new messages in your inbox, unread badge.
Broadcast::channel('user.{id}', fn (User $user, string $id) => $user->id === $id);

// One chat: only the buyer and seller in it.
Broadcast::channel('conversation.{id}', function (User $user, int $id) {
    $conversation = Conversation::find($id);

    return $conversation !== null && $conversation->isParticipant($user);
});

// One voice call: only the caller and the person called (the voice line is set up here).
Broadcast::channel('call.{id}', function (User $user, int $id) {
    $call = Call::find($id);

    return $call !== null && $call->isParticipant($user);
});

// One video meeting (presence: everyone sees who's in). Only people who joined, while it's running.
// The browsers set up the video between each pair here.
Broadcast::channel('meeting.{code}', function (User $user, string $code) {
    $meeting = Meeting::where('code', strtoupper($code))->first();
    if (! $meeting || ! $meeting->isLive() || ! $meeting->present()->where('user_id', $user->id)->exists()) {
        return false;
    }

    return ['id' => $user->id, 'name' => $user->name, 'avatarUrl' => $user->avatar_url];
});
