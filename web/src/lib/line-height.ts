import { Extension } from '@tiptap/react';

/**
 * The spacings a paragraph can be given — the same list the server's
 * sanitizer lets through (`HtmlSanitizer::LINE_HEIGHTS`). Anything else is
 * stripped there, so offering it here would be a choice that silently
 * disappears.
 */
export const LINE_HEIGHTS = ['1', '1.15', '1.5', '2'] as const;

/** What a paragraph starts with, and what pasted text without one gets. */
export const DEFAULT_LINE_HEIGHT = '1';

/**
 * Line spacing per paragraph, as an inline `line-height` — the form a mail
 * client actually reads. Always written, the default included: a paragraph
 * without one would get the mail client's own "normal" (about 1.2), so what
 * was sent would not be what was written.
 *
 * Set with `editor.chain().focus().updateAttributes('paragraph', { lineHeight })`;
 * the paragraphs inside a list are paragraphs too, so a list can be spaced
 * the same way.
 */
export const LineHeight = Extension.create({
    name: 'lineHeight',

    addGlobalAttributes() {
        return [
            {
                types: ['paragraph'],
                attributes: {
                    lineHeight: {
                        default: DEFAULT_LINE_HEIGHT,
                        parseHTML: (element) => {
                            const value = element.style.lineHeight;
                            return (LINE_HEIGHTS as readonly string[]).includes(value) ? value : DEFAULT_LINE_HEIGHT;
                        },
                        renderHTML: (attributes) => ({ style: `line-height: ${attributes.lineHeight ?? DEFAULT_LINE_HEIGHT}` }),
                    },
                },
            },
        ];
    },
});
