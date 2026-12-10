<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Enums\MessageType;
use App\Events\ConversationRead;
use App\Events\MessageDeleted;
use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\Listing;
use App\Models\Message;
use App\Models\Post;
use App\Models\User;
use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Builder;
use App\Support\Emails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Chats. Three kinds:
 *   sale     one conversation per buyer per ad (or feed post)
 *   project  one per booking, between the customer and the artisan (see BookingChat)
 *   (a chat with neither is a plain conversation)
 */
class ChatController extends Controller
{
    private const PAGE = 50;

    /** GET /api/conversations?filter=all|buying|selling|projects|unread */
    public function index(Request $request): AnonymousResourceCollection
    {
        $me = $request->user();
        $this->seen($me);

        $conversations = $this->baseQuery($me)
            ->when($request->query('filter') === 'buying', fn ($q) => $q->where('buyer_id', $me->id))
            ->when($request->query('filter') === 'selling', fn ($q) => $q->where('seller_id', $me->id))
            ->when($request->query('filter') === 'projects', fn ($q) => $q->whereNotNull('booking_id'))
            ->when($request->query('filter') === 'unread', fn ($q) => $this->whereUnread($q, $me))
            ->paginate(30)
            ->withQueryString();

        return ConversationResource::collection($conversations)->additional([
            'unreadTotal' => $this->unreadTotal($me),
        ]);
    }

    /** GET /api/conversations/unread-count: for the badge in the header. */
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['count' => $this->unreadTotal($request->user())]);
    }

    /**
     * POST /api/conversations  { listing_id, body }: message a seller about an ad.
     *                          { post_id, body }:    message whoever posted in the feed.
     */
    public function start(Request $request): JsonResponse
    {
        $me = $request->user();
        $data = $request->validate([
            'listing_id' => ['nullable', 'string', 'required_without_all:post_id,site'],
            'post_id' => ['nullable', 'string', 'required_without_all:listing_id,site'],
            'site' => ['nullable', 'string', 'max:30', 'required_without_all:listing_id,post_id'],
            'body' => ['required', 'string', 'min:1', 'max:2000'],
        ], ['body.required' => 'Write a message first.']);

        if (empty($data['listing_id']) && empty($data['post_id'])) {
            return $this->startAboutSite($me, (string) $data['site'], trim($data['body']));
        }

        if (empty($data['listing_id'])) {
            return $this->startAboutPost($me, (string) $data['post_id'], trim($data['body']));
        }

        $listing = Listing::find($data['listing_id']);
        if (! $listing || $listing->status !== ListingStatus::Active) {
            abort(404, 'This ad is no longer available.');
        }
        if ($listing->user_id === $me->id) {
            abort(422, "This is your own ad, so you can't message yourself about it.");
        }

        $seller = User::findOrFail($listing->user_id);
        $this->ensureCanMessage($me, $seller);

        $conversation = DB::transaction(function () use ($me, $listing, $data) {
            $conversation = Conversation::firstOrCreate(
                ['listing_id' => $listing->id, 'buyer_id' => $me->id],
                ['seller_id' => $listing->user_id],
            );

            $message = $conversation->messages()->create([
                'sender_id' => $me->id,
                'type' => MessageType::Text,
                'body' => trim($data['body']),
            ]);

            $conversation->refresh()->markReadBy($me);

            return [$conversation, $message];
        });
        [$conversation, $message] = $conversation;

        $this->seen($me);
        $this->announce(new MessageSent($message, $conversation->buyer_id, $conversation->seller_id));
        Emails::newMessage($message, $conversation);

        // A closer (AI) look at money talk and photos, in the background.
        if (\App\Jobs\ScanMessageForScams::worthChecking($message)) {
            \App\Jobs\ScanMessageForScams::dispatch($message)->afterCommit();
        }

        return (new ConversationResource($this->load($conversation, $me)))->response()->setStatusCode(201);
    }

    /** A reply to a feed post: a private chat with whoever posted it. */
    private function startAboutPost(User $me, string $postId, string $body): JsonResponse
    {
        $post = \App\Support\AppSettings::feedOn() ? Post::query()->visible()->find($postId) : null;
        if (! $post) {
            abort(404, 'This post is no longer available.');
        }
        if ($post->user_id === $me->id) {
            abort(422, "This is your own post, so you can't message yourself about it.");
        }

        $author = User::findOrFail($post->user_id);
        $this->ensureCanMessage($me, $author);

        [$conversation, $message] = DB::transaction(function () use ($me, $post, $body) {
            $conversation = Conversation::firstOrCreate(
                ['post_id' => $post->id, 'buyer_id' => $me->id],
                ['seller_id' => $post->user_id, 'listing_id' => null],
            );

            $message = $conversation->messages()->create([
                'sender_id' => $me->id,
                'type' => MessageType::Text,
                'body' => $body,
            ]);

            $conversation->refresh()->markReadBy($me);

            return [$conversation, $message];
        });

        $this->seen($me);
        $this->announce(new MessageSent($message, $conversation->buyer_id, $conversation->seller_id));
        Emails::newMessage($message, $conversation);

        if (\App\Jobs\ScanMessageForScams::worthChecking($message)) {
            \App\Jobs\ScanMessageForScams::dispatch($message)->afterCommit();
        }

        return (new ConversationResource($this->load($conversation, $me)))->response()->setStatusCode(201);
    }

    /** A visitor writing to the owner of a business website: a private chat about that website. */
    private function startAboutSite(User $me, string $name, string $body): JsonResponse
    {
        $site = \App\Models\Site::query()->where('name', $name)->whereNotNull('published')->whereNull('suspended_at')->first();
        if (! $site) {
            abort(404, 'This website is not available.');
        }
        if ($site->user_id === $me->id) {
            abort(422, "This is your own website, so you can't message yourself about it.");
        }

        $owner = User::findOrFail($site->user_id);
        $this->ensureCanMessage($me, $owner);

        [$conversation, $message] = DB::transaction(function () use ($me, $site, $body) {
            $conversation = Conversation::firstOrCreate(
                ['site_id' => $site->id, 'buyer_id' => $me->id],
                ['seller_id' => $site->user_id, 'listing_id' => null],
            );

            $message = $conversation->messages()->create([
                'sender_id' => $me->id,
                'type' => MessageType::Text,
                'body' => $body,
            ]);

            $conversation->refresh()->markReadBy($me);

            return [$conversation, $message];
        });

        $this->seen($me);
        $this->announce(new MessageSent($message, $conversation->buyer_id, $conversation->seller_id));
        Emails::newMessage($message, $conversation);

        if (\App\Jobs\ScanMessageForScams::worthChecking($message)) {
            \App\Jobs\ScanMessageForScams::dispatch($message)->afterCommit();
        }

        return (new ConversationResource($this->load($conversation, $me)))->response()->setStatusCode(201);
    }

    /**
     * GET /api/conversations/{id}?before={messageId}|after={messageId}
     * Latest 50 messages by default; "before" loads older ones, "after" gets new ones (for refreshing).
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $me = $request->user();
        $conversation = $this->findFor($me, $id);

        $query = $conversation->messages()->getQuery()->reorder()->with('replyTo');
        $before = $request->integer('before');
        $after = $request->integer('after');

        if ($after) {
            $messages = $query->where('id', '>', $after)->orderBy('id')->limit(100)->get();
            $hasMore = false;
        } else {
            $messages = $query
                ->when($before, fn ($q) => $q->where('id', '<', $before))
                ->orderByDesc('id')
                ->limit(self::PAGE + 1)
                ->get();
            $hasMore = $messages->count() > self::PAGE;
            $messages = $messages->take(self::PAGE)->reverse()->values();
        }

        if ($conversation->markReadBy($me)) {
            $this->announce(new ConversationRead($conversation->id, $me->id, $conversation->lastReadIdOf($me->id)));
        }
        $this->seen($me);

        return response()->json([
            'conversation' => new ConversationResource($this->load($conversation, $me)),
            'messages' => MessageResource::collection($messages),
            'hasMore' => $hasMore,
        ]);
    }

    /** POST /api/conversations/{id}/messages  { body } or multipart { image, body? } */
    public function send(Request $request, int $id): JsonResponse
    {
        $me = $request->user();
        $conversation = $this->findFor($me, $id);

        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:2000', 'required_without:image'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'reply_to' => ['nullable', 'integer'],
        ], [
            'body.required_without' => 'Write a message first.',
            'image.max' => 'Photos must be 10MB or smaller.',
        ]);

        $other = User::findOrFail($conversation->otherParticipantId($me));
        $this->ensureCanMessage($me, $other);

        // Replying: the quoted message must be in this same chat (and not a call note).
        $replyToId = null;
        if (! empty($data['reply_to'])) {
            $replyToId = Message::query()
                ->where('conversation_id', $conversation->id)
                ->whereKey($data['reply_to'])
                ->where('type', '!=', MessageType::System)
                ->value('id');
            if (! $replyToId) {
                abort(422, "The message you're replying to isn't in this chat.");
            }
        }

        $message = DB::transaction(function () use ($request, $conversation, $me, $data, $replyToId) {
            if ($request->hasFile('image')) {
                $photo = ImageStore::store($request->file('image'), "chat/{$conversation->id}");
                $message = $conversation->messages()->create([
                    'sender_id' => $me->id,
                    'reply_to_id' => $replyToId,
                    'type' => MessageType::Image,
                    'body' => isset($data['body']) ? trim($data['body']) : null,
                    'meta' => $photo,
                ]);
            } else {
                $message = $conversation->messages()->create([
                    'sender_id' => $me->id,
                    'reply_to_id' => $replyToId,
                    'type' => MessageType::Text,
                    'body' => trim($data['body']),
                ]);
            }

            $conversation->refresh()->markReadBy($me);

            return $message;
        });

        $this->seen($me);
        $this->announce(new MessageSent($message, $conversation->buyer_id, $conversation->seller_id));
        Emails::newMessage($message, $conversation);

        // Project chat: the artisan replying to a new request answers it (they're talking it through).
        \App\Services\Bookings\BookingChat::artisanSpoke($conversation, $me);

        // A closer (AI) look at money talk and photos, in the background.
        if (\App\Jobs\ScanMessageForScams::worthChecking($message)) {
            \App\Jobs\ScanMessageForScams::dispatch($message)->afterCommit();
        }

        return (new MessageResource($message->load('replyTo')))->response()->setStatusCode(201);
    }

    /**
     * DELETE /api/conversations/{id}/messages/{messageId}: "delete for everyone".
     * Only your own text or photo, within the time limit. Both people then see
     * "This message was deleted"; the original stays in the database for reports and disputes.
     */
    public function destroy(Request $request, int $id, int $messageId): JsonResponse
    {
        $me = $request->user();
        $conversation = $this->findFor($me, $id);

        $message = Message::query()->where('conversation_id', $conversation->id)->whereKey($messageId)->first();
        if (! $message) {
            abort(404, 'Message not found.');
        }
        if ($message->sender_id !== $me->id) {
            abort(403, 'You can only delete your own messages.');
        }
        if ($message->isUnsent()) {
            return response()->json(['data' => new MessageResource($message->load('replyTo'))]);
        }
        if (! $message->canBeUnsentBy($me)) {
            abort(422, 'Messages can only be deleted within '.config('rezlify.chat.unsend_minutes', 60).' minutes of sending.');
        }

        $message->forceFill(['unsent_at' => now()])->save();

        $this->announce(new MessageDeleted($message, $conversation->buyer_id, $conversation->seller_id));

        return response()->json(['data' => new MessageResource($message->load('replyTo'))]);
    }

    /** POST /api/conversations/{id}/read */
    public function read(Request $request, int $id): JsonResponse
    {
        $me = $request->user();
        $conversation = $this->findFor($me, $id);

        if ($conversation->markReadBy($me)) {
            $this->announce(new ConversationRead($conversation->id, $me->id, $conversation->lastReadIdOf($me->id)));
        }

        return response()->json(['ok' => true, 'lastReadId' => $conversation->lastReadIdOf($me->id)]);
    }

    /** POST /api/users/{id}/block */
    public function block(Request $request, string $userId): JsonResponse
    {
        $me = $request->user();
        if ($userId === $me->id) {
            abort(422, "You can't block yourself.");
        }
        User::findOrFail($userId);

        $me->blockedUsers()->syncWithoutDetaching([$userId => ['created_at' => now()]]);

        return response()->json(['message' => "Blocked. They can't message you any more."]);
    }

    /** DELETE /api/users/{id}/block */
    public function unblock(Request $request, string $userId): JsonResponse
    {
        $request->user()->blockedUsers()->detach($userId);

        return response()->json(['message' => 'Unblocked.']);
    }

    /* -------------------------------- helpers -------------------------------- */

    private function baseQuery(User $me): Builder
    {
        return Conversation::query()
            ->select('conversations.*')
            ->for($me)
            ->addSelect(['i_blocked_them' => DB::table('blocks')
                ->selectRaw('1')
                ->where('blocks.user_id', $me->id)
                ->whereRaw('blocks.blocked_user_id = CASE WHEN conversations.buyer_id = ? THEN conversations.seller_id ELSE conversations.buyer_id END', [$me->id])
                ->limit(1)])
            ->with(['listing.coverPhoto', 'listing.user.defaultPayoutAccount', 'post.photos', 'post.shop', 'site', 'booking.shop', 'buyer', 'seller', 'latestMessage']);
    }

    private function load(Conversation $conversation, User $me): Conversation
    {
        return $this->baseQuery($me)->whereKey($conversation->id)->firstOrFail();
    }

    private function findFor(User $me, int $id): Conversation
    {
        $conversation = Conversation::find($id);

        // Not yours? Same answer as "doesn't exist".
        if (! $conversation || ! $conversation->isParticipant($me)) {
            abort(404, 'Conversation not found.');
        }

        return $conversation;
    }

    private function whereUnread(Builder $query, User $me): Builder
    {
        return $query->where(fn (Builder $w) => $w
            ->where(fn (Builder $b) => $b->where('buyer_id', $me->id)
                ->where(fn ($r) => $r->whereNull('buyer_last_read_id')->orWhereColumn('buyer_last_read_id', '<', 'last_message_id')))
            ->orWhere(fn (Builder $s) => $s->where('seller_id', $me->id)
                ->where(fn ($r) => $r->whereNull('seller_last_read_id')->orWhereColumn('seller_last_read_id', '<', 'last_message_id'))))
            ->whereNotNull('last_message_id');
    }

    private function unreadTotal(User $me): int
    {
        return $this->whereUnread(Conversation::query()->for($me)->reorder(), $me)->count();
    }

    /** Either side blocking stops new messages. */
    private function ensureCanMessage(User $me, User $other): void
    {
        if ($other->trashed()) {
            abort(403, 'This person closed their account.');
        }
        if (! $other->isActive()) {
            abort(403, "This account isn't active, so you can't message them.");
        }
        if ($me->hasBlocked($other)) {
            abort(403, 'You blocked this person. Unblock them to send a message.');
        }
        if ($other->hasBlocked($me)) {
            abort(403, "You can't message this person.");
        }
    }

    /**
     * Send a live update. If the live server (Reverb) is down, the message is still saved
     * and the website picks it up on its next check, so never fail the request over it.
     */
    private function announce(object $event): void
    {
        try {
            broadcast($event)->toOthers();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Update "last seen", at most once a minute (one small query, no need to load the field first). */
    private function seen(User $me): void
    {
        User::query()
            ->whereKey($me->id)
            ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subMinute()))
            ->update(['last_seen_at' => now()]);
    }
}
