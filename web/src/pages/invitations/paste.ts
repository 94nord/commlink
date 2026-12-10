import { type DraftRecipient } from './types';

/**
 * Rows pasted from a spreadsheet: one per line, columns E-mail · Adresse ·
 * Navn, separated by a tab (what Excel and Numbers copy) or a semicolon
 * (what a Danish CSV uses). Blank lines are skipped; a header row whose
 * first cell is not an email is skipped too, so pasting with headers works.
 */
export function parsePastedRecipients(text: string): DraftRecipient[] {
    return text
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter((line) => line !== '')
        .map((line) => line.split(line.includes('\t') ? '\t' : ';').map((cell) => cell.trim()))
        .filter((cells, index) => !(index === 0 && !cells[0].includes('@')))
        .map(([email = '', address = '', name = '']) => ({
            customer_id: null,
            email: email || null,
            address: address || null,
            name: name || null,
        }));
}
