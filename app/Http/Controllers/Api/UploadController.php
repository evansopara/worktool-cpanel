<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Attachments for chat messages and SOPs. POST /uploads stores one file and
 * returns its attachment details; the message or SOP is then saved with the
 * upload ids. GET /files/{uuid} serves it.
 */
class UploadController extends Controller
{
    /** 10 MB. The server's PHP upload limit must allow this too. */
    public const MAX_KB = 10240;

    /** Kept out even though files are never run: no reason to hold them. */
    private const BLOCKED = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'pht', 'exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'js', 'vbs', 'sh', 'htaccess'];

    /** Shown in the browser; anything else downloads. */
    private const INLINE = [...Upload::IMAGE_TYPES, 'application/pdf'];

    public function store(Request $request)
    {
        $request->validate([
            'file' => 'required|file|max:' . self::MAX_KB,
        ], [
            'file.max' => 'Files can be up to 10 MB.',
            'file.uploaded' => 'The file didn’t upload. Files can be up to 10 MB.',
        ]);

        $file = $request->file('file');
        $name = $this->cleanName($file->getClientOriginalName());
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($ext, self::BLOCKED, true)) {
            return response()->json(['message' => 'This type of file can’t be attached.', 'errors' => ['file' => ['This type of file can’t be attached.']]], 422);
        }

        $uuid = (string) Str::uuid();
        $path = $file->storeAs('uploads/' . now()->format('Y/m'), $uuid, 'local');
        if (!$path) {
            return response()->json(['message' => 'The file couldn’t be saved. Try again.'], 500);
        }

        $upload = Upload::create([
            'uuid' => $uuid,
            'user_id' => $request->user()->id,
            'name' => $name,
            'mime' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
            'path' => $path,
        ]);

        return response()->json($upload->toAttachment(), 201);
    }

    /** Public: the uuid is the key. ?download=1 always downloads. */
    public function show(Request $request, string $uuid)
    {
        $upload = Upload::where('uuid', $uuid)->firstOrFail();
        $disk = Storage::disk('local');
        abort_unless($disk->exists($upload->path), 404);

        $inline = in_array($upload->mime, self::INLINE, true) && !$request->boolean('download');
        return $disk->response($upload->path, $upload->name, [
            'Content-Type' => $inline ? $upload->mime : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ], $inline ? 'inline' : 'attachment');
    }

    private function cleanName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', basename($name)) ?? '';
        $name = trim($name);
        return $name === '' ? 'file' : Str::limit($name, 180, '');
    }
}
