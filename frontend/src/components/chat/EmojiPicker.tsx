'use client';

import { useState } from 'react';
import { Popover } from '@base-ui/react/popover';
import { Smile } from 'lucide-react';
import { cn } from '@/lib/utils';

// The smiley button in chat composers: a grid of common emojis that drops
// the picked one into the message. (The phone's own emoji keyboard works too.)
// Only emojis that older phones and Windows can show.

const GROUPS: { label: string; emojis: string[] }[] = [
  {
    label: 'Smileys',
    emojis: ['😀', '😃', '😄', '😁', '😆', '😅', '😂', '🤣', '😊', '😇', '🙂', '😉', '😌', '😍', '🥰', '😘', '😋', '😎', '🤩', '🥳', '🤗', '🤔', '🤭', '😐', '😑', '😶', '🙄', '😏', '😬', '😮', '😯', '😲', '😳', '🥺', '😢', '😭', '😤', '😡', '🤯', '😴', '🤒', '🤧', '😷'],
  },
  {
    label: 'Gestures',
    emojis: ['👍', '👎', '👌', '✌️', '🤞', '🤝', '👏', '🙌', '🙏', '💪', '👋', '🤙', '👉', '👈', '👆', '👇', '☝️', '✋', '✍️'],
  },
  {
    label: 'Hearts and symbols',
    emojis: ['❤️', '🧡', '💛', '💚', '💙', '💜', '🖤', '🤍', '💯', '✅', '☑️', '❌', '⚠️', '❗', '❓', '⭐', '🌟', '✨', '🔥', '🎉', '🎊', '💡', '📌', '📍'],
  },
  {
    label: 'Work',
    emojis: ['💼', '📁', '📂', '📄', '📝', '📊', '📈', '📉', '📅', '⏰', '⏳', '💻', '🖥️', '📱', '📞', '📧', '📣', '🔗', '🔒', '🔑', '🚀', '🎯', '🏆', '☕'],
  },
];

export function EmojiPicker({ onPick, className }: { onPick: (emoji: string) => void; className?: string }) {
  const [open, setOpen] = useState(false);
  return (
    <Popover.Root open={open} onOpenChange={setOpen}>
      <Popover.Trigger
        aria-label="Add emoji"
        title="Add emoji"
        className={cn('flex shrink-0 cursor-pointer items-center justify-center rounded-full border-0 bg-transparent text-ink-2 outline-none hover:text-ink focus-visible:ring-2 focus-visible:ring-ink', className)}
      >
        <Smile className="size-[18px]" aria-hidden="true" />
      </Popover.Trigger>
      <Popover.Portal>
        {/* Above the full-screen conversation on phones (z-50). */}
        <Popover.Positioner side="top" align="start" sideOffset={8} collisionPadding={12} className="z-[70] outline-none">
          <Popover.Popup
            aria-label="Emojis"
            className="flex max-h-[min(340px,60vh)] w-[min(320px,calc(100vw-24px))] origin-(--transform-origin) flex-col gap-2.5 overflow-y-auto rounded-[20px] bg-surface p-3 font-ui text-ink shadow-float outline-none transition-[opacity,scale] duration-150 data-ending-style:scale-95 data-ending-style:opacity-0 data-starting-style:scale-95 data-starting-style:opacity-0"
          >
            {GROUPS.map((g) => (
              <div key={g.label} role="group" aria-label={g.label} className="flex flex-col gap-1">
                <span className="px-1 text-[11.5px] font-semibold uppercase tracking-[0.06em] text-ink-3">{g.label}</span>
                <div className="grid grid-cols-8 gap-0.5">
                  {g.emojis.map((e) => (
                    <button
                      key={e}
                      type="button"
                      aria-label={e}
                      // Keep focus (and the cursor position) in the message box.
                      onMouseDown={(ev) => ev.preventDefault()}
                      onClick={() => onPick(e)}
                      className="flex aspect-square cursor-pointer items-center justify-center rounded-[10px] border-0 bg-transparent text-[22px] leading-none outline-none hover:bg-surface-2 focus-visible:ring-2 focus-visible:ring-ink"
                    >
                      {e}
                    </button>
                  ))}
                </div>
              </div>
            ))}
          </Popover.Popup>
        </Popover.Positioner>
      </Popover.Portal>
    </Popover.Root>
  );
}

/** Put `insert` into a text box at its cursor; returns the new text and where the cursor goes. */
export function insertAtCursor(el: HTMLTextAreaElement | HTMLInputElement | null, text: string, insert: string): { value: string; caret: number } {
  const start = el?.selectionStart ?? text.length;
  const end = el?.selectionEnd ?? text.length;
  return { value: text.slice(0, start) + insert + text.slice(end), caret: start + insert.length };
}
