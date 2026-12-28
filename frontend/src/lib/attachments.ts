'use client';

import { useCallback, useState } from 'react';
import { uploadsApi } from '@/lib/api';
import { errorText } from '@/lib/tasks';

// Files attached to chat messages and SOPs. A file uploads as soon as it's
// picked; the message or SOP is then saved with the upload ids.

export type Attachment = {
  id: string;
  name: string;
  size: number;
  mime?: string | null;
  url: string;
};

export const MAX_FILE_MB = 10;
export const MAX_FILES = 10;

const IMAGE = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
export const isImage = (a: Pick<Attachment, 'mime'>) => !!a.mime && IMAGE.includes(a.mime);

/** The file's address. The API can live on another host in development. */
export function fileUrl(a: Attachment, download = false): string {
  const host = (process.env.NEXT_PUBLIC_API_URL ?? '').replace(/\/api\/?$/, '');
  return `${host}${a.url}${download ? '?download=1' : ''}`;
}

export function fmtSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(bytes < 10 * 1024 * 1024 ? 1 : 0)} MB`;
}

export type PendingFile = {
  key: string;
  name: string;
  size: number;
  progress: number;
  error?: string;
  attachment?: Attachment;
};

/** Files picked for the next message: each uploads straight away. */
export function useUploads(limit = MAX_FILES) {
  const [files, setFiles] = useState<PendingFile[]>([]);
  const patch = (key: string, p: Partial<PendingFile>) => setFiles((fs) => fs.map((f) => (f.key === key ? { ...f, ...p } : f)));

  const add = useCallback(
    (list: FileList | File[]) => {
      const room = Math.max(0, limit - files.length);
      const next = Array.from(list)
        .slice(0, room)
        .map((file) => {
          const key = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
          const tooBig = file.size > MAX_FILE_MB * 1024 * 1024;
          if (!tooBig) {
            uploadsApi
              .upload(file, (progress) => patch(key, { progress }))
              .then((r) =>
                patch(key, {
                  progress: 1,
                  attachment: r.data as Attachment,
                }),
              )
              .catch((err) =>
                patch(key, {
                  error: errorText(err, 'Upload failed'),
                }),
              );
          }
          return {
            key,
            name: file.name,
            size: file.size,
            progress: 0,
            error: tooBig ? `Over ${MAX_FILE_MB} MB` : undefined,
          } as PendingFile;
        });
      setFiles((current) => [...current, ...next]);
    },
    [limit, files.length],
  );

  return {
    files,
    add,
    remove: (key: string) => setFiles((fs) => fs.filter((f) => f.key !== key)),
    clear: () => setFiles([]),
    /** Uploaded and ready to send */
    ready: files.flatMap((f) => (f.attachment ? [f.attachment] : [])),
    uploading: files.some((f) => !f.attachment && !f.error),
  };
}
