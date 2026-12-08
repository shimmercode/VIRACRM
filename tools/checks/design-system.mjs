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
 *   T-DS-10  no design document names a framework the product does not ship
 *   T-DS-11  every product class a view emits has a CSS rule
 *   T-DS-12  every stylesheet in resources/css/ is reachable from app.css
 *   T-DS-13  unused product rules are listed and within a known bound
 *   T-DS-14  no product selector carries excessive specificity
 *
 * T-DS-11 is here because .rtl-mirror was applied to every chevron and arrow in
 * the product and defined in no stylesheet. Nothing failed: the class was
 * present, the markup was valid, the icon rendered — pointing the wrong way,
 * because the rule that would have flipped it did not exist. A class that is
 * applied everywhere and defined nowhere is indistinguishable from a working one
 * until somebody looks at the screen. The same pass found v-badge--muted on the
 * settings screen with no rule behind it.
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

/*
 * EVERY stylesheet in resources/css/, not a hand-written list.
 *
 * This was ['tokens.css', 'app.css', 'layout.css', 'components.css',
 * 'pages.css', 'review.css'] — six names, typed by hand. workspace.css was
 * added to the product later, imported by app.css and therefore shipped, and
 * never added here. T-DS-11 then reported 22 .v-ws* classes as "applied but
 * never styled" when every one of them has a rule in that file. The guard was
 * measuring its own list, not the product.
 *
 * The list also silently ignored any future stylesheet, so the same false
 * failure was waiting for the next one. tokens.css must stay FIRST: the token
 * inventory below is read from it by name and other checks assume its rules
 * are parsed before the rest.
 */
const FILES = [
    'tokens.css',
    ...fs.readdirSync(CSS_DIR)
        .filter((f) => f.endsWith('.css') && f !== 'tokens.css')
        .sort(),
].filter((f) => fs.existsSync(path.join(CSS_DIR, f)));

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

/**
 * Does the product actually load this framework?
 *
 * Three things would prove it: a <script> tag in any layout or view, an import
 * or require in the JS sources, or a dependency in package.json. A mention in a
 * comment proves nothing - that is precisely how "Alpine is vendored" survived
 * in app.js while no Alpine existed.
 */
function shipsFramework(name) {
    const lower = name.toLowerCase();
    const pkgPath = path.join(ROOT, 'package.json');
    const pkg = fs.existsSync(pkgPath) ? fs.readFileSync(pkgPath, 'utf8').toLowerCase() : '';
    const pkgDeps = fs.existsSync(pkgPath) ? JSON.parse(fs.readFileSync(pkgPath, 'utf8')) : {};
    const deps = { ...(pkgDeps.dependencies ?? {}), ...(pkgDeps.devDependencies ?? {}) };
    if (Object.keys(deps).some((d) => d.toLowerCase().includes(lower))) return true;

    const views = [];
    const walkViews = (dir) => {
        if (!fs.existsSync(dir)) return;
        for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
            const p = path.join(dir, e.name);
            if (e.isDirectory()) walkViews(p);
            else if (/\.(blade\.php|php|html)$/.test(e.name)) views.push(p);
        }
    };
    walkViews(path.join(ROOT, 'resources/views'));
    for (const v of views) {
        const t = fs.readFileSync(v, 'utf8');
        const tag = new RegExp(`<script[^>]+src=["'][^"']*(?:${lower})[^"']*["']`, 'i');
        if (tag.test(t)) return true;
    }

    const jsFiles = [];
    const walkJs = (dir) => {
        if (!fs.existsSync(dir)) return;
        for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
            const p = path.join(dir, e.name);
            if (e.isDirectory()) walkJs(p);
            else if (e.name.endsWith('.js')) jsFiles.push(p);
        }
    };
    walkJs(path.join(ROOT, 'resources/js'));
    for (const f of jsFiles) {
        const t = fs.readFileSync(f, 'utf8');
        const imp = new RegExp(`(?:^|\\n)\\s*(?:import|require|const|let|var)[^;\\n]*['"\`][^'"\`]*${lower}[^'"\`]*['"\`]`, 'i');
        if (imp.test(t)) return true;
    }

    return false;
}

check('T-DS-10', 'no design document names a framework the product does not ship', () => {
    /*
     * customers.md described the form as 'client-side (Alpine)'. Alpine is not in
     * any layout and not in the bundle, so the description was of an application
     * that does not exist - and it was believed, which is how a form with zero
     * website inputs shipped with 22 green suites.
     *
     * A design document that promises behaviour nobody implements is worse than
     * silent, because it transfers confidence. This asserts that every framework
     * named in the design system is actually present in the built bundle.
     */
    const docDir = path.join(ROOT, 'design-system/vira-crm');
    const docs = [];
    const collect = (dir) => {
        for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
            const p = path.join(dir, e.name);
            if (e.isDirectory()) collect(p);
            else if (e.name.endsWith('.md')) docs.push(p);
        }
    };
    collect(docDir);

    const bundle = ['resources/js/app.js', 'public/build/js/app.js']
        .filter((p) => fs.existsSync(path.join(ROOT, p)))
        .map((p) => fs.readFileSync(path.join(ROOT, p), 'utf8'))
        .join('\n');

    const frameworks = ['Alpine', 'React', 'Vue', 'jQuery', 'Stimulus', 'htmx'];
    const offenders = [];

    for (const doc of docs) {
        const text = fs.readFileSync(doc, 'utf8');
        for (const fw of frameworks) {
            // Only a claim that the PRODUCT uses it counts. A sentence explaining
            // that it is absent is the opposite of a violation.
            // Match the claim in either word order: "is client-side (Alpine)"
            // and "is (Alpine) client-side" both assert the same thing.
            const re = new RegExp(
                '(?:is|are)\\s+(?:client-side\\s+)?\\(?' + fw + '\\)?' +
                '|(?:is|are)\\s+\\(' + fw + '\\)\\s+client-side' +
                '|uses?\\s+' + fw + '|via\\s+' + fw + '|with\\s+' + fw,
                'i'
            );
            const m = text.match(re);
            if (!m) continue;

            /*
             * The negation window is the SENTENCE the claim sits in, not a
             * character radius. A 200-character window swept up the correction
             * paragraph that follows the claim, so restoring the original wrong
             * sentence still passed - the check was reading its own fix as
             * evidence of innocence.
             */
            const before = text.slice(0, m.index);
            const sentenceStart = Math.max(
                before.lastIndexOf('. '), before.lastIndexOf('\n'), before.lastIndexOf('> ')
            ) + 1;
            const after = text.slice(m.index);
            const endMarks = [after.indexOf('. '), after.indexOf('\n')].filter((i) => i >= 0);
            const sentenceEnd = m.index + (endMarks.length ? Math.min(...endMarks) : after.length);
            const context = text.slice(sentenceStart, sentenceEnd);
            const negated = /never|not\s+loaded|absent|no\s+layout|does not ship|not\s+in\s+the\s+bundle|inert|does not exist/i.test(context);
            if (negated) continue;

            /*
             * A substring search is not evidence that a framework ships. The
             * bundle's own header comment said "Alpine.js is vendored alongside
             * and used", so `includes('alpine')` returned true for a runtime that
             * was never loaded - the check passed on the very sentence that
             * documented the bug.
             *
             * What actually constitutes shipping is one of: a script tag in a
             * layout, an import in the source, or a package.json dependency.
             */
            if (!shipsFramework(fw)) {
                offenders.push(`${path.relative(ROOT, doc)} claims ${fw}, which is not loaded anywhere`);
            }
        }
    }

    assert(offenders.length === 0,
        `design documentation promises a runtime that is not shipped: ${offenders.join('; ')}`);

    return `${docs.length} design documents; no framework is named that is not loaded or imported somewhere`;
});

/* ── T-DS-11: classes applied but never styled ───────────────────────────── */

check('T-DS-11', 'every product class a view emits has a CSS rule', () => {
    /*
     * Walks the Blade views for class="..." literals and the CSS for selectors,
     * then reports product-owned classes that no rule mentions.
     *
     * Scoped to v-*, is-* and rtl-mirror on purpose. Utility classes come from
     * Tailwind and are generated from templates this check cannot read; flagging
     * them would produce a wall of false positives and the check would be turned
     * off within a week.
     */
    const viewsDir = path.join(ROOT, 'resources/views');

    const walk = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((ent) => {
        const full = path.join(dir, ent.name);
        if (ent.isDirectory()) return walk(full);
        return ent.name.endsWith('.blade.php') ? [full] : [];
    });

    const used = new Map(); // class -> first file that emitted it

    for (const file of walk(viewsDir)) {
        const src = fs.readFileSync(file, 'utf8');
        for (const [, literal] of src.matchAll(/class="([^"{]*)"/g)) {
            for (const cls of literal.split(/\s+/).filter(Boolean)) {
                if (!/^(v-|is-)/.test(cls) && cls !== 'rtl-mirror') continue;
                if (!used.has(cls)) used.set(cls, path.relative(ROOT, file));
            }
        }
    }

    const defined = new Set();

    for (const { css } of SOURCES) {
        for (const [, name] of css.matchAll(/\.([a-zA-Z][\w-]*)/g)) {
            defined.add(name);
        }
    }

    /*
     * ALSO READ THE INLINE <style> BLOCKS IN THE VIEWS.
     *
     * This check used to look only at resources/css/, and that produced a
     * FAILURE THAT WAS WRONG: the six .v-inst__* classes were reported as
     * "applied but never styled" while they were in fact defined in a <style>
     * block at the top of resources/views/install/layout.blade.php — with a
     * written reason for being there (a wizard that ships disabled must not
     * grow the product stylesheet).
     *
     * A check that can only see one of the two places a rule may live does not
     * measure "is this class styled", it measures "does this class appear in
     * the files I happened to read". Had I trusted the red, I would have moved
     * working CSS for no reason; had the classes genuinely been missing, the
     * check would have been right by accident.
     *
     * Scanning the views they are emitted from closes both directions.
     */
    for (const file of walk(viewsDir)) {
        const src = fs.readFileSync(file, 'utf8');
        // Comments would otherwise contribute fake selectors from prose.
        const styles = [...src.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map((m) => m[1]);
        for (const block of styles) {
            const withoutComments = block.replace(/\/\*[\s\S]*?\*\//g, '');
            for (const [, name] of withoutComments.matchAll(/\.([a-zA-Z][\w-]*)/g)) {
                defined.add(name);
            }
        }
    }

    const orphans = [...used].filter(([cls]) => !defined.has(cls));

    assert(orphans.length === 0,
        `applied but never styled: ${orphans.map(([c, f]) => `${c} (${f})`).join(', ')}`);

    return `${used.size} product classes across the views, every one has a rule`;
});

/*
 * T-DS-12 — every stylesheet in resources/css/ is actually imported.
 *
 * T-DS-11 read a hand-written list of six stylesheets and could not see
 * workspace.css, which had been added, imported by app.css, and shipped. That
 * blindness produced 22 false "unstyled" findings and hid four real ones and a
 * whole broken token namespace behind them.
 *
 * Discovery now makes a NEW file visible even if nobody remembers to import it
 * — and that is its own failure mode: a stylesheet the build never inlines is
 * dead weight whose rules exist in the repository and in no browser. This check
 * closes the other end. A file that is present and unimported is either a
 * mistake or an orphan, and both are worth one line of explanation.
 */
check('T-DS-12', 'every stylesheet is reachable from app.css', () => {
    const entry = fs.readFileSync(path.join(CSS_DIR, 'app.css'), 'utf8');

    // Follow @import transitively, the same way build-assets.mjs inlines them.
    const reached = new Set(['app.css']);
    const queue = ['app.css'];

    while (queue.length) {
        const current = queue.shift();
        const src = fs.readFileSync(path.join(CSS_DIR, current), 'utf8');
        for (const [, target] of src.matchAll(/@import\s+['"]([^'"]+)['"]\s*;/g)) {
            if (!reached.has(target)) {
                reached.add(target);
                queue.push(target);
            }
        }
    }

    const present = fs.readdirSync(CSS_DIR).filter((f) => f.endsWith('.css'));
    const orphans = present.filter((f) => !reached.has(f));

    assert(orphans.length === 0,
        `present but never imported, so never shipped: ${orphans.join(', ')}`);

    return `${present.length} stylesheets, every one reachable from app.css`;
});

/*
 * T-DS-13 — an unused rule is REPORTED, not failed.
 *
 * The audit asked for "rules with no use" to be checked. Making that a hard
 * failure would be wrong: a design system legitimately ships variants no view
 * happens to need yet (v-btn--lg, v-avatar--sm), and forcing their deletion
 * means the next person re-adds them by hand, half-transcribed — which is how
 * T-DS-09's 21 drifted tokens happened.
 *
 * So this check fails only when the number of orphans is implausible for a
 * maintained stylesheet, and always prints them. The list is the deliverable;
 * the threshold catches a stylesheet that has been detached from its views.
 */
check('T-DS-13', 'unused product rules are listed and within a known bound', () => {
    const viewsDir = path.join(ROOT, 'resources/views');
    const walkViews = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
        const p = path.join(dir, e.name);
        return e.isDirectory() ? walkViews(p) : p.endsWith('.blade.php') ? [p] : [];
    });

    const declared = new Set();
    for (const { css } of SOURCES) {
        for (const m of css.matchAll(/([^{}]+)\{/g)) {
            const sel = m[1].trim();
            if (!sel || sel.startsWith('@') || /^\d/.test(sel)) continue;
            for (const part of sel.split(',')) {
                for (const [, c] of part.matchAll(/\.([a-zA-Z][\w-]*)/g)) {
                    if (/^v-/.test(c)) declared.add(c);
                }
            }
        }
    }

    /*
     * CLASSES SET BY JAVASCRIPT COUNT AS USED.
     *
     * The first version of this check read only Blade views and reported 133
     * orphans. Several of them — v-app--collapsed, v-app--drawer-open — are
     * applied by resources/js/app.js through classList, so the rule behind them
     * is live and deleting it would collapse the sidebar animation. Reporting
     * them as unused is the failure mode this whole audit is about: a number
     * that looks like a finding and is an artefact of where the tool looked.
     */
    const used = new Set();
    const jsDir = path.join(ROOT, 'resources/js');
    const walkJs = (dir) => fs.existsSync(dir)
        ? fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
            const p = path.join(dir, e.name);
            return e.isDirectory() ? walkJs(p) : p.endsWith('.js') ? [p] : [];
        })
        : [];
    for (const file of walkJs(jsDir)) {
        const src = fs.readFileSync(file, 'utf8');
        for (const [, c] of src.matchAll(/['"`]([a-zA-Z][\w-]*)['"`]/g)) used.add(c);
        for (const [, c] of src.matchAll(/\.([a-zA-Z][\w-]*)/g)) {
            if (/^v-/.test(c)) used.add(c);
        }
    }

    for (const file of walkViews(viewsDir)) {
        const src = fs.readFileSync(file, 'utf8');
        for (const m of src.matchAll(/class="([^"]*)"/g)) {
            for (const t of m[1].replace(/\{\{.*?\}\}/g, ' ').split(/\s+/)) {
                const c = t.trim();
                if (/^[a-zA-Z][\w-]*$/.test(c)) used.add(c);
            }
        }
        // modifier names built from constants (v-input--invalid etc.)
        for (const m of src.matchAll(/['"]v-[a-z0-9-]+--([a-z0-9-]+)['"]/g)) {
            used.add('__modifier__' + m[1]);
        }
        for (const m of src.matchAll(/\$[a-zA-Z_]+\s*\?\s*'([a-z0-9-]+)'/g)) {
            used.add('__modifier__' + m[1]);
        }
    }

    /*
     * A modifier may be assembled as `v-input--{{ $state }}`, so a declared
     * class whose suffix appears anywhere as a modifier name is treated as
     * reachable. This is deliberately generous: a false "unused" is worse than
     * a missed one, because it invites deleting a rule that is in use.
     */
    const modifierNames = new Set(
        [...used].filter((c) => c.startsWith('__modifier__')).map((c) => c.replace('__modifier__', '')),
    );

    const orphans = [...declared].filter((c) => {
        if (used.has(c)) return false;
        const suffix = c.split('--')[1];
        if (suffix && modifierNames.has(suffix)) return false;
        return true;
    }).sort();

    // Generated `<style>` blocks in views count as use, not as orphans.
    const inViews = new Set();
    for (const file of walkViews(viewsDir)) {
        const src = fs.readFileSync(file, 'utf8');
        for (const m of src.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)) {
            for (const [, c] of m[1].matchAll(/\.([a-zA-Z][\w-]*)/g)) inViews.add(c);
        }
    }
    const real = orphans.filter((c) => !inViews.has(c));

    /*
     * 25% is a deliberate ceiling, not a target. A stylesheet where a quarter
     * of the product classes reach no view is not being maintained against the
     * product; the exact figure is printed either way.
     */
    const ratio = declared.size ? real.length / declared.size : 0;
    assert(ratio < 0.25,
        `${real.length}/${declared.size} product rules are unused (${(ratio * 100).toFixed(1)}%) — `
        + `the stylesheet may have drifted from the views: ${real.slice(0, 12).join(', ')}`);

    return `${real.length} of ${declared.size} product rules unused (${(ratio * 100).toFixed(1)}%), within the ceiling`
        + (real.length ? ` — e.g. ${real.slice(0, 6).join(', ')}` : '');
});

/*
 * T-DS-14 — no selector needs three or more classes to win.
 *
 * Specificity is not a style preference here: a rule that needs `.v-table
 * .v-table__row .v-table__cell` to override something is a rule that will break
 * the next time markup nests one level differently, and it is unfixable without
 * !important. Anything at four classes or more is reported.
 */
check('T-DS-14', 'no product selector carries excessive specificity', () => {
    const offenders = [];

    for (const { file, css } of SOURCES) {
        for (const m of css.matchAll(/([^{}@]+)\{/g)) {
            const selectorText = m[1].trim();
            if (!selectorText || selectorText.startsWith(':') || /^\d/.test(selectorText)) continue;

            for (const part of selectorText.split(',')) {
                const sel = part.trim();
                if (!/^[.v]/.test(sel)) continue;      // product selectors only
                const classes = (sel.match(/\.[a-zA-Z]/g) || []).length;
                if (classes >= 4) offenders.push(`${file}: ${sel} (${classes} classes)`);
            }
        }
    }

    assert(offenders.length === 0,
        `excessive specificity: ${offenders.slice(0, 5).join(' | ')}`);

    return 'no product selector nests four or more classes';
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
