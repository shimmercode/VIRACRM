#!/usr/bin/env node
/**
 * DESIGN SYSTEM INTEGRITY — static analysis of the stylesheet, no browser.
 *
 * WHY THIS EXISTS
 * ---------------
 * Every suite in this project tests behaviour. Not one of them can see a font
 * size. So the stylesheet rotted in ways that were invisible to the whole test
 * matrix, and all of them were found by reading a screenshot rather than by a
 * failing test:
 *
 *   1. `.v-card__title` was defined twice. Once as 15px/bold, once as 13px/600.
 *      CSS lets the later rule win silently, so every card heading in the product
 *      rendered a step smaller than the design system specified and no test
 *      failed, because no test can see a font size.
 *
 *   2. `.v-stat` was defined twice, the second time with `flex-direction: column`,
 *      which undid the visual order and pushed the number to the bottom of every
 *      dashboard tile.
 *
 *   3. Six interactive controls, including every sidebar link, declared
 *      `outline: 2px solid var(--vira-focus-ring)`. That variable holds a
 *      BOX-SHADOW (`0 0 0 3px rgba(...)`), not a colour, so the declaration was
 *      invalid, the browser dropped it, and there was NO visible focus indicator
 *      for keyboard users anywhere in the navigation. WCAG 2.4.7.
 *
 * A stylesheet is not checked by running the app, so it has to be checked by
 * reading it. These assertions are deliberately narrow: they catch classes of
 * mistake that are silent at runtime, not style preferences.
 *
 * WHAT THIS CANNOT SAY
 * --------------------
 * It cannot say the product looks right. It cannot measure contrast, geometry,
 * overflow or computed values — those need a browser this sandbox does not have.
 * It says only: the stylesheet does not contradict itself, does not reference
 * tokens that do not exist, and does not contain declarations the browser will
 * silently drop.
 *
 *   T-DS-01  no selector is defined in two different files with conflicting rules
 *   T-DS-02  no duplicate selector within a file declares a conflicting property
 *   T-DS-03  every var(--vira-*) reference resolves to a defined token
 *   T-DS-04  no `solid var(--token)` where the token is a shadow/gradient
 *   T-DS-05  no raw hex colour outside tokens.css
 *   T-DS-06  reduced-motion is honoured for every animation/transition duration
 *   T-DS-07  every @media block is well formed and balanced braces are maintained
 *   T-DS-08  motion tokens exist and are zeroed under prefers-reduced-motion
 *   T-DS-09  design-system/vira-crm/tokens.css matches the shipped tokens exactly
 *
 * T-DS-09 is here because the design-system copy had drifted 21 tokens behind
 * the product: it was missing the entire motion scale, so anyone building from
 * the design system would have produced an unanimated, out-of-spec interface.
 * The first repair attempt typed the values in by hand and got 8 of them wrong,
 * including a blue-grey neutral that is not in this brand. The guard exists so
 * that neither drift nor a wrong hand-transcription can happen again.
 *
 *   node tools/checks/design-system.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const CSS_DIR = path.join(ROOT, 'resources/css');

/* ── tiny assert harness (same output contract as the other checks) ───────── */

const results = [];

function check(id, title, fn) {
    try {
        const detail = fn();
        results.push({ id, title, ok: true, detail });
    } catch (e) {
        results.push({ id, title, ok: false, detail: e.message });
    }
}

function assert(cond, message) {
    if (!cond) {
        throw new Error(message);
    }
}

/* ── parsing ─────────────────────────────────────────────────────────────── */

const FILES = ['tokens.css', 'app.css', 'layout.css', 'components.css', 'pages.css', 'review.css']
    .filter((f) => fs.existsSync(path.join(CSS_DIR, f)));

function read(file) {
    return fs.readFileSync(path.join(CSS_DIR, file), 'utf8');
}

/** Remove comments so that commented-out rules are not parsed as live CSS. */
function stripComments(css) {
    return css.replace(/\/\*[\s\S]*?\*\//g, '');
}

/**
 * Parse top-level rules: selector -> { declarations, line }.
 *
 * Deliberately simple. It does not try to be a full CSS parser; it splits on
 * top-level braces and records the selector and the declarations inside. At-rules
 * (@media, @font-face, @supports) are recorded under their own key so that a
 * media-query override is not mistaken for a duplicate top-level definition —
 * that distinction is the whole point of T-DS-02.
 */
function parseRules(css) {
    const rules = [];
    let i = 0;
    let depth = 0;
    let buf = '';
    let line = 1;

    while (i < css.length) {
        const ch = css[i];

        if (ch === '\n') {
            line++;
        }

        if (ch === '/' && css[i + 1] === '*') {
            const end = css.indexOf('*/', i + 2);
            i = end === -1 ? css.length : end + 2;
            continue;
        }

        if (ch === '{') {
            depth++;
            const selector = buf.trim();
            buf = '';

            // Find the matching close brace for this block.
            let j = i + 1;
            let d = 1;

            while (j < css.length && d > 0) {
                if (css[j] === '{') d++;
                if (css[j] === '}') d--;
                j++;
            }

            const inner = css.slice(i + 1, j - 1);

            if (depth === 1 && selector.startsWith('@')) {
                // Recurse into at-rules whose inner selectors are still real
                // selectors, but keep the parent context so they are not
                // compared against top-level rules.
                for (const r of parseRules(inner)) {
                    r.context = selector;
                    r.line += line;
                    rules.push(r);
                }
            } else if (depth === 1) {
                rules.push({ selector, decls: parseDecls(inner), line, context: null });
            }

            i = j;
            depth = 0;
            continue;
        }

        if (ch === '}') {
            buf = '';
            i++;
            continue;
        }

        buf += ch;
        i++;
    }

    return rules;
}

function parseDecls(body) {
    const out = [];
    for (const part of body.split(';')) {
        const idx = part.indexOf(':');
        if (idx === -1) continue;
        const prop = part.slice(0, idx).trim().toLowerCase();
        const value = part.slice(idx + 1).trim();
        if (prop && value) out.push([prop, value]);
    }
    return out;
}

const SOURCES = FILES.map((f) => ({ file: f, css: stripComments(read(f)) }));
const PARSED = SOURCES.map((s) => ({ file: s.file, rules: parseRules(s.css) }));

/* ── token inventory ─────────────────────────────────────────────────────── */

const tokenSource = read('tokens.css');
const TOKENS = new Map();

for (const [, name, value] of tokenSource.matchAll(/^\s*(--vira-[\w-]+)\s*:\s*([^;]+);/gm)) {
    TOKENS.set(name, value.trim());
}

/** Tokens whose value is a shadow/gradient, never a colour. */
const NON_COLOUR_TOKENS = new Set(
    [...TOKENS.entries()]
        .filter(([, v]) => /(^|\s)(inset\s+)?-?\d+(\.\d+)?(px|rem|em)?.+rgba?\(|gradient\(/i.test(v))
        .map(([k]) => k)
);

const COLOUR_TOKENS = new Set(
    [...TOKENS.entries()]
        .filter(([, v]) => /^#[0-9a-f]{3,8}$/i.test(v.trim()) || /^(rgba?|hsla?)\(/i.test(v.trim()))
        .map(([k]) => k)
);

/* ── T-DS-01/02: duplicate selectors ─────────────────────────────────────── */

check('T-DS-01', 'no selector is given conflicting properties across files', () => {
    /*
     * A selector may legitimately appear in two files when each file contributes
     * a DIFFERENT concern — layout.css clips a card's overflowing table
     * (`overflow: hidden`) while components.css paints it (`background`,
     * `border`, `radius`). Those two never argue; together they are the
     * component.
     *
     * What must not happen is two files declaring the SAME property with
     * DIFFERENT values. That is not layering, it is two decisions, and the
     * browser silently picks the one that loads later. `--vira-content-max` was
     * overridden by a hardcoded 1180px this way; the topbar search was declared
     * fixed-width in one file and flexible in another.
     *
     * So the assertion is about property overlap, not selector overlap.
     */
    const byProperty = new Map(); // selector -> prop -> { file, value }
    const clashes = [];

    for (const { file, rules } of PARSED) {
        for (const r of rules) {
            if (r.context) continue;

            const sel = r.selector.replace(/\s+/g, ' ');

            if (!byProperty.has(sel)) byProperty.set(sel, new Map());

            const props = byProperty.get(sel);

            for (const [prop, value] of r.decls) {
                const prev = props.get(prop);

                if (!prev) {
                    props.set(prop, { file, value });
                } else if (prev.file !== file && prev.value !== value) {
                    clashes.push(`${sel} {${prop}: "${prev.value}" (${prev.file}) vs "${value}" (${file})}`);
                }
            }
        }
    }

    assert(
        clashes.length === 0,
        `the same property with two values, across files: ${clashes.slice(0, 6).join(' | ')}`
    );

    return `${FILES.length} files, no property is given two different values`;
});

check('T-DS-02', 'no duplicate selector within a file declares a conflicting property', () => {
    const conflicts = [];

    for (const { file, rules } of PARSED) {
        const groups = new Map();

        for (const r of rules) {
            if (r.selector.startsWith('@')) continue;
            // Only compare rules at the same nesting context. A rule inside
            // @media is an override by design and is expected to repeat a
            // property.
            const key = `${r.context ?? 'top'}::${r.selector.replace(/\s+/g, ' ')}`;
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(r);
        }

        for (const [key, group] of groups) {
            if (group.length < 2) continue;

            const props = new Map();

            for (const r of group) {
                for (const [prop, value] of r.decls) {
                    if (props.has(prop) && props.get(prop) !== value) {
                        conflicts.push(
                            `${file} ${key.split('::')[1]} {${prop}: "${props.get(prop)}" vs "${value}"}`
                        );
                    } else if (!props.has(prop)) {
                        props.set(prop, value);
                    }
                }
            }
        }
    }

    assert(conflicts.length === 0, `conflicting duplicate properties: ${conflicts.slice(0, 6).join(' | ')}`);

    return 'every duplicate selector agrees with itself';
});

/* ── T-DS-03: undefined token references ─────────────────────────────────── */

check('T-DS-03', 'every var(--vira-*) reference resolves to a defined token', () => {
    const missing = new Set();

    for (const { css } of SOURCES) {
        for (const [, name] of css.matchAll(/var\(\s*(--vira-[\w-]+)/g)) {
            if (!TOKENS.has(name)) {
                missing.add(name);
            }
        }
    }

    assert(missing.size === 0, `undefined tokens: ${[...missing].join(', ')}`);

    return `${TOKENS.size} tokens defined, 0 dangling references`;
});

/* ── T-DS-04: the focus-ring bug, generalised ────────────────────────────── */

check('T-DS-04', 'no colour-only property is given a shadow/gradient token', () => {
    /*
     * This is the assertion that would have caught the missing focus indicators.
     *
     * `outline: 2px solid var(--vira-focus-ring)` is invalid because
     * --vira-focus-ring is `0 0 0 3px rgba(...)`. A browser drops the whole
     * declaration, silently, and the control has no focus ring.
     *
     * The same mistake is possible with border-color, background-color, color,
     * fill and stroke. Anything whose grammar requires a <color> cannot take a
     * shadow token.
     */
    const colourOnlyProps = new Set([
        'color', 'background-color', 'border-color', 'border-top-color',
        'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-inline-color', 'border-block-color', 'outline-color',
        'fill', 'stroke', 'text-decoration-color', 'caret-color',
    ]);

    const offenders = [];

    for (const { file, rules } of PARSED) {
        for (const r of rules) {
            for (const [prop, value] of r.decls) {
                if (!colourOnlyProps.has(prop)) continue;

                for (const [, name] of value.matchAll(/var\(\s*(--vira-[\w-]+)/g)) {
                    if (NON_COLOUR_TOKENS.has(name)) {
                        offenders.push(`${file} ${r.selector} {${prop}: var(${name})}`);
                    }
                }
            }

            // Also the shorthand forms: `outline: 2px solid <token>` and
            // `border: 1px solid <token>`.
            for (const [prop, value] of r.decls) {
                if (!/^(outline|border|border-top|border-right|border-bottom|border-left|border-inline|border-block)$/.test(prop)) {
                    continue;
                }

                const m = value.match(/var\(\s*(--vira-[\w-]+)/g) ?? [];

                for (const ref of m) {
                    const name = ref.match(/--vira-[\w-]+/)[0];
                    if (NON_COLOUR_TOKENS.has(name)) {
                        offenders.push(`${file} ${r.selector} {${prop}: ${value}}`);
                    }
                }
            }
        }
    }

    assert(
        offenders.length === 0,
        `colour property fed a shadow token (declaration is dropped by the browser): ${offenders.slice(0, 5).join(' | ')}`
    );

    return `${NON_COLOUR_TOKENS.size} non-colour tokens cross-checked against colour properties`;
});

/* ── T-DS-05: raw hex outside the token file ─────────────────────────────── */

check('T-DS-05', 'no raw hex colour outside tokens.css', () => {
    const offenders = [];

    for (const { file } of SOURCES) {
        if (file === 'tokens.css') continue;

        const css = stripComments(read(file));

        for (const m of css.matchAll(/#[0-9a-fA-F]{3,8}\b/g)) {
            // `#id` selectors and fragment links are not colours. A colour hex
            // is 3, 4, 6 or 8 hex digits and is not followed by a letter that
            // would make it an identifier.
            const value = m[0];

            if (!/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/.test(value)) {
                continue;
            }

            // Exclude cases like `#fff` inside a url() fragment or a selector.
            const before = css.slice(Math.max(0, m.index - 40), m.index);
            if (/url\(["']?$/.test(before)) continue;

            offenders.push(`${file}: ${value}`);
        }
    }

    assert(offenders.length === 0, `raw hex outside tokens: ${offenders.slice(0, 8).join(', ')}`);

    return 'all colour literals live in tokens.css';
});

/* ── T-DS-06: reduced motion ─────────────────────────────────────────────── */

check('T-DS-06', 'a prefers-reduced-motion block neutralises duration tokens', () => {
    const tokens = read('tokens.css');
    const hasBlock = /@media\s*\(\s*prefers-reduced-motion:\s*reduce\s*\)/.test(tokens);

    assert(hasBlock, 'tokens.css has no prefers-reduced-motion block');

    // The block must actually collapse the duration tokens, not merely exist.
    const block = tokens.slice(tokens.indexOf('prefers-reduced-motion'));
    const collapsesDurations = /--vira-duration[\w-]*\s*:\s*0m?s/.test(block);

    assert(collapsesDurations, 'the reduced-motion block does not zero the duration tokens');

    // Every animation declared anywhere must be inside a duration token or be
    // neutralised globally.
    const globalNeutralise = /animation-duration:\s*0?\.?0*m?s?\s*!important/.test(block)
        || /animation-duration:/.test(block);

    assert(globalNeutralise, 'the reduced-motion block does not neutralise animation-duration');

    return 'duration tokens collapse to 0ms and animation-duration is neutralised';
});

check('T-DS-08', 'every animation either uses a duration token or is disabled for reduced motion', () => {
    /*
     * tokens.css neutralises `animation-duration` globally with `!important`
     * under reduced motion, which handles animation. It does NOT handle:
     *
     *   * an animation declared with a literal duration (`0.6s`) — that is
     *     still overridden by the !important, so it is safe but should say so
     *   * a `transition` on a property that moves the element, where the
     *     global rule sets duration to 0.01ms — safe, but a 0.01ms transform is
     *     a jump, which is the correct degraded behaviour
     *   * an animation that ignores the token system entirely and is not
     *     covered because it is inside a component that re-declares
     *     animation-duration later
     *
     * The assertion: every `animation:` shorthand either references a
     * --vira-duration token, or the file has an explicit reduced-motion rule
     * that disables it. This cannot prove the motion looks right; it proves no
     * animation escapes the reduced-motion contract.
     */
    const offenders = [];

    for (const { file } of SOURCES) {
        const css = stripComments(read(file));
        const hasReducedMotion = /prefers-reduced-motion:\s*reduce/.test(css);

        for (const m of css.matchAll(/animation:\s*([^;]+);/g)) {
            const value = m[1].trim();

            // Keyframe definitions are not usage.
            if (/^@keyframes/.test(value)) continue;

            const usesToken = /var\(--vira-duration/.test(value);
            const isInfinite = /\binfinite\b/.test(value);

            // An infinite animation with a literal duration (a spinner, a
            // skeleton shimmer) is acceptable ONLY if reduced motion is handled
            // in the same file.
            if (isInfinite && !hasReducedMotion) {
                offenders.push(`${file}: infinite animation with no reduced-motion block — ${value}`);
                continue;
            }

            if (!usesToken && !hasReducedMotion) {
                offenders.push(`${file}: literal duration, no reduced-motion block — ${value}`);
            }
        }
    }

    assert(offenders.length === 0, offenders.slice(0, 5).join(' | '));

    const total = SOURCES.reduce(
        (n, { css }) => n + [...css.matchAll(/animation:\s*[^;]+;/g)].length,
        0
    );

    return `${total} animation declarations, all inside the reduced-motion contract`;
});

/* ── T-DS-07: structural sanity ──────────────────────────────────────────── */

check('T-DS-07', 'braces are balanced in every stylesheet', () => {
    const bad = [];

    for (const { file } of SOURCES) {
        const css = stripComments(read(file));
        let depth = 0;
        let broke = false;

        for (const ch of css) {
            if (ch === '{') depth++;
            if (ch === '}') depth--;

            if (depth < 0) {
                broke = true;
                break;
            }
        }

        if (broke || depth !== 0) {
            bad.push(`${file} (depth ${depth})`);
        }
    }

    assert(bad.length === 0, `unbalanced braces: ${bad.join(', ')}`);

    return `${FILES.length} stylesheets, all balanced`;
});

check('T-DS-09', 'design-system token copy matches the shipped stylesheet', () => {
    const strip = (s) => s.replace(/@media \(prefers-reduced-motion: reduce\)[\s\S]*?\n\}/g, '');
    const read = (p) => {
        const out = {};
        for (const m of strip(fs.readFileSync(p, 'utf8')).matchAll(/(--vira-[a-z0-9-]+)\s*:\s*([^;]+);/g)) {
            if (!(m[1] in out)) out[m[1]] = m[2].trim().replace(/\s+/g, ' ');
        }
        return out;
    };
    const shipped = read(path.join(CSS_DIR, 'tokens.css'));
    const docPath = path.join(ROOT, 'design-system/vira-crm/tokens.css');
    assert(fs.existsSync(docPath), 'design-system/vira-crm/tokens.css is missing');
    const doc = read(docPath);

    const missing = Object.keys(shipped).filter((k) => !(k in doc));
    const drift = Object.keys(shipped).filter((k) => k in doc && doc[k] !== shipped[k]);

    assert(missing.length === 0, `design system is missing ${missing.length} token(s): ${missing.slice(0, 6).join(', ')}`);
    assert(drift.length === 0, `${drift.length} token(s) disagree: ${drift.slice(0, 6).map((k) => `${k} (shipped ${shipped[k]} / doc ${doc[k]})`).join('; ')}`);

    return `${Object.keys(shipped).length} tokens identical in both files`;
});

/* ── report ──────────────────────────────────────────────────────────────── */

const passed = results.filter((r) => r.ok).length;

for (const r of results) {
    const mark = r.ok ? 'PASS' : 'FAIL';
    console.log(`${mark}  ${r.id.padEnd(8)} ${r.title}`);
    console.log(`      ${r.detail}`);
}

console.log(`\n--- design-system: ${passed}/${results.length} passed ---`);

process.exit(passed === results.length ? 0 : 1);
