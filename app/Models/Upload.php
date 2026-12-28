<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A file someone uploaded to attach to a message or SOP. It's served at
 * /api/files/{uuid}: the random uuid is what keeps it private, since
 * links and <img> tags can't send the app's login token.
 */
class Upload extends Model
{
    protected $fillable = ['uuid', 'user_id', 'name', 'mime', 'size', 'path'];
    protected $casts = ['size' => 'integer'];

    /** Images the chat shows inline; everything else is a file card. */
    public const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** What a message or SOP stores about the file. */
    public function toAttachment(): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'size' => $this->size,
            'mime' => $this->mime,
            // No file name in the link: .htaccess refuses paths ending in .zip, .log, ...
            'url' => '/api/files/' . $this->uuid,
        ];
    }

    /**
     * Attachment details for these upload ids, in the order given; unknown ids
     * are dropped. Any existing upload counts, so a forwarded message keeps its files.
     *
     * @param  array<int, string>  $ids
     * @return array<int, array<string, mixed>>
     */
    public static function attachments(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, 'is_string')));
        if (!$ids) {
            return [];
        }
        $found = self::whereIn('uuid', $ids)->get()->keyBy('uuid');
        return collect($ids)->map(fn ($id) => $found->get($id)?->toAttachment())->filter()->values()->all();
    }
}
