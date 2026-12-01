'use client';

import { useRef } from 'react';
import { Download, FileText, Paperclip, X } from 'lucide-react';
import { cn } from '@/lib/utils';
import { type Attachment, type PendingFile, fileUrl, fmtSize, isImage } from '@/lib/attachments';

// Attachments in chat bubbles and SOPs, the files waiting to be sent, and the
// paperclip that picks them.

/** Images as thumbnails, other files as cards. `dark` = inside a dark bubble. */
export function AttachmentList({ items, dark, className }: { items?: Attachment[] | null; dark?: boolean; className?: string }) {
  if (!items?.length) return null;
  const images = items.filter(isImage);
  const files = items.filter((a) => !isImage(a));
  return (
    <span className={cn('flex flex-col gap-1.5', className)}>
      {images.length > 0 && (
        <span className={cn('grid max-w-[280px] gap-1.5', images.length > 1 && 'grid-cols-2')}>
          {images.map((a) => (
            <a key={a.id} href={fileUrl(a)} target="_blank" rel="noreferrer" title={a.name} className="block overflow-hidden rounded-[14px] outline-none [-webkit-touch-callout:none] focus-visible:ring-2 focus-visible:ring-yellow">
              {/* eslint-disable-next-line @next/next/no-img-element -- served by the API, not Next */}
              <img src={fileUrl(a)} alt={a.name} loading="lazy" draggable={false} className={cn('block w-full object-cover', images.length > 1 ? 'aspect-square' : 'max-h-72')} />
            </a>
          ))}
        </span>
      )}
      {files.map((a) => (
        <a
          key={a.id}
          href={fileUrl(a, true)}
          download={a.name}
          className={cn('flex min-w-0 items-center gap-2.5 rounded-[14px] px-3 py-2.5 no-underline outline-none [-webkit-touch-callout:none] focus-visible:ring-2 focus-visible:ring-yellow', dark ? 'bg-dark-2 text-white' : 'bg-surface text-ink')}
        >
          <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-[10px]', dark ? 'bg-ink text-yellow' : 'bg-stone text-ink-2')}>
            <FileText className="size-[18px]" aria-hidden="true" />
          </span>
          <span className="flex min-w-0 flex-1 flex-col">
            <span className="truncate text-[13.5px] font-semibold">{a.name}</span>
            <span className={cn('text-[12px]', dark ? 'text-on-dark' : 'text-ink-3')}>{fmtSize(a.size)}</span>
          </span>
          <Download className={cn('size-4 shrink-0', dark ? 'text-on-dark' : 'text-ink-3')} aria-label="Download" />
        </a>
      ))}
    </span>
  );
}

/** Files picked for the next message, with upload progress. */
export function PendingFiles({ files, onRemove }: { files: PendingFile[]; onRemove: (key: string) => void }) {
  if (!files.length) return null;
  return (
    <ul aria-label="Files to send" className="m-0 flex list-none flex-wrap gap-2 p-0">
      {files.map((f) => {
        const done = !!f.attachment;
        return (
          <li key={f.key} className={cn('relative flex h-10 max-w-[240px] items-center gap-2 overflow-hidden rounded-full pr-1 pl-3 text-[13px] font-semibold', f.error ? 'bg-missed-tint text-missed' : 'bg-stone text-ink')}>
            {!done && !f.error && (
              <span
                aria-hidden="true"
                className="absolute inset-y-0 left-0 bg-yellow/50 transition-[width]"
                style={{
                  width: `${Math.round(f.progress * 100)}%`,
                }}
              />
            )}
            <FileText className="relative size-4 shrink-0" aria-hidden="true" />
            <span className="relative min-w-0 truncate">{f.name}</span>
            <span className="relative shrink-0 text-[12px] font-normal opacity-75">{f.error ?? (done ? fmtSize(f.size) : `${Math.round(f.progress * 100)}%`)}</span>
            <button
              type="button"
              aria-label={`Remove ${f.name}`}
              onClick={() => onRemove(f.key)}
              className="relative flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-full border-0 bg-transparent text-current outline-none hover:bg-surface focus-visible:ring-2 focus-visible:ring-ink"
            >
              <X className="size-3.5" aria-hidden="true" />
            </button>
          </li>
        );
      })}
    </ul>
  );
}

/** The paperclip: opens the file picker. */
export function AttachButton({ onFiles, disabled, className }: { onFiles: (files: FileList) => void; disabled?: boolean; className?: string }) {
  const input = useRef<HTMLInputElement>(null);
  return (
    <>
      <button
        type="button"
        aria-label="Attach files"
        title="Attach files (up to 10 MB each)"
        disabled={disabled}
        onClick={() => input.current?.click()}
        className={cn('flex shrink-0 cursor-pointer items-center justify-center rounded-full border-0 bg-transparent text-ink-2 outline-none hover:text-ink focus-visible:ring-2 focus-visible:ring-ink disabled:opacity-40', className)}
      >
        <Paperclip className="size-[18px]" aria-hidden="true" />
      </button>
      <input
        ref={input}
        type="file"
        multiple
        hidden
        onChange={(e) => {
          if (e.target.files?.length) onFiles(e.target.files);
          e.target.value = '';
        }}
      />
    </>
  );
}
