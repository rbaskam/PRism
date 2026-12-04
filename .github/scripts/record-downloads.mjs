#!/usr/bin/env node
/**
 * Records how many times each file attached to a release has been downloaded, so the numbers can be followed over
 * time. GitHub only reports a running total for each file, with no history, so the "Download stats" workflow runs
 * this once a day and commits the result to the download-stats branch.
 *
 *   GITHUB_REPOSITORY=owner/repo node .github/scripts/record-downloads.mjs <directory>
 *
 * It keeps three files in <directory>:
 *   assets.csv   date,release,asset,downloads   A row whenever a file's count changed, so a file's count on any day
 *                                                is its latest row up to that day.
 *   daily.csv    date,installers,all_files      One row per day: the totals so far for the installers (the files a
 *                                                person downloads to install the app) and for every file.
 *   README.md    The last 30 days, each release and each kind of file, for reading on GitHub.
 *
 * Running it again on the same day replaces that day's rows. Draft releases are left out, since their files are
 * still being uploaded. A file or release that is deleted leaves the totals from that day on, and keeps the rows it
 * already has in assets.csv. Set GITHUB_TOKEN to send an authenticated request (the workflow does); a public
 * repository works without one.
 */
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const ASSETS_HEADER = 'date,release,asset,downloads';
const DAILY_HEADER = 'date,installers,all_files';
const DAYS_SHOWN = 30;

/** The files a person downloads to install the app; the rest are fetched by updaters and other tools. */
const INSTALLER = /\.(dmg|pkg|exe|msi|appimage|deb|rpm)$/i;

const number = new Intl.NumberFormat('en');

/**
 * The published releases of a repository and how often each of their files has been downloaded:
 * [{ release, assets: [{ asset, downloads }] }], newest release first.
 */
export async function fetchReleases(repository, token) {
    const releases = [];

    for (let page = 1; ; page++) {
        const response = await fetch(`https://api.github.com/repos/${repository}/releases?per_page=100&page=${page}`, {
            headers: {
                Accept: 'application/vnd.github+json',
                'User-Agent': 'download-stats',
                'X-GitHub-Api-Version': '2022-11-28',
                ...(token ? { Authorization: `Bearer ${token}` } : {}),
            },
        });

        if (!response.ok) {
            throw new Error(`GitHub answered ${response.status} ${response.statusText} when asked for the releases of ${repository}.`);
        }

        const batch = await response.json();

        releases.push(...batch);

        if (batch.length < 100) {
            break;
        }
    }

    return releases
        .filter((release) => !release.draft)
        .map((release) => ({
            release: release.tag_name,
            assets: release.assets.map((asset) => ({ asset: asset.name, downloads: asset.download_count })),
        }));
}

/**
 * The rows of one of the CSV files, without its header. No value in them ever needs quoting (see recordSnapshot()).
 */
function rows(csv) {
    return csv
        .split('\n')
        .slice(1)
        .filter((line) => line.trim() !== '')
        .map((line) => line.trim().split(','));
}

function csv(header, lines) {
    return [header, ...lines.map((line) => line.join(','))].join('\n') + '\n';
}

/**
 * The totals of a snapshot from fetchReleases(): downloads of the installers, and of every file.
 */
export function totals(snapshot) {
    const assets = snapshot.flatMap(({ assets }) => assets);
    const sum = (list) => list.reduce((total, { downloads }) => total + downloads, 0);

    return { installers: sum(assets.filter(({ asset }) => INSTALLER.test(asset))), allFiles: sum(assets) };
}

/**
 * Adds a day's snapshot to the two CSV files, given and returned as text. A file gets a row in assets.csv only when
 * its count differs from the last one recorded before that day, and the day's rows replace any it already has.
 */
export function recordSnapshot({ assetsCsv = '', dailyCsv = '' }, snapshot, date) {
    const earlier = rows(assetsCsv).filter(([day]) => day !== date);
    const lastCount = new Map(earlier.map(([, release, asset, downloads]) => [`${release},${asset}`, Number(downloads)]));
    const changed = [];

    for (const { release, assets } of snapshot) {
        for (const { asset, downloads } of assets) {
            // GitHub cleans file names and these tags are version numbers, so this never happens; but a comma or a
            // line break would silently shift every column after it, so stop rather than write it.
            if (/[",\r\n]/.test(release + asset)) {
                throw new Error(`"${release}" and "${asset}" can't go in a CSV file as they are.`);
            }

            if (lastCount.get(`${release},${asset}`) !== downloads) {
                changed.push([date, release, asset, String(downloads)]);
            }
        }
    }

    const { installers, allFiles } = totals(snapshot);
    const days = [...rows(dailyCsv).filter(([day]) => day !== date), [date, String(installers), String(allFiles)]].sort(([first], [second]) =>
        first.localeCompare(second),
    );

    return { assetsCsv: csv(ASSETS_HEADER, [...earlier, ...changed]), dailyCsv: csv(DAILY_HEADER, days), filesChanged: changed.length };
}

/**
 * How a count moved since the row before it: "+3", "−2", or nothing when it didn't move or there is no row before.
 */
function change(now, before) {
    if (before === undefined || now === before) {
        return '';
    }

    return now > before ? `+${number.format(now - before)}` : `−${number.format(before - now)}`;
}

/**
 * The page shown on the branch: the totals, the last days, and the latest snapshot by release and by kind of file.
 */
export function summary(repository, snapshot, dailyCsv, date) {
    const days = rows(dailyCsv).map(([day, installers, allFiles]) => ({ day, installers: Number(installers), allFiles: Number(allFiles) }));
    const { installers, allFiles } = totals(snapshot);
    const assets = snapshot.flatMap(({ assets }) => assets);
    const extension = (name) =>
        INSTALLER.test(name) ? name.match(INSTALLER)[0].toLowerCase() : (name.match(/\.[a-z0-9]+$/i)?.[0].toLowerCase() ?? name);
    const byKind = new Map();

    for (const { asset, downloads } of assets) {
        byKind.set(extension(asset), (byKind.get(extension(asset)) ?? 0) + downloads);
    }

    const installerKinds = [...byKind.keys()].filter((kind) => INSTALLER.test(kind)).sort();
    const lastDays = days
        .map((day, index) => ({ ...day, before: days[index - 1] }))
        .slice(-DAYS_SHOWN)
        .reverse();

    return `# Downloads of ${repository.split('/')[1]}

**${number.format(installers)}** downloads of the installers${installerKinds.length > 0 ? ` (${installerKinds.join(', ')})` : ''} and **${number.format(allFiles)}** of every file attached to a release, as of ${date}.

The [Download stats](https://github.com/${repository}/actions/workflows/download-stats.yml) workflow records these once a day. Don't edit this branch by hand: the next run writes over this page, and adds to the two files beside it.

- [daily.csv](daily.csv) has one row per day: the totals so far.
- [assets.csv](assets.csv) has a row for a file whenever its count changed, so a file's count on any day is its latest row up to that day.

## Last ${DAYS_SHOWN} days

| Date | Installers | Change | Every file | Change |
| --- | ---: | ---: | ---: | ---: |
${lastDays.map(({ day, installers, allFiles, before }) => `| ${day} | ${number.format(installers)} | ${change(installers, before?.installers)} | ${number.format(allFiles)} | ${change(allFiles, before?.allFiles)} |`).join('\n')}

## By release

| Release | Installers | Every file |
| --- | ---: | ---: |
${snapshot.map(({ release, assets }) => `| ${release} | ${number.format(totals([{ assets }]).installers)} | ${number.format(totals([{ assets }]).allFiles)} |`).join('\n')}

## By kind of file

| Kind | Downloads |
| --- | ---: |
${[...byKind]
    .sort(([, first], [, second]) => second - first)
    .map(([kind, downloads]) => `| \`${kind}\` | ${number.format(downloads)} |`)
    .join('\n')}

## What the numbers mean

- They are GitHub's own running totals, which count every fetch of a file: by a person, by an app updating itself, or by a tool that reads every file of a release. Nothing says how many different people that was.
- The installers are the closest thing to a count of installs. The other files are mostly fetched by updaters and tools.
- GitHub doesn't count downloads of the source code, and a file that is replaced on a release starts again from zero.
- A file or release that is deleted leaves the totals, so they can go down. The rows it already has stay in assets.csv.
`;
}

async function main() {
    const [directory] = process.argv.slice(2);
    const repository = process.env.GITHUB_REPOSITORY;

    if (!directory || !repository) {
        console.error('Usage: GITHUB_REPOSITORY=owner/repo node .github/scripts/record-downloads.mjs <directory>');
        process.exit(1);
    }

    const date = new Date().toISOString().slice(0, 10);
    const read = (file) => (existsSync(join(directory, file)) ? readFileSync(join(directory, file), 'utf8') : '');
    const snapshot = await fetchReleases(repository, process.env.GITHUB_TOKEN);
    const before = rows(read('daily.csv'))
        .filter(([day]) => day !== date)
        .at(-1);
    const { assetsCsv, dailyCsv, filesChanged } = recordSnapshot({ assetsCsv: read('assets.csv'), dailyCsv: read('daily.csv') }, snapshot, date);
    const { installers, allFiles } = totals(snapshot);

    mkdirSync(directory, { recursive: true });
    writeFileSync(join(directory, 'assets.csv'), assetsCsv);
    writeFileSync(join(directory, 'daily.csv'), dailyCsv);
    writeFileSync(join(directory, 'README.md'), summary(repository, snapshot, dailyCsv, date));

    const since = (now, column) => (before && change(now, Number(before[column])) ? ` (${change(now, Number(before[column]))})` : '');

    console.log(
        `${date}: ${number.format(installers)} installer downloads${since(installers, 1)}, ${number.format(allFiles)} of every file${since(allFiles, 2)}. ` +
            `${filesChanged} file${filesChanged === 1 ? '' : 's'} changed since the last day recorded.`,
    );
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    await main();
}
