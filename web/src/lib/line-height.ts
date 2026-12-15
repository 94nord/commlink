import { Extension } from '@tiptap/react';

/**
 * The spacings a paragraph can be given — the same list the server's
 * sanitizer lets through (`HtmlSanitizer::LINE_HEIGHTS`). Anything else is
 * stripped there, so offering it here would be a choice that silently
 * disappears.
 */
export const LINE_HEIGHTS = ['1', '1.15', '1.5', '2'] as const;

/**
 * Line spacing per paragraph, as an inline `line-height` — the form a mail
 * client actually reads. Null means the default spacing, and no style at
 * all is written.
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
                        default: null,
                        parseHTML: (element) => {
                            const value = element.style.lineHeight;
                            return (LINE_HEIGHTS as readonly string[]).includes(value) ? value : null;
                        },
                        renderHTML: (attributes) => (attributes.lineHeight ? { style: `line-height: ${attributes.lineHeight}` } : {}),
                    },
                },
            },
        ];
    },
});
