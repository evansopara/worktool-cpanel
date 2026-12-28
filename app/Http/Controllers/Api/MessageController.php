<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProjectMessage;
use App\Models\DirectMessage;
use App\Models\GeneralChannelMessage;
use App\Models\MessageReadReceipt;
use App\Models\Project;
use App\Models\Upload;
use App\Models\User;
use App\Services\ChatNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class MessageController extends Controller
{
    /** Project chats are for the people who can see the project. */
    private function requireProject(Request $request, $projectId): Project
    {
        return Project::visibleTo($request->user())->findOrFail($projectId);
    }

    /**
     * Text and/or attachments (upload ids) for a new message. Needs at least
     * one; attachments are only saved when there are some, so sending text
     * works before the database update adds the column.
     */
    private function body(Request $request): array
    {
        $data = $request->validate([
            'content' => 'nullable|string|max:20000',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'string',
        ]);
        $files = Upload::attachments($data['attachments'] ?? []);
        $content = trim((string) ($data['content'] ?? ''));
        if ($content === '' && !$files) {
            abort(response()->json(['message' => 'Write a message or attach a file.', 'errors' => ['content' => ['Write a message or attach a file.']]], 422));
        }
        return $files ? ['content' => $content, 'attachments' => $files] : ['content' => $content];
    }

    private static function isLead(User $user): bool
    {
        return in_array($user->role, ['operations_manager', 'team_lead'], true);
    }

    // Project messages
    public function projectMessages(Request $request, $projectId)
    {
        $this->requireProject($request, $projectId);
        ChatNotifications::markRead($request->user()->id, 'chat_project', (int) $projectId);
        $messages = ProjectMessage::with('sender')
            ->where('project_id', $projectId)
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json($messages);
    }

    public function sendProjectMessage(Request $request, $projectId)
    {
        $project = $this->requireProject($request, $projectId);

        // (parent_id was never saved: replies are quoted in the text.)
        $message = ProjectMessage::create($this->body($request) + [
            'project_id' => $project->id,
            'sender_id' => $request->user()->id,
        ]);
        $message->load('sender');
        ChatNotifications::project($message, $project);

        return response()->json($message, 201);
    }

    public function updateProjectMessage(Request $request, ProjectMessage $message)
    {
        if ($message->sender_id !== $request->user()->id) {
            abort(403, 'Unauthorized');
        }

        $message->update([
            'content' => $request->validate(['content' => 'required|string'])['content'],
            'is_edited' => true,
        ]);

        return response()->json($message);
    }

    public function deleteProjectMessage(Request $request, ProjectMessage $message)
    {
        if ($message->sender_id !== $request->user()->id && !in_array($request->user()->role, ['operations_manager', 'team_lead'])) {
            abort(403, 'Unauthorized');
        }

        $message->delete();
        return response()->json(['message' => 'Message deleted.']);
    }

    // Direct messages
    public function directMessages(Request $request, $userId)
    {
        $authId = $request->user()->id;

        $messages = DirectMessage::with(['sender', 'receiver'])
            ->where(fn($q) => $q->where('sender_id', $authId)->where('receiver_id', $userId))
            ->orWhere(fn($q) => $q->where('sender_id', $userId)->where('receiver_id', $authId))
            ->orderBy('created_at', 'asc')
            ->get();

        ChatNotifications::markRead($authId, 'chat_direct', (int) $userId);
        // Mark received messages as read
        DirectMessage::where('sender_id', $userId)
            ->where('receiver_id', $authId)
            ->where('read', false)
            ->update(['read' => true]);

        return response()->json($messages);
    }

    public function sendDirectMessage(Request $request, $userId)
    {
        $receiver = User::findOrFail($userId);

        $message = DirectMessage::create($this->body($request) + [
            'sender_id' => $request->user()->id,
            'receiver_id' => $receiver->id,
            'read' => false,
        ]);
        $message->load(['sender', 'receiver']);
        ChatNotifications::direct($message);

        return response()->json($message, 201);
    }

    // General channel
    public function generalMessages(Request $request)
    {
        ChatNotifications::markRead($request->user()->id, 'chat_general');
        // The newest 100, oldest first. (Taking the first 100 by date showed
        // the channel's oldest messages and hid everything newer.)
        $messages = GeneralChannelMessage::with('sender')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values();

        return response()->json($messages);
    }

    public function sendGeneralMessage(Request $request)
    {
        $message = GeneralChannelMessage::create($this->body($request) + [
            'sender_id' => $request->user()->id,
        ]);
        $message->load('sender');
        ChatNotifications::general($message);

        return response()->json($message, 201);
    }

    /** Delete your own direct message (for both people). */
    public function deleteDirectMessage(Request $request, DirectMessage $message)
    {
        if ($message->sender_id !== $request->user()->id) {
            abort(403, 'You can only delete your own messages.');
        }
        $message->delete();
        return response()->json(['message' => 'Message deleted.']);
    }

    /** Delete a general channel message: your own, or any as a Team Lead or Operations Manager. */
    public function deleteGeneralMessage(Request $request, GeneralChannelMessage $message)
    {
        if ($message->sender_id !== $request->user()->id && !self::isLead($request->user())) {
            abort(403, 'You can only delete your own messages.');
        }
        $message->delete();
        return response()->json(['message' => 'Message deleted.']);
    }

    /**
     * Pin or unpin a message (body: pinned true/false). Direct chats: either
     * person. Project chats: anyone who can see the project. General channel:
     * Team Leads and Operations Managers.
     */
    public function pin(Request $request, string $type, int $id)
    {
        $user = $request->user();
        $pinned = $request->validate(['pinned' => 'required|boolean'])['pinned'];

        $message = match ($type) {
            'direct' => DirectMessage::findOrFail($id),
            'project' => ProjectMessage::findOrFail($id),
            'general' => GeneralChannelMessage::findOrFail($id),
            default => abort(404),
        };

        $allowed = match ($type) {
            'direct' => in_array($user->id, [(int) $message->sender_id, (int) $message->receiver_id], true),
            'project' => Project::visibleTo($user)->whereKey($message->project_id)->exists(),
            'general' => self::isLead($user),
        };
        if (!$allowed) {
            abort(403, $type === 'general' ? 'Only Team Leads and Operations Managers can pin in the general channel.' : 'You can’t pin messages in this chat.');
        }
        // Code can go live before the SQL update adds the column.
        if (!Schema::hasColumn($message->getTable(), 'is_pinned')) {
            abort(422, 'Pinning isn’t switched on yet (database update pending).');
        }

        // Keep updated_at: it isn't an edit.
        $message->timestamps = false;
        $message->update(['is_pinned' => $pinned]);
        return response()->json($message);
    }

    public function reactToGeneralMessage(Request $request, GeneralChannelMessage $message)
    {
        $data = $request->validate(['emoji' => 'required|string']);
        $reactions = $message->reactions ?? [];
        $emoji = $data['emoji'];
        $userId = (string) $request->user()->id;

        if (!isset($reactions[$emoji])) {
            $reactions[$emoji] = [];
        }

        if (in_array($userId, $reactions[$emoji])) {
            $reactions[$emoji] = array_values(array_filter($reactions[$emoji], fn($id) => $id !== $userId));
            if (empty($reactions[$emoji])) unset($reactions[$emoji]);
        } else {
            $reactions[$emoji][] = $userId;
        }

        $message->update(['reactions' => $reactions]);
        return response()->json($message);
    }

    // Conversations list (for DM sidebar)
    /**
     * GET /messages/inbox — the Inbox conversation list (Inbox artboard):
     * the general channel, the user's project chats and their direct
     * messages, each with its last message, newest first.
     */
    public function inbox(Request $request)
    {
        $user = $request->user();
        // A message with files previews as "📎 name · text".
        $preview = fn ($m) => $m ? [
            'content' => empty($m->attachments) ? $m->content : ChatNotifications::preview($m->content, $m->attachments),
            'sender' => $m->sender ? trim("{$m->sender->first_name} {$m->sender->last_name}") : null,
            'mine' => $m->sender_id === $user->id,
            'at' => $m->created_at?->toIso8601String(),
        ] : null;

        $general = GeneralChannelMessage::with('sender')->latest('id')->first();

        $projects = Project::visibleTo($user)->get(['id', 'name']);
        $lastIds = ProjectMessage::whereIn('project_id', $projects->pluck('id'))
            ->selectRaw('project_id, MAX(id) as id')->groupBy('project_id')->pluck('id', 'project_id');
        $lastProject = ProjectMessage::with('sender')->whereIn('id', $lastIds->values())->get()->keyBy('project_id');

        // One row per person the user has talked to: the latest message and
        // how many of theirs are unread.
        $latestDm = DirectMessage::selectRaw('MAX(id) as id, CASE WHEN sender_id = ? THEN receiver_id ELSE sender_id END as other_id', [$user->id])
            ->where(fn ($q) => $q->where('sender_id', $user->id)->orWhere('receiver_id', $user->id))
            ->groupBy('other_id')
            ->pluck('id', 'other_id');
        $dmRows = DirectMessage::with('sender')->whereIn('id', $latestDm->values())->get()->keyBy('id');
        $unread = DirectMessage::where('receiver_id', $user->id)->where('read', false)
            ->selectRaw('sender_id, COUNT(*) as n')->groupBy('sender_id')->pluck('n', 'sender_id');

        return response()->json([
            'general' => ['last' => $preview($general)],
            'projects' => $projects
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'last' => $preview($lastProject->get($p->id))])
                ->sortByDesc(fn ($p) => $p['last']['at'] ?? '')
                ->values(),
            'direct' => $latestDm
                ->map(fn ($id, $otherId) => [
                    'user_id' => (int) $otherId,
                    'last' => $preview($dmRows->get($id)),
                    'unread' => (int) ($unread[$otherId] ?? 0),
                ])
                ->sortByDesc(fn ($d) => $d['last']['at'] ?? '')
                ->values(),
        ]);
    }

    /**
     * POST /messages/read-all — Inbox's "Mark all as read": every direct
     * message to you, and every chat message notification.
     */
    public function readAll(Request $request)
    {
        $id = $request->user()->id;
        $messages = DirectMessage::where('receiver_id', $id)->where('read', false)->update(['read' => true]);
        foreach (['chat_direct', 'chat_project', 'chat_general'] as $type) {
            ChatNotifications::markRead($id, $type);
        }
        return response()->json(['marked' => $messages]);
    }

    public function conversations(Request $request)
    {
        $userId = $request->user()->id;

        $conversations = DirectMessage::selectRaw('
                CASE WHEN sender_id = ? THEN receiver_id ELSE sender_id END as other_user_id,
                MAX(created_at) as last_message_at,
                SUM(CASE WHEN receiver_id = ? AND read = 0 THEN 1 ELSE 0 END) as unread_count
            ', [$userId, $userId])
            ->where(fn($q) => $q->where('sender_id', $userId)->orWhere('receiver_id', $userId))
            ->groupBy('other_user_id')
            ->orderBy('last_message_at', 'desc')
            ->get();

        return response()->json($conversations);
    }
}
