<?php

namespace App\Http\Controllers;

use App\Models\MessageGroupConversation;
use App\Models\MessageGroupMessage;
use App\Services\Messaging\Group\GroupConversationService;
use App\Services\Messaging\Group\GroupMessagingGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class GroupMessageController extends Controller
{
    public function __construct(private GroupMessagingGate $gate) {}

    public function index()
    {
        $this->numbers();

        return Inertia::render('GroupMessages', [
            'routes' => [
                'messages' => route('messages.index'),
                'list' => route('messages.groups.list'),
                'store' => route('messages.groups.store'),
                'show' => route('messages.groups.show', ['conversation' => ':conversation']),
                'send' => route('messages.groups.send', ['conversation' => ':conversation']),
                'read' => route('messages.groups.read', ['conversation' => ':conversation']),
            ],
        ]);
    }

    public function list()
    {
        $numbers = $this->numbers();

        $conversations = MessageGroupConversation::with('participants')
            ->where('domain_uuid', session('domain_uuid'))
            ->whereIn('local_number', $numbers)
            ->orderByRaw('coalesce(last_message_at, created_at) desc')
            ->limit(200)
            ->get();

        $unread = DB::table('message_group_messages as m')
            ->leftJoin('message_group_reads as r', function ($join) {
                $join->on('r.conversation_uuid', '=', 'm.conversation_uuid')
                    ->where('r.user_uuid', '=', session('user_uuid'));
            })
            ->whereIn('m.conversation_uuid', $conversations->pluck('conversation_uuid'))
            ->where('m.direction', 'in')
            ->whereRaw('m.id > coalesce(r.last_read_id, 0)')
            ->groupBy('m.conversation_uuid')
            ->selectRaw('m.conversation_uuid, count(*) as unread')
            ->pluck('unread', 'conversation_uuid');

        return response()->json([
            'numbers' => $numbers,
            'conversations' => $conversations->map(fn ($conversation) => $this->summary($conversation) + [
                'unread' => (int) ($unread[$conversation->conversation_uuid] ?? 0),
            ]),
        ]);
    }

    public function store(Request $request, GroupConversationService $service)
    {
        $this->numbers();

        $data = $request->validate([
            'from' => ['required', 'string'],
            'participants' => ['required', 'array', 'max:20'],
            'participants.*' => ['required', 'string', 'max:30'],
            'label' => ['nullable', 'string', 'max:100'],
            'consent_basis' => ['required', 'string', 'max:500'],
            'visibility_acknowledged' => ['accepted'],
            'consent_attested' => ['accepted'],
        ]);

        $conversation = $service->create(
            session('domain_uuid'),
            session('user_uuid'),
            $data['from'],
            $data['participants'],
            $data['label'] ?? null,
            $data['consent_basis'],
        );

        return response()->json(['conversation' => $this->summary($conversation->load('participants'))], 201);
    }

    public function show(string $conversation)
    {
        $conversation = $this->find($conversation);

        $messages = $conversation->messages()->with('deliveries')->orderByDesc('id')->limit(200)->get()->reverse();

        return response()->json([
            'conversation' => $this->summary($conversation),
            'messages' => $messages->values()->map(fn ($message) => $this->row($message)),
        ]);
    }

    public function send(Request $request, string $conversation, GroupConversationService $service)
    {
        $conversation = $this->find($conversation);

        $data = $request->validate([
            'message' => ['required', 'string', 'max:1600'],
            'request_key' => ['required', 'uuid'],
        ]);

        $message = $service->send($conversation, session('user_uuid'), $data['message'], $data['request_key']);

        return response()->json(['message' => $this->row($message->load('deliveries'))], 201);
    }

    public function markRead(Request $request, string $conversation)
    {
        $conversation = $this->find($conversation);
        $data = $request->validate(['last_id' => ['required', 'integer', 'min:0']]);

        $lastId = min(
            (int) $data['last_id'],
            (int) $conversation->messages()->max('id'),
        );

        DB::table('message_group_reads')->updateOrInsert(
            ['conversation_uuid' => $conversation->conversation_uuid, 'user_uuid' => session('user_uuid')],
            ['last_read_id' => $lastId],
        );

        return response()->json(['success' => true]);
    }

    /**
     * Every action goes through here: permission first, then the tenant gate.
     *
     * @return string[]
     */
    private function numbers(): array
    {
        abort_unless(userCheckPermission('messages_view') && userCheckPermission('messages_group'), 403);

        $numbers = $this->gate->numbersFor(session('domain_uuid'));
        abort_if($numbers === [], 404);

        return $numbers;
    }

    private function find(string $uuid): MessageGroupConversation
    {
        $numbers = $this->numbers();
        abort_unless(\Illuminate\Support\Str::isUuid($uuid), 404);

        return MessageGroupConversation::with('participants')
            ->where('domain_uuid', session('domain_uuid'))
            ->whereIn('local_number', $numbers)
            ->findOrFail($uuid);
    }

    private function summary(MessageGroupConversation $conversation): array
    {
        return [
            'id' => $conversation->conversation_uuid,
            'label' => $conversation->label,
            'from' => $conversation->local_number,
            'participants' => $conversation->participantNumbers(),
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
        ];
    }

    private function row(MessageGroupMessage $message): array
    {
        return [
            'id' => $message->id,
            'direction' => $message->direction,
            'sender' => $message->sender_number,
            'text' => $message->message,
            'media_count' => (int) $message->media_count,
            'status' => $message->status,
            'created_at' => $message->created_at?->toIso8601String(),
            'deliveries' => $message->direction === 'out'
                ? $message->deliveries->map(fn ($d) => ['number' => $d->phone_number, 'status' => $d->status])->values()
                : [],
        ];
    }
}
