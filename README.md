# Downloads of PRism

**187** downloads of the installers (.dmg, .exe) and **576** of every file attached to a release, as of 2027-01-02.

The [Download stats](https://github.com/rbaskam/PRism/actions/workflows/download-stats.yml) workflow records these once a day. Don't edit this branch by hand: the next run writes over this page, and adds to the two files beside it.

- [daily.csv](daily.csv) has one row per day: the totals so far.
- [assets.csv](assets.csv) has a row for a file whenever its count changed, so a file's count on any day is its latest row up to that day.

## Last 30 days

| Date | Installers | Change | Every file | Change |
| --- | ---: | ---: | ---: | ---: |
| 2027-01-02 | 187 |  | 576 |  |
| 2027-01-01 | 187 |  | 576 |  |
| 2026-12-31 | 187 |  | 576 |  |
| 2026-12-30 | 187 | +3 | 576 | +5 |
| 2026-12-29 | 184 |  | 571 |  |
| 2026-12-28 | 184 | +1 | 571 | +1 |
| 2026-12-27 | 183 |  | 570 |  |
| 2026-12-26 | 183 |  | 570 | +2 |
| 2026-12-25 | 183 |  | 568 |  |
| 2026-12-24 | 183 | +3 | 568 | +20 |
| 2026-12-23 | 180 | +13 | 548 | +73 |
| 2026-12-22 | 167 |  | 475 | +2 |
| 2026-12-21 | 167 |  | 473 |  |
| 2026-12-20 | 167 |  | 473 |  |
| 2026-12-19 | 167 |  | 473 | +4 |
| 2026-12-18 | 167 | +1 | 469 | +7 |
| 2026-12-17 | 166 | +3 | 462 | +12 |
| 2026-12-16 | 163 | +9 | 450 | +31 |
| 2026-12-15 | 154 | +33 | 419 | +143 |
| 2026-12-14 | 121 | +1 | 276 | +2 |
| 2026-12-13 | 120 |  | 274 |  |
| 2026-12-12 | 120 |  | 274 |  |
| 2026-12-11 | 120 | +1 | 274 | +3 |
| 2026-12-10 | 119 | +5 | 271 | +12 |
| 2026-12-09 | 114 | +7 | 259 | +7 |
| 2026-12-08 | 107 | +20 | 252 | +34 |
| 2026-12-07 | 87 |  | 218 | +3 |
| 2026-12-06 | 87 | +1 | 215 | +1 |
| 2026-12-05 | 86 | +7 | 214 | +22 |
| 2026-12-04 | 79 |  | 192 |  |

## By release

| Release | Installers | Every file |
| --- | ---: | ---: |
| v0.39.0 | 7 | 26 |
| v0.38.0 | 4 | 20 |
| v0.37.0 | 3 | 19 |
| v0.36.0 | 3 | 15 |
| v0.35.0 | 3 | 18 |
| v0.34.0 | 4 | 26 |
| v0.33.0 | 5 | 18 |
| v0.32.1 | 4 | 13 |
| v0.32.0 | 7 | 33 |
| v0.31.1 | 8 | 33 |
| v0.31.0 | 7 | 35 |
| v0.30.0 | 11 | 40 |
| v0.29.0 | 6 | 15 |
| v0.28.1 | 16 | 24 |
| v0.28.0 | 5 | 11 |
| v0.27.1 | 7 | 14 |
| v0.27.0 | 5 | 12 |
| v0.26.0 | 4 | 11 |
| v0.25.0 | 13 | 30 |
| v0.24.0 | 6 | 13 |
| v0.23.1 | 5 | 12 |
| v0.23.0 | 6 | 13 |
| v0.22.0 | 9 | 27 |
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
| `.blockmap` | 193 |
| `.dmg` | 129 |
| `.zip` | 107 |
| `.yml` | 89 |
| `.exe` | 58 |

## What the numbers mean

- They are GitHub's own running totals, which count every fetch of a file: by a person, by an app updating itself, or by a tool that reads every file of a release. Nothing says how many different people that was.
- The installers are the closest thing to a count of installs. The other files are mostly fetched by updaters and tools.
- GitHub doesn't count downloads of the source code, and a file that is replaced on a release starts again from zero.
- A file or release that is deleted leaves the totals, so they can go down. The rows it already has stay in assets.csv.
