<?php

namespace App\Http\Controllers;

use App\Services\TenantState;
use App\Services\WhatsappInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WhatsappInboxController extends Controller
{
    public const VIEWS = ['open' => 'Abertas', 'mine' => 'Minhas', 'unassigned' => 'Sem responsável', 'resolved' => 'Resolvidas', 'all' => 'Todas'];

    public function __construct(private WhatsappInbox $inbox) {}

    /**
     * Company owners and store operators attend conversations. Everyone else is refused.
     */
    private function actor(Request $request): object
    {
        $user = DB::table('users')->where('id', $request->user()->id)->firstOrFail();
        abort_unless($user->access_enabled && $user->tenant_id && ($user->role === 'owner' || ($user->role === 'staff' && $user->staff_profile === 'operator')), 403);
        abort_unless(app(TenantState::class)->active($user->tenant_id), 403);

        return $user;
    }

    /**
     * @return Collection<int, int>
     */
    private function storeIds(object $user): Collection
    {
        return DB::table('stores')->where('tenant_id', $user->tenant_id)->when($user->role === 'staff', fn ($query) => $query->whereIn('id', DB::table('user_store_access')->where('user_id', $user->id)->where('tenant_id', $user->tenant_id)->select('store_id')))->pluck('id');
    }

    private function conversation(object $user, int $id): object
    {
        return DB::table('whatsapp_conversations')->where('tenant_id', $user->tenant_id)->whereIn('store_id', $this->storeIds($user))->where('id', $id)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function listing(Request $request, object $user): array
    {
        $filters = $request->validate(['store_id' => 'nullable|integer|min:1', 'view' => ['nullable', Rule::in(array_keys(self::VIEWS))]]);
        $storeIds = $this->storeIds($user);
        abort_if(! empty($filters['store_id']) && ! $storeIds->contains((int) $filters['store_id']), 404);
        $view = $filters['view'] ?? 'open';
        $base = DB::table('whatsapp_conversations')->join('stores', 'stores.id', '=', 'whatsapp_conversations.store_id')->leftJoin('users', 'users.id', '=', 'whatsapp_conversations.assigned_user_id')->where('whatsapp_conversations.tenant_id', $user->tenant_id)->whereIn('whatsapp_conversations.store_id', $storeIds)
            ->when(! empty($filters['store_id']), fn ($query) => $query->where('whatsapp_conversations.store_id', $filters['store_id']));
        $conversations = (clone $base)->when($view === 'open', fn ($query) => $query->where('whatsapp_conversations.status', '!=', 'resolved'))->when($view === 'mine', fn ($query) => $query->where('whatsapp_conversations.assigned_user_id', $user->id)->where('whatsapp_conversations.status', '!=', 'resolved'))
            ->when($view === 'unassigned', fn ($query) => $query->whereNull('whatsapp_conversations.assigned_user_id')->where('whatsapp_conversations.status', '!=', 'resolved'))->when($view === 'resolved', fn ($query) => $query->where('whatsapp_conversations.status', 'resolved'))
            ->select('whatsapp_conversations.*', 'stores.name as store_name', 'users.name as assigned_name')->orderByDesc('whatsapp_conversations.last_message_at')->orderByDesc('whatsapp_conversations.id')->limit(100)->get();
        $unread = (int) (clone $base)->where('whatsapp_conversations.status', '!=', 'resolved')->sum('whatsapp_conversations.unread_count');

        return compact('conversations', 'filters', 'view', 'unread') + ['stores' => DB::table('stores')->whereIn('id', $storeIds)->orderBy('name')->get(['id', 'name']), 'actor' => $user];
    }

    public function index(Request $request): Response
    {
        return response()->view('whatsapp-inbox', $this->listing($request, $this->actor($request)))->header('Cache-Control', 'private, no-store');
    }

    public function live(Request $request): JsonResponse
    {
        $data = $this->listing($request, $this->actor($request));
        $html = view('partials.whatsapp-conversations', $data)->render();

        return response()->json(['html' => $html, 'signature' => hash('sha256', $html), 'unread' => $data['unread']])->header('Cache-Control', 'no-store');
    }

    /**
     * @return array<string, mixed>
     */
    private function thread(object $user, object $conversation): array
    {
        return ['conversation' => $conversation, 'messages' => DB::table('whatsapp_conversation_messages')->leftJoin('users', 'users.id', '=', 'whatsapp_conversation_messages.author_user_id')->where('conversation_id', $conversation->id)->select('whatsapp_conversation_messages.*', 'users.name as author_name')->orderBy('whatsapp_conversation_messages.id')->limit(300)->get()];
    }

    public function show(Request $request, int $id): Response
    {
        $user = $this->actor($request);
        $conversation = $this->conversation($user, $id);
        $this->inbox->markRead($conversation);
        $conversation = DB::table('whatsapp_conversations')->find($id);

        return response()->view('whatsapp-conversation', $this->thread($user, $conversation) + [
            'actor' => $user, 'store' => DB::table('stores')->find($conversation->store_id), 'connection' => DB::table('whatsapp_connections')->find($conversation->connection_id),
            'attendants' => $this->inbox->attendants($conversation), 'orders' => $this->inbox->orders($conversation), 'blocked' => WhatsappInbox::isBlocked($conversation->tenant_id, $conversation->phone),
            'assignedName' => $conversation->assigned_user_id ? DB::table('users')->where('id', $conversation->assigned_user_id)->value('name') : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function messages(Request $request, int $id): JsonResponse
    {
        $user = $this->actor($request);
        $conversation = $this->conversation($user, $id);
        $this->inbox->markRead($conversation);
        $html = view('partials.whatsapp-thread', $this->thread($user, DB::table('whatsapp_conversations')->find($id)))->render();

        return response()->json(['html' => $html, 'signature' => hash('sha256', $html)])->header('Cache-Control', 'no-store');
    }

    public function reply(Request $request, int $id): RedirectResponse
    {
        $user = $this->actor($request);
        $conversation = $this->conversation($user, $id);
        $data = $request->validate(['body' => 'required|string|max:2000', 'client_key' => 'nullable|uuid']);
        $message = $this->inbox->reply($conversation, $user->id, $data['body'], $data['client_key'] ?? null);

        return redirect()->route('whatsapp.inbox.show', $id)->with($message->status === 'failed' ? 'error' : 'success', $message->status === 'failed' ? $message->error : 'Mensagem enviada.');
    }

    public function retry(Request $request, int $id, int $messageId): RedirectResponse
    {
        $conversation = $this->conversation($this->actor($request), $id);
        $message = $this->inbox->retry($conversation, $messageId);

        return redirect()->route('whatsapp.inbox.show', $id)->with($message->status === 'failed' ? 'error' : 'success', $message->status === 'failed' ? $message->error : 'Mensagem reenviada.');
    }

    public function assign(Request $request, int $id): RedirectResponse
    {
        $user = $this->actor($request);
        $conversation = $this->conversation($user, $id);
        $data = $request->validate(['user_id' => 'required|integer|min:1']);
        $this->inbox->assign($conversation, $user, (int) $data['user_id']);

        return redirect()->route('whatsapp.inbox.show', $id)->with('success', 'Atendimento atualizado.');
    }

    public function resolve(Request $request, int $id): RedirectResponse
    {
        $user = $this->actor($request);
        $this->inbox->resolve($this->conversation($user, $id), $user);

        return redirect()->route('whatsapp.inbox.index')->with('success', 'Atendimento resolvido. Se o cliente escrever de novo, a conversa volta para a lista.');
    }

    public function reopen(Request $request, int $id): RedirectResponse
    {
        $user = $this->actor($request);
        $this->inbox->reopen($this->conversation($user, $id), $user);

        return redirect()->route('whatsapp.inbox.show', $id)->with('success', 'Atendimento reaberto.');
    }
}
