import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Toggle } from '@/components/ui/toggle';
import { DEFAULT_LINE_HEIGHT, LINE_HEIGHTS, LineHeight } from '@/lib/line-height';
import { cn } from '@/lib/utils';
import Placeholder from '@tiptap/extension-placeholder';
import { EditorContent, useEditor, type Content } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import { Bold, ChevronRight, Italic, Link as LinkIcon, List, ListOrdered, MoveVertical, Underline as UnderlineIcon, X } from 'lucide-react';
import { forwardRef, useEffect, useImperativeHandle, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

export interface ComposerHandle {
    /** What was written — the footer is not part of it; see `includesFooter`. */
    getHTML: () => string;
    /**
     * Whether this message goes out with the firm's footer. The server adds
     * the footer itself, so the timeline can keep it apart from the words.
     */
    includesFooter: () => boolean;
    getText: () => string;
    /**
     * Insert plain text at the cursor, e.g. a `{navn}` placeholder — in the
     * subject when that is the field last written in, else in the body.
     */
    insertText: (text: string) => void;
}

/**
 * The box a message is typed into, shared by the reply pane and the
 * new-conversation pane. Grows with content up to a cap, then scrolls — a
 * contenteditable div never gets the native drag-to-resize handle a
 * `<textarea>` does, so that requirement falls out for free.
 *
 * `canFormat` follows the channel being written on, and it governs the
 * *extensions themselves*, not just whether the toolbar looks enabled. A
 * disabled-looking button is only a hint — Mod+B would still apply a mark —
 * so on a channel that carries no formatting the marks are not registered at
 * all and there is nothing for a shortcut to do.
 *
 * Even then the parent has the last word: it sends `getHTML()` only where
 * the channel takes it, and the server derives the plain text from that HTML
 * rather than trusting a second copy.
 */
const Composer = forwardRef<
    ComposerHandle,
    {
        placeholder: string;
        ariaLabel: string;
        canFormat: boolean;
        autoFocus?: boolean;
        /** Nothing is loaded to reply to yet — not the same as read-only. */
        disabled?: boolean;
        /**
         * Starting content, for editing something that already exists. Read
         * once at mount — like `autoFocus`, TipTap only applies this at
         * construction, so a caller that needs it to change later should
         * remount with a new `key` rather than expect a live update.
         */
        content?: Content;
        /**
         * The firm's email footer. Not in the text box — a footer typed out
         * under every reply crowds the box and gets edited by accident —
         * but under it, folded to one line that opens to show it in full,
         * and removable for this one message. The server appends it on send
         * (the parent passes `includesFooter()`), the way helpdesks add a
         * signature on send rather than in the editor. Read once at mount.
         */
        signature?: string | null;
        /**
         * Cmd/Ctrl+Enter sends. Enter on its own is always a new line — a
         * message is written, and a stray Enter must never send half of it.
         */
        onSubmit?: () => void;
        onEmptyChange: (empty: boolean) => void;
        /** Every change, as HTML — for a parent that keeps the body in state. */
        onChange?: (html: string) => void;
        /**
         * A subject line for the message, when it is starting an exchange
         * that needs naming. Inside this box rather than above it because it
         * is part of the same message — the way a mail client writes one.
         */
        subject?: { value: string; placeholder: string; label: string; onChange: (value: string) => void };
        /**
         * Just the text line: no toolbar, subject or footer row. For a reply
         * box nobody is writing in yet, so the timeline keeps the room; the
         * parent drops it the moment the box is focused.
         */
        compact?: boolean;
        /** The text box got focus — the parent's cue to unfold it. */
        onFocus?: () => void;
    }
>(({ placeholder, ariaLabel, canFormat, autoFocus, disabled, content, signature, onSubmit, onEmptyChange, onChange, subject, compact = false, onFocus }, ref) => {
    const { t, i18n } = useTranslation('inbox');

    // StarterKit reads `undefined` as "on with defaults" and `false` as
    // "not registered at all" — there is no `true`.
    const enabled = canFormat ? undefined : (false as const);

    // The footer goes out unless it is taken off this message; folded to a
    // line until somebody wants to read it.
    const [includeFooter, setIncludeFooter] = useState(true);
    const [footerOpen, setFooterOpen] = useState(false);
    const footer = signature && signature.trim() !== '' ? signature : null;

    const subjectRef = useRef<HTMLInputElement>(null);
    const lastInSubject = useRef(false);

    const editor = useEditor({
        extensions: [
            // The starting set and nothing else: bold, italic, underline,
            // bullet and numbered lists, links, paragraph breaks. Everything
            // outside it is off, on both channels, because the server's
            // sanitizer would strip it anyway and a button that silently
            // does nothing is worse than no button.
            StarterKit.configure({
                blockquote: false,
                code: false,
                codeBlock: false,
                heading: false,
                horizontalRule: false,
                strike: false,
                // TipTap 3 keeps an empty paragraph after a list at the end
                // and puts it straight back when it is deleted — a last line
                // nobody can remove. Enter on an empty bullet already leaves
                // the list, so nothing is lost.
                trailingNode: false,
                bold: enabled,
                italic: enabled,
                underline: enabled,
                bulletList: enabled,
                orderedList: enabled,
                listItem: enabled,
                listKeymap: enabled,
                link: canFormat ? { openOnClick: false } : false,
            }),
            // Only on an empty box. By default it also marks whichever empty
            // line the cursor is on, so a blank line between two paragraphs
            // read "Skriv et svar…" again.
            Placeholder.configure({ placeholder: ({ editor }) => (editor.isEmpty ? placeholder : '') }),
            // Only where formatting goes out — on SMS there is nothing to
            // space.
            ...(canFormat ? [LineHeight] : []),
        ],
        content,
        editable: !disabled,
        // With a footer below, the cursor starts on the empty line above it.
        autofocus: autoFocus ?? false,
        // TipTap 3 stopped re-rendering on every transaction for
        // performance, which leaves a toolbar reading `editor.isActive()`
        // permanently stale — the buttons never light up for the mark the
        // cursor is actually in. This toolbar is a handful of buttons, so
        // the cost is nothing and the alternative is a lie.
        shouldRerenderOnTransaction: true,
        editorProps: {
            attributes: { role: 'textbox', 'aria-label': ariaLabel },
            handleKeyDown: (_view, event) => {
                // Only Cmd/Ctrl+Enter sends; plain Enter is left to the
                // editor, which makes a new paragraph.
                if (event.key !== 'Enter' || !(event.metaKey || event.ctrlKey) || !onSubmit) return false;

                event.preventDefault();
                onSubmit();
                return true;
            },
        },
        onFocus: () => {
            lastInSubject.current = false;
            onFocus?.();
        },
        onUpdate: ({ editor }) => {
            onEmptyChange(editor.isEmpty || editor.getText().trim() === '');
            onChange?.(editor.getHTML());
        },
    });

    useImperativeHandle(ref, () => ({
        getHTML: () => editor?.getHTML() ?? '',
        includesFooter: () => footer !== null && includeFooter,
        getText: () => editor?.getText() ?? '',
        insertText: (text: string) => {
            const input = subjectRef.current;
            if (lastInSubject.current && input && subject) {
                const start = input.selectionStart ?? input.value.length;
                const end = input.selectionEnd ?? start;
                subject.onChange(input.value.slice(0, start) + text + input.value.slice(end));
                input.focus();
                // Once the new value is on screen; setting it sends the cursor to the end.
                requestAnimationFrame(() => input.setSelectionRange(start + text.length, start + text.length));
                return;
            }
            editor?.chain().focus().insertContent(text).run();
        },
    }));

    // `editable` in the useEditor options only applies at construction —
    // toggling the prop later needs this to actually take effect.
    useEffect(() => {
        editor?.setEditable(!disabled);
    }, [editor, disabled]);

    // A small popover under the toolbar, not a native prompt() — a system
    // dialog looks broken next to the rest of the app, blocks the page, and
    // cannot be styled or driven the way this one can (Enter applies,
    // Escape cancels, an empty value removes the link).
    const [linkOpen, setLinkOpen] = useState(false);
    const [linkValue, setLinkValue] = useState('');
    const linkPopoverRef = useRef<HTMLDivElement>(null);
    const linkInputRef = useRef<HTMLInputElement>(null);

    function openLinkPopover() {
        if (!editor) return;

        setLinkValue((editor.getAttributes('link').href as string | undefined) ?? '');
        setLinkOpen(true);
    }

    function applyLink() {
        if (!editor) return;

        const href = linkValue.trim();

        if (href === '') {
            editor.chain().focus().extendMarkRange('link').unsetLink().run();
        } else {
            editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
        }

        setLinkOpen(false);
    }

    function cancelLinkPopover() {
        setLinkOpen(false);
        editor?.chain().focus().run();
    }

    // Focus the field the moment it appears, and close on an outside click —
    // the two things a native prompt() gave for free.
    useEffect(() => {
        if (!linkOpen) return;

        linkInputRef.current?.focus();
        linkInputRef.current?.select();

        function onPointerDown(event: PointerEvent) {
            if (linkPopoverRef.current && !linkPopoverRef.current.contains(event.target as Node)) {
                cancelLinkPopover();
            }
        }

        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [linkOpen]);

    return (
        <div className={cn('border-input rounded-md border', disabled && 'opacity-60')}>
            {/* No toolbar at all where nothing can be formatted — a row of
                dead buttons above an SMS box is furniture. */}
            {canFormat && !compact && (
                <div className="flex items-center gap-1 border-b p-1">
                    <Toggle
                        size="sm"
                        pressed={editor?.isActive('bold') ?? false}
                        onPressedChange={() => editor?.chain().focus().toggleBold().run()}
                        aria-label={t('format_bold')}
                    >
                        <Bold className="h-4 w-4" />
                    </Toggle>
                    <Toggle
                        size="sm"
                        pressed={editor?.isActive('italic') ?? false}
                        onPressedChange={() => editor?.chain().focus().toggleItalic().run()}
                        aria-label={t('format_italic')}
                    >
                        <Italic className="h-4 w-4" />
                    </Toggle>
                    <Toggle
                        size="sm"
                        pressed={editor?.isActive('underline') ?? false}
                        onPressedChange={() => editor?.chain().focus().toggleUnderline().run()}
                        aria-label={t('format_underline')}
                    >
                        <UnderlineIcon className="h-4 w-4" />
                    </Toggle>
                    <Toggle
                        size="sm"
                        pressed={editor?.isActive('bulletList') ?? false}
                        onPressedChange={() => editor?.chain().focus().toggleBulletList().run()}
                        aria-label={t('format_bullet_list')}
                    >
                        <List className="h-4 w-4" />
                    </Toggle>
                    <Toggle
                        size="sm"
                        pressed={editor?.isActive('orderedList') ?? false}
                        onPressedChange={() => editor?.chain().focus().toggleOrderedList().run()}
                        aria-label={t('format_ordered_list')}
                    >
                        <ListOrdered className="h-4 w-4" />
                    </Toggle>
                    {/* Per paragraph, like a word processor: it applies to
                        the paragraphs the selection touches. */}
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button type="button" variant="ghost" size="sm" className="h-8 gap-1 px-2" aria-label={t('format_line_height')}>
                                <MoveVertical className="h-4 w-4" />
                                <span className="text-xs tabular-nums">
                                    {formatLineHeight(editor?.getAttributes('paragraph').lineHeight ?? DEFAULT_LINE_HEIGHT, i18n.language)}
                                </span>
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start">
                            <DropdownMenuRadioGroup
                                value={editor?.getAttributes('paragraph').lineHeight ?? DEFAULT_LINE_HEIGHT}
                                onValueChange={(value) =>
                                    editor
                                        ?.chain()
                                        .focus()
                                        .updateAttributes('paragraph', { lineHeight: value })
                                        .run()
                                }
                            >
                                {LINE_HEIGHTS.map((value) => (
                                    <DropdownMenuRadioItem key={value} value={value}>
                                        {formatLineHeight(value, i18n.language)}
                                    </DropdownMenuRadioItem>
                                ))}
                            </DropdownMenuRadioGroup>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <div className="relative">
                        <Toggle
                            size="sm"
                            pressed={editor?.isActive('link') ?? linkOpen}
                            onPressedChange={() => (linkOpen ? cancelLinkPopover() : openLinkPopover())}
                            aria-label={t('format_link')}
                        >
                            <LinkIcon className="h-4 w-4" />
                        </Toggle>

                        {linkOpen && (
                            <div
                                ref={linkPopoverRef}
                                className="bg-popover text-popover-foreground absolute top-full left-0 z-10 mt-1 flex w-64 items-center gap-1 rounded-md border p-1.5 shadow-md"
                            >
                                <Input
                                    ref={linkInputRef}
                                    value={linkValue}
                                    onChange={(e) => setLinkValue(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            applyLink();
                                        } else if (e.key === 'Escape') {
                                            e.preventDefault();
                                            cancelLinkPopover();
                                        }
                                    }}
                                    placeholder={t('link_url_placeholder')}
                                    aria-label={t('link_url_label')}
                                    className="h-8"
                                />
                                <Button type="button" size="sm" className="h-8 px-2" onClick={applyLink}>
                                    {t('link_apply')}
                                </Button>
                            </div>
                        )}
                    </div>
                </div>
            )}
            {subject && !compact && (
                <input
                    ref={subjectRef}
                    onFocus={() => {
                        lastInSubject.current = true;
                    }}
                    value={subject.value}
                    disabled={disabled}
                    onChange={(e) => subject.onChange(e.target.value)}
                    onKeyDown={(e) => {
                        // Enter belongs to the body, not to sending something
                        // that is only a subject.
                        if (e.key === 'Enter') e.preventDefault();
                    }}
                    placeholder={subject.placeholder}
                    aria-label={subject.label}
                    // A shade larger than the body, so the message reads as
                    // a titled thing rather than two equal fields.
                    className="placeholder:text-muted-foreground w-full border-b px-3 py-2 text-base font-medium outline-hidden md:text-sm"
                />
            )}

            <EditorContent
                editor={editor}
                className={cn(
                    'max-h-52 overflow-y-auto px-3 py-3 text-base md:text-sm',
                    '[&_.ProseMirror]:outline-hidden',
                    '[&_.ProseMirror_p.is-editor-empty:first-child::before]:text-muted-foreground',
                    '[&_.ProseMirror_p.is-editor-empty:first-child::before]:pointer-events-none',
                    '[&_.ProseMirror_p.is-editor-empty:first-child::before]:float-left',
                    '[&_.ProseMirror_p.is-editor-empty:first-child::before]:h-0',
                    '[&_.ProseMirror_p.is-editor-empty:first-child::before]:content-[attr(data-placeholder)]',
                )}
            />
            {/* The footer, folded to the word "Footer" so it does not take over
                the box on every reply. It opens to show exactly what will go
                out, and can be left off this one message. */}
            {footer && !compact && (
                <div className="border-t px-3 py-1.5 text-xs text-neutral-500 dark:text-neutral-400">
                    {includeFooter ? (
                        <>
                            <div className="flex items-center gap-1">
                                <button
                                    type="button"
                                    onClick={() => setFooterOpen((open) => !open)}
                                    aria-expanded={footerOpen}
                                    className="flex min-w-0 flex-1 items-center gap-1 text-left hover:text-neutral-700 dark:hover:text-neutral-200"
                                >
                                    <ChevronRight className={cn('h-3.5 w-3.5 shrink-0 transition-transform', footerOpen && 'rotate-90')} aria-hidden />
                                    <span className="shrink-0 font-medium">{t('footer_label')}</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setIncludeFooter(false)}
                                    className="shrink-0 rounded p-0.5 hover:bg-neutral-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                                    aria-label={t('footer_remove')}
                                    title={t('footer_remove')}
                                >
                                    <X className="h-3.5 w-3.5" />
                                </button>
                            </div>
                            {footerOpen && (
                                // Saved through the server's sanitizer, so
                                // safe to render as it will be sent.
                                <div className="rich-body mt-1.5 pl-[18px] text-sm text-neutral-600 dark:text-neutral-300" dangerouslySetInnerHTML={{ __html: footer }} />
                            )}
                        </>
                    ) : (
                        <button
                            type="button"
                            onClick={() => setIncludeFooter(true)}
                            className="hover:text-neutral-700 hover:underline dark:hover:text-neutral-200"
                        >
                            {t('footer_restore')}
                        </button>
                    )}
                </div>
            )}
        </div>
    );
});

Composer.displayName = 'Composer';

/** `1.5` as the reader writes it — "1,5" in Danish — with one decimal at least. */
function formatLineHeight(value: string, language: string): string {
    return Number(value).toLocaleString(language, { minimumFractionDigits: 1, maximumFractionDigits: 2 });
}

export default Composer;
