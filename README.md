# Downloads of PRism

**87** downloads of the installers (.dmg, .exe) and **218** of every file attached to a release, as of 2026-12-07.

The [Download stats](https://github.com/rbaskam/PRism/actions/workflows/download-stats.yml) workflow records these once a day. Don't edit this branch by hand: the next run writes over this page, and adds to the two files beside it.

- [daily.csv](daily.csv) has one row per day: the totals so far.
- [assets.csv](assets.csv) has a row for a file whenever its count changed, so a file's count on any day is its latest row up to that day.

## Last 30 days

| Date | Installers | Change | Every file | Change |
| --- | ---: | ---: | ---: | ---: |
| 2026-12-07 | 87 |  | 218 | +3 |
| 2026-12-06 | 87 | +1 | 215 | +1 |
| 2026-12-05 | 86 | +7 | 214 | +22 |
| 2026-12-04 | 79 |  | 192 |  |

## By release

| Release | Installers | Every file |
| --- | ---: | ---: |
| v0.27.1 | 3 | 10 |
| v0.27.0 | 4 | 11 |
| v0.26.0 | 4 | 11 |
| v0.25.0 | 13 | 30 |
| v0.24.0 | 6 | 13 |
| v0.23.1 | 5 | 12 |
| v0.23.0 | 6 | 13 |
| v0.22.0 | 7 | 20 |
| v0.21.0 | 5 | 13 |
| v0.20.0 | 4 | 11 |
| v0.19.0 | 3 | 10 |
| v0.18.0 | 6 | 14 |
| v0.17.0 | 4 | 11 |
| v0.16.0 | 5 | 12 |
| v0.15.0 | 4 | 11 |
| v0.14.1 | 8 | 16 |

## By kind of file

| Kind | Downloads |
| --- | ---: |
| `.blockmap` | 93 |
| `.dmg` | 65 |
| `.zip` | 38 |
| `.exe` | 22 |

## What the numbers mean

- They are GitHub's own running totals, which count every fetch of a file: by a person, by an app updating itself, or by a tool that reads every file of a release. Nothing says how many different people that was.
- The installers are the closest thing to a count of installs. The other files are mostly fetched by updaters and tools.
- GitHub doesn't count downloads of the source code, and a file that is replaced on a release starts again from zero.
- A file or release that is deleted leaves the totals, so they can go down. The rows it already has stay in assets.csv.
