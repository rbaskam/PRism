#!/usr/bin/env node
/**
 * Checks the colour tokens in resources/css/app.css for contrast, in light and dark mode and with every accent
 * (see "Themes" in AGENTS.md).
 *
 *   node .github/scripts/check-contrast.mjs        (or: npm run lint:design)
 *
 * Text needs 4.5:1 against what it sits on, and a fill or ring that marks a control needs 3:1 against the page
 * (WCAG 2.1 AA). Borders and the pale fill behind a selected item are decoration here, so they aren't checked.
 *
 * A new accent is picked up from its [data-accent='…'] block. A new token that carries text needs a line in TEXT.
 *
 * The check fails, rather than passes, on anything it can't judge: a colour that isn't written as
 * "hue saturation% lightness%", a missing mode or accent block, or a checked token set under a selector other than
 * :root, .dark and [data-accent='…'].
 */
import { readFileSync } from 'node:fs';

const FILE = 'resources/css/app.css';
const css = readFileSync(new URL(`../../${FILE}`, import.meta.url), 'utf8');

/** Text and what it sits on: [text, background]. */
const TEXT = [
    ['foreground', 'background'],
    ['card-foreground', 'card'],
    ['popover-foreground', 'popover'],
    ['primary-foreground', 'primary'],
    ['primary', 'background'],
    ['secondary-foreground', 'secondary'],
    ['accent-foreground', 'accent'],
    ['destructive-foreground', 'destructive'],
    ['muted-foreground', 'background'],
    ['muted-foreground', 'muted'],
    ['muted-foreground', 'accent'],
    ['muted-foreground', 'secondary'],
    ['muted-foreground', 'sidebar-background'],
    ['muted-foreground', 'sidebar-accent'],
    ['sidebar-foreground', 'sidebar-background'],
    ['sidebar-foreground', 'sidebar-accent'],
    ['sidebar-accent-foreground', 'sidebar-accent'],
    ['sidebar-primary-foreground', 'sidebar-primary'],
];

/** Fills and rings that mark a control, and the page behind them: [fill, page]. */
const CONTROLS = [
    ['primary', 'background'],
    ['ring', 'background'],
    ['destructive', 'background'],
    ['sidebar-primary', 'sidebar-background'],
    ['sidebar-ring', 'sidebar-background'],
];

const CHECKED = new Set([...TEXT, ...CONTROLS].flat());

/**
 * Every rule that sets custom properties, in the stylesheet's order: [{ selector, parts, tokens }]. `parts` are the
 * selector's pieces when it is made only of :root, .dark and [data-accent='…'], which is all this check can match
 * against <html>, and null otherwise.
 */
function tokenRules(source) {
    const rules = [];

    for (const [, selectors, body] of source.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/([^\n{}]+?)\s*\{([^{}]*)\}/g)) {
        const tokens = Object.fromEntries([...body.matchAll(/--([a-z0-9-]+):\s*([^;]+);/g)].map(([, name, value]) => [name, value.trim()]));

        if (Object.keys(tokens).length === 0) {
            continue;
        }

        for (const selector of selectors.split(',').map((part) => part.trim())) {
            const parts = selector.match(/:root|\.dark|\[data-accent='[a-z]+'\]/g) ?? [];

            rules.push({ selector, parts: parts.join('') === selector ? parts : null, tokens });
        }
    }

    return rules;
}

/**
 * The tokens <html> ends up with in a mode with an accent, as the browser cascades them: every rule that applies,
 * the more specific over the less, and the later over the earlier. So a light accent block also counts in dark mode,
 * wherever the dark accent block doesn't set the token again.
 */
function tokensFor(rules, mode, accent) {
    return rules
        .filter(
            ({ parts }) =>
                parts !== null &&
                parts.every((part) => part === ':root' || (part === '.dark' ? mode === 'dark' : part === `[data-accent='${accent}']`)),
        )
        .sort((first, second) => first.parts.length - second.parts.length)
        .reduce((tokens, rule) => ({ ...tokens, ...rule.tokens }), {});
}

/**
 * Whether the stylesheet has a rule written for exactly this mode and accent, e.g. .dark[data-accent='blue'].
 */
function hasRuleFor(rules, mode, accent) {
    return rules.some(
        ({ parts }) =>
            parts !== null &&
            parts.includes('.dark') === (mode === 'dark') &&
            parts.some((part) => part.startsWith('[data-accent')) === (accent !== 'neutral') &&
            (accent === 'neutral' || parts.includes(`[data-accent='${accent}']`)),
    );
}

/**
 * [hue, saturation, lightness] of a "hue saturation% lightness%" colour, the form every token uses. Null for
 * anything else.
 */
function hsl(value) {
    const match = /^(-?\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)%\s+(\d+(?:\.\d+)?)%$/.exec(value ?? '');

    return match ? [Number(match[1]), Number(match[2]) / 100, Number(match[3]) / 100] : null;
}

/**
 * The relative luminance of a colour from hsl(), as WCAG defines it.
 */
function luminance([hue, saturation, lightness]) {
    const chroma = (1 - Math.abs(2 * lightness - 1)) * saturation;
    const sector = (((hue % 360) + 360) % 360) / 60;
    const second = chroma * (1 - Math.abs((sector % 2) - 1));
    const [red, green, blue] = [
        [chroma, second, 0],
        [second, chroma, 0],
        [0, chroma, second],
        [0, second, chroma],
        [second, 0, chroma],
        [chroma, 0, second],
    ][Math.min(Math.floor(sector), 5)].map((channel) => {
        const value = channel + lightness - chroma / 2;

        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

function contrast(first, second) {
    const [lighter, darker] = [luminance(first), luminance(second)].sort((a, b) => b - a);

    return (lighter + 0.05) / (darker + 0.05);
}

const rules = tokenRules(css);
const accents = [...new Set(rules.flatMap(({ selector }) => [...selector.matchAll(/\[data-accent='([a-z]+)'\]/g)].map(([, accent]) => accent)))];
const problems = new Set();

for (const { selector, parts, tokens } of rules) {
    const checked = Object.keys(tokens).filter((name) => CHECKED.has(name));

    if (parts === null && checked.length > 0) {
        problems.add(
            `"${selector}" sets --${checked[0]}, but this check only knows when :root, .dark and [data-accent='…'] apply. Teach it this selector in check-contrast.mjs, or move the token.`,
        );
    }
}

for (const mode of ['light', 'dark']) {
    for (const accent of ['neutral', ...accents]) {
        if (!hasRuleFor(rules, mode, accent)) {
            problems.add(
                accent === 'neutral'
                    ? `There is no ${mode === 'dark' ? '.dark' : ':root'} block of colour tokens, so ${mode} mode can't be checked.`
                    : `The ${accent} accent has no ${mode} mode block.`,
            );

            continue;
        }

        const tokens = tokensFor(rules, mode, accent);

        for (const [pairs, minimum] of [
            [TEXT, 4.5],
            [CONTROLS, 3],
        ]) {
            for (const [front, back] of pairs) {
                const unreadable = [front, back].filter((name) => hsl(tokens[name]) === null);

                for (const name of unreadable) {
                    problems.add(
                        tokens[name] === undefined
                            ? `--${name} isn't set, so its contrast can't be checked.`
                            : `--${name} is "${tokens[name]}", which isn't a "hue saturation% lightness%" colour, so its contrast can't be checked.`,
                    );
                }

                if (unreadable.length > 0) {
                    continue;
                }

                const ratio = contrast(hsl(tokens[front]), hsl(tokens[back]));

                if (ratio < minimum) {
                    problems.add(`${mode} mode, ${accent} accent: --${front} on --${back} is ${ratio.toFixed(2)}:1 and needs ${minimum}:1.`);
                }
            }
        }
    }
}

for (const problem of problems) {
    // GitHub Actions shows these as annotations on the pull request's changed files.
    console.log(process.env.GITHUB_ACTIONS ? `::error file=${FILE}::${problem}` : `${FILE}  ${problem}`);
}

if (problems.size > 0) {
    console.log(`\n${problems.size} contrast problem${problems.size === 1 ? '' : 's'}. See "Themes" in AGENTS.md.`);
    process.exit(1);
}

console.log('Contrast: every colour token passes.');
