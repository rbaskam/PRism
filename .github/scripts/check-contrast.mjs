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

/**
 * The custom properties each selector sets, e.g. { ':root': { background: '0 0% 100%' } }.
 */
function tokensBySelector(source) {
    const blocks = {};

    for (const [, selector, body] of source.matchAll(/([^\n{}]+?)\s*\{([^{}]*)\}/g)) {
        const tokens = Object.fromEntries([...body.matchAll(/--([a-z0-9-]+):\s*([^;]+);/g)].map(([, name, value]) => [name, value.trim()]));

        if (Object.keys(tokens).length > 0) {
            blocks[selector.trim()] = { ...blocks[selector.trim()], ...tokens };
        }
    }

    return blocks;
}

/**
 * The relative luminance of a "hue saturation% lightness%" colour, as WCAG defines it.
 */
function luminance(hsl) {
    const [hue, saturation, lightness] = hsl.split(/\s+/).map((part, index) => parseFloat(part) / (index === 0 ? 1 : 100));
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

const blocks = tokensBySelector(css);
const accents = [...new Set([...css.matchAll(/\[data-accent='([a-z]+)'\]/g)].map(([, accent]) => accent))];
const problems = [];

for (const mode of ['light', 'dark']) {
    for (const accent of ['neutral', ...accents]) {
        const tokens = {
            ...blocks[':root'],
            ...(mode === 'dark' ? blocks['.dark'] : {}),
            ...(accent === 'neutral' ? {} : blocks[mode === 'dark' ? `.dark[data-accent='${accent}']` : `[data-accent='${accent}']`]),
        };

        if (accent !== 'neutral' && !blocks[mode === 'dark' ? `.dark[data-accent='${accent}']` : `[data-accent='${accent}']`]) {
            problems.push(`The ${accent} accent has no ${mode} mode block.`);

            continue;
        }

        for (const [pairs, minimum] of [
            [TEXT, 4.5],
            [CONTROLS, 3],
        ]) {
            for (const [front, back] of pairs) {
                const ratio = contrast(tokens[front], tokens[back]);

                if (ratio < minimum) {
                    problems.push(`${mode} mode, ${accent} accent: --${front} on --${back} is ${ratio.toFixed(2)}:1 and needs ${minimum}:1.`);
                }
            }
        }
    }
}

for (const problem of problems) {
    // GitHub Actions shows these as annotations on the pull request's changed files.
    console.log(process.env.GITHUB_ACTIONS ? `::error file=${FILE}::${problem}` : `${FILE}  ${problem}`);
}

if (problems.length > 0) {
    console.log(`\n${problems.length} contrast problem${problems.length === 1 ? '' : 's'}. See "Themes" in AGENTS.md.`);
    process.exit(1);
}

console.log('Contrast: every colour token passes.');
