<?php

namespace App\Services;

use App\Models\DirectMessage;
use App\Models\GeneralChannelMessage;
use App\Models\Notification;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectMessage;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * A notification (in-app + push, no email) for each new chat message:
 * direct messages to the other person, project chats to the project's
 * members and manager, the general channel to everyone. Sent after the
 * response so the sender doesn't wait on push delivery.
 *
 * reference_type/_id point at the conversation (chat_direct + the sender,
 * chat_project + the project, chat_general), so the notification opens the
 * chat and opening the chat marks them read.
 */
class ChatNotifications
{
    public static function direct(DirectMessage $m): void
    {
        $sender = $m->sender;
        self::later([(int) $m->receiver_id], (int) $sender->id, self::name($sender), self::preview($m->content, $m->attachments), 'chat_direct', (int) $sender->id, "chat-u{$sender->id}");
    }

    public static function project(ProjectMessage $m, Project $project): void
    {
        $sender = $m->sender;
        $ids = ProjectMember::where('project_id', $project->id)->pluck('user_id')->push($project->manager_id)->filter()->map(fn ($id) => (int) $id)->all();
        $title = Str::before(self::name($sender), ' ') . ' in ' . $project->name;
        self::later($ids, (int) $sender->id, $title, self::preview($m->content, $m->attachments), 'chat_project', (int) $project->id, "chat-p{$project->id}");
    }

    public static function general(GeneralChannelMessage $m): void
    {
        $sender = $m->sender;
        $ids = User::where('is_active', true)->where('role', '!=', 'client')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $title = Str::before(self::name($sender), ' ') . ' in General channel';
        self::later($ids, (int) $sender->id, $title, self::preview($m->content, $m->attachments), 'chat_general', null, 'chat-general');
    }

    /** Opening a conversation clears its message notifications. */
    public static function markRead(int $userId, string $type, ?int $referenceId = null): void
    {
        try {
            Notification::where('user_id', $userId)->where('reference_type', $type)
                ->when($referenceId !== null, fn ($q) => $q->where('reference_id', $referenceId))
                ->where('read', false)
                ->update(['read' => true]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The message as a notification line: quotes and the forwarded mark left out, files named. */
    public static function preview(?string $content, ?array $attachments): string
    {
        $text = str_replace(["\r\n", '\\n'], "\n", (string) $content);
        $text = preg_replace('/^↪ Forwarded\n?/u', '', $text);
        if (preg_match('/^> Replying to .+:\n/u', $text)) {
            $text = preg_replace('/^(>.*\n)+\n*/u', '', $text);
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        $files = $attachments ? count($attachments) : 0;
        if ($files) {
            $label = '📎 ' . ($files === 1 ? ($attachments[0]['name'] ?? 'File') : "{$files} files");
            $text = $text === '' ? $label : "{$label} · {$text}";
        }
        return Str::limit($text === '' ? 'New message' : $text, 140);
    }

    private static function name(?User $u): string
    {
        return trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: 'Someone';
    }

    /** @param array<int, int> $userIds */
    private static function later(array $userIds, int $senderId, string $title, string $message, string $type, ?int $referenceId, string $tag): void
    {
        $recipients = array_values(array_unique(array_filter($userIds, fn ($id) => $id !== $senderId)));
        if (!$recipients) {
            return;
        }
        // Runs once: an app that serves several requests keeps its terminating callbacks.
        $sent = false;
        app()->terminating(function () use (&$sent, $recipients, $title, $message, $type, $referenceId, $tag) {
            if ($sent) {
                return;
            }
            $sent = true;
            foreach ($recipients as $id) {
                try {
                    NotificationService::send($id, 'chat_message', $title, $message, $referenceId, $type, $tag, false);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }
}
