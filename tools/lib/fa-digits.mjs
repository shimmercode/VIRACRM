/**
 * Persian/Arabic-Indic digit handling, in one place.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * Comparing Persian and ASCII digits broke five separate things in this repository:
 *
 *   status-split sections keyed «۴» against a table keyed '4' — every row fell to
 *     the default priority band
 *   the decision register's C ids normalised on one side only — 55 rows lost
 *   a documentation check compared «۷» against «7» — three rewrites
 *   an acceptance-document claim failed on «۲۸ از ۱۲۱» versus "28 of 121"
 *   a gate table said «۵ دروازه از ۷» while the checker wanted the ASCII form
 *
 * Each was found by disbelieving output, and each was fixed locally. The local fix
 * is the reason it kept happening: every call site decided for itself whether to
 * normalise, and most decided not to.
 *
 * Two functions, used at every boundary where a digit could be either form. There is
 * no cleverness here on purpose.
 */

const PERSIAN = '۰۱۲۳۴۵۶۷۸۹';
const ARABIC = '٠١٢٣٤٥٦٧٨٩';

/**
 * Persian or Arabic-Indic digits → ASCII.
 *
 * Applied to anything read from a document, a JSON id, or a section number before it
 * is compared with something written in code.
 */
export const toAsciiDigits = (value) =>
    String(value ?? '')
        .replace(/[۰-۹]/g, (d) => String(PERSIAN.indexOf(d)))
        .replace(/[٠-٩]/g, (d) => String(ARABIC.indexOf(d)));

/**
 * ASCII digits → Persian.
 *
 * Applied when writing a number into a Persian sentence that a Persian-language
 * check will later compare against. A report written in Persian with ASCII numerals
 * is not wrong to a reader, but it will not match a pattern written by someone who
 * assumed Persian numerals — and the failure looks like a wrong number rather than a
 * formatting difference.
 */
export const toPersianDigits = (value) =>
    String(value ?? '').replace(/\d/g, (d) => PERSIAN[d]);

/**
 * A comparison key for an identifier that may carry either digit form.
 *
 * `REQ-۵-۰۱` and `REQ-5-01` are the same requirement. Stripping the digits' form is
 * the only way to join across documents that disagree, and they do.
 */
export const idKey = (value) => toAsciiDigits(value).replace(/\s+/g, '');
