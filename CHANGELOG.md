# Changelog

All notable changes to PRism are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Every pull request adds its user-facing changes under **Unreleased**. When it is merged, the release workflow turns
**Unreleased** into the next version: breaking changes or a `### Removed` section bump the major version, `### Added`,
`### Changed` or `### Deprecated` the minor version, and anything else (`### Fixed`, `### Security`) the patch version.

## [Unreleased]

## [0.39.0] - 2026-12-23

### Added

- **Effort** in Settings → Claude sets how hard Claude thinks, from low to max. You can pick another level each time you start a review.
- **Ultracode** for a review, off until you turn it on: several agents review the pull request from different angles and check each other's findings. It takes several times as long and uses many times more of your Claude plan or budget. It needs Claude Code 2.1.353 or later.
- A review says which effort it ran at, and whether you turned on ultracode for it, beside its model.

### Changed

- Claude works at medium effort unless you choose another level. It used to follow the level in your own Claude Code settings, so if that was higher and you want to keep it, pick it in Settings → Claude.
- You pick Claude's model from a list in Settings → Claude: one version, such as Opus 5.6, or always the latest Opus, Sonnet, Haiku or Fable. **Another model…** takes any other name.

## [0.38.0] - 2026-12-22

### Changed

- What you're writing is still there after PRism locks itself: comments, replies, questions, a review, and settings you hadn't saved yet. So is the tab you were on. It's only kept in memory, so it's gone once you quit PRism or close its window.
- Moving between files with `j` and `k` in **Files changed** outlines the file you're on, which is the one `v` marks as viewed.
- A comment waiting in your review on a file that has left the pull request is listed above the files, where you can edit or remove it.
- With a filter or a search on in the **Inbox**, the button at the top marks only the notifications you see as read, and says how many.
- **Review history** says how many findings of the latest review are new, still present and resolved.
- Long names are easier to read in a small window: titles in lists can take two lines, the branch a pull request goes into is always shown on its page, and a path is shortened in its folders before its file name.
- A private repository shows a lock on its card instead of a label, which leaves room for its whole name.

### Fixed

- Updating PRism no longer leaves part of the previous version running in the background. It went on syncing and reviewing beside the new version, so the database errors that 0.37.0 said were fixed could still happen, and some reviews failed for no clear reason. What earlier updates left running stops when this version starts, and from now on PRism restarts about ten seconds faster to install an update.
- When GitHub refuses a comment, a reply or a review, PRism always says so, in the dialog when you're in one, and keeps what you wrote. It could look as if it had been posted.
- Comments and AI findings you send with a review stay on the code they're about when new commits have moved it. Those from an earlier commit are posted on that commit.
- Text you already sent no longer comes back in your next comment or review.
- A reply you haven't sent stays when new commits move its line, when you switch the diff layout and when you collapse the file. A reply Claude drafted stays when someone else comments.
- Selecting code or pressing the arrow keys while you write a comment no longer moves it to other lines. An empty comment box still moves along, but leaves the code you selected as it is, so you can copy it.
- Clicking a desktop notification no longer throws away what you were writing.
- **Refresh from GitHub** also shows new commits, and that a pull request was merged.
- An alert about a comment on a merged pull request opens a conversation with that comment in it.
- Review requests through your teams stay in your lists when GitHub's hourly request limit is used up.
- A repository that is renamed on GitHub stays tracked when you open one of its notifications.
- Automatic AI reviews start each time someone asks for your review, also when they ask again, and no longer for everything that was already waiting when you connect another account.
- **Recently closed** keeps the pull requests you were asked to review when someone else merges them.
- Your own pull request no longer says it has new commits since your review.
- The Inbox's unread count only covers the notifications it lists, **Mark all as read** leaves the ones that arrived since you opened it, and the bell lists the newest alerts first.
- `j`, `k` and `v` reach every file when the last ones fit in the window, and `v` marks the file you last clicked or selected a line in.
- PRism doesn't push Claude's fix to a pull request that was merged or closed in the meantime. A fix you stopped and removed stays removed.
- Findings that are still present after another AI review are counted, and two findings with the same title in one file are both kept.
- An AI review that waited while new commits were pushed belongs to the commit Claude read.
- When a review reaches its spending limit, PRism says so in plain words and counts what it cost in **Stats**.
- Code inside a list keeps its indentation in Claude's answers.
- The countdown after too many wrong PINs goes on while your computer sleeps.
- When GitHub refuses the check for a new version, PRism tries again soon instead of saying you're up to date. An update whose download was cut off is downloaded again, and the notification about a new version follows **Show desktop notifications**.
- After you connect GitHub, the next step suggests the repositories where your review is requested.
- In dark mode, a task that isn't done no longer looks filled in in a description.

## [0.37.0] - 2026-12-22

### Changed

- New commits no longer throw away what you're writing. The files and the conversation load again by themselves, and a comment or question you haven't sent stays where it was. If its file changed, PRism asks you to select the lines again and keeps your text.
- Comments and questions written before new commits arrived are marked **written on an earlier commit**, and are posted on the commit you were looking at.
- Tracking a repository no longer reports every open pull request in it as new, or starts AI reviews of them.
- PRism checks for a new version again within 15 minutes when a check fails, for example because you were offline.
- The accent colour you chose in Settings → Appearance is outlined in that colour.
- When the only AI review of a pull request failed, you see what went wrong and **Try again**, without **No AI review yet** underneath.
- **What's new** opens with **Got it** ready to press.

### Fixed

- Syncing, reviews and notifications no longer fail now and then because PRism's own database was busy.
- Commenting on a pull request after you approved it or requested changes keeps your approval or request in PRism, as it does on GitHub.
- A finding is posted on the lines Claude saw it on, even when new commits have moved them.
- A review you cancel just as it finishes stays cancelled, and deleting a question stops Claude working on it.
- When Claude runs out of time, PRism says so and after how long. You also get an alert when an answer or a fix fails.
- **Try again** on a failed fix chooses the same review comments again.
- **Mark all as read** in the Inbox only marks the notifications you can see, not ones that arrived since.
- You get a new alert when a pull request you already heard about needs you for another reason, such as a mention after a review request.
- The Inbox fetches up to 200 notifications from GitHub, so it no longer stops at the newest 50.
- Marking notifications as read brings them back if it fails, instead of hiding them.
- Connecting another GitHub account clears the previous account's alerts and review requests.
- When GitHub can't be reached while you connect, PRism says so instead of showing an error page.
- PRism goes to the lock screen as soon as it locks, and back to the page you were on when you unlock it. Touch ID waits until PRism is the window in front.
- The window opens at its usual size when you open PRism from a notification.
- Links with underscores in Claude's answers go to the right address.
- The collapsed sidebar no longer shows part of the app's name beside the logo.
- Small badges are the same height everywhere and line up with the text beside them.

## [0.36.0] - 2026-12-22

### Changed

- GitHub labels look the same on a pull request as they do in lists.
- Settings → GitHub only shows how many pull requests await you when there are some, and explains the local code folder once.
- The sidebar fades out at the bottom when there is more to scroll to.

### Fixed

- The lock screen fits in the smallest window, so **Unlock** and **Forgot your PIN?** are always in sight.
- A closed review thread shows a space between the author's name and their comment.
- An open question to Claude no longer shows the question twice.
- Charts next to each other on the Stats page line up.
- The title and **Mark all as read** no longer crowd each other in the notifications panel.

## [0.35.0] - 2026-12-22

### Added

- **Stop Claude** while it is changing code with **Fix with Claude**. Nothing it did so far is kept or pushed.
- PRism tells you on every page when GitHub no longer accepts your token, with a button to reconnect. It used to stop syncing without a word.
- An AI review says when PRism couldn't prepare your local checkout, so you know Claude worked from the diff alone.
- When you scroll down a pull request, its number, title, status and a **Review** button stay at the top of the window.

### Changed

- Lists of pull requests show the ones awaiting your review first. If your list was sorted by **Recently updated**, the previous default, it moves to the new order once; you can switch back and PRism remembers it.
- **Finish your review** starts on **Comment** instead of **Approve**, so you can't approve by accident.
- Unread notifications in the inbox are tinted with your accent colour instead of always being blue.
- A pull request's header is shorter: the buttons to review and to run Claude share one row, and **Snooze** and **Open on GitHub** are icons at the top right.
- Repository cards also show how many pull requests you requested changes on.
- The open pull request is highlighted once in the sidebar, not in both lists.
- The review prompt settings mark the placeholders your prompt uses with a tick.
- Times in the inbox line up on the right; the buttons take their place when you point at a notification.

### Fixed

- A review you submit counts for the commit you were looking at. If someone pushed in the meantime, your approval no longer covers commits you haven't seen.
- AI findings in hidden folders and files, such as `.github/workflows`, keep the dot in their path, so they show in the diff and can be posted on their line.
- When GitHub refuses a comment because its line isn't in the diff, only the comments outside the diff move to the review's message. The others used to move with it.
- AI findings follow their code to its new line when Claude reviews new commits.
- Findings you marked **Not useful** or **Not a blocker** are no longer offered when you submit a review, and **Not a blocker** findings no longer show in the diff.
- The number of pull requests awaiting your review, in the sidebar and on the Dock icon, leaves out repositories you no longer track.
- A pull request opens with a message when GitHub can't return its conversation, instead of an error page.
- The tab you open on a pull request is scrolled into view when the tabs don't all fit, and they now fit in a laptop window.
- **Cancel** and **Submit** stay in sight in a dialog that is taller than the window.
- Repository cards with nothing waiting on you have a border on their left side again.
- Times are rounded the same way everywhere, so a pull request no longer says "2 days ago" in one place and "1 day" in another.

## [0.34.1] - 2026-12-21

### Fixed

- **Post finding to the pull request** no longer spills out of its dialog when the finding is in a file with a long path. The comment box and the buttons ended up partly outside the dialog. The path now wraps onto the next line.
- Other long names with nowhere to break now wrap, or are cut short with "…", where they used to run out of their box:
  - A pull request's title, which could make the whole page scroll sideways.
  - The title of an AI finding, in the list of findings, when you submit a review and in **Fix with Claude**.
  - A branch name in **Fix with Claude** and on a change Claude made, where the **Push to** button could run off the card.
  - A file name in the header of a changed file, which ran under the buttons beside it.
  - A long word in a question for Claude, in the instructions for a fix, in a comment waiting in your review and in a suggested fix.
- In a list of pull requests, long branch names no longer run over the time on the right. They are cut short before the repository and the author are, and are left out when there is too little room to read them.

## [0.34.0] - 2026-12-16

### Changed

- **My pull requests** and each repository's page now start with the list. The five summary cards above it are no longer shown: the status filters under the search box carry the same counts and narrow the list the same way, and a status that no pull request has is left out. What the page lists is explained in a tooltip beside **Last synced**, not in a paragraph above the list.
- A **New commits** filter lists the pull requests that got commits after your review. It appears when there are any.
- In a list of pull requests, the number of open AI findings is plain text beside the severities and says how many are unread. A row that awaits your review keeps its red edge and badge, without the red background.
- The sidebar shows a pull request's title on two lines, so titles that start the same way can be told apart.
- On a pull request, an AI review that is out of date says so above its summary, with a button to run it again. **Re-run AI review** in the header is the filled button only while a review is due: before the first one, or after new commits.
- Review summaries and everything else Claude writes keep a readable line length, however wide the window is.
- The header of a pull request says **Your review was requested** once, with the team it came through and how long ago, in place of a red "you via @team" chip.
- In the AI findings of a pull request:
  - A finding you marked **Not useful** or **Not a blocker** no longer counts as open. It moves under the open findings into a **Dismissed** group, where it can still be read and brought back.
  - A filter that would list nothing is hidden, and the severity filters sit apart from the status filters.
  - A finding nobody has decided on is **Unread** (it was "New"), in violet, so it no longer looks like a Low severity.
  - Code between backticks in a title is shown as code.
  - A file path that is too long keeps its file name and line, and shortens its folders.
- The **Changes** tab of a pull request is now **Claude's changes**, so it isn't mistaken for **Files changed**.
- In a very wide window, such as a full-screen window on a large external monitor, PRism is drawn a little larger, so it reads as well from a monitor's distance as on a laptop. Text, buttons and spacing grow together: by about 6% from 2100 pixels wide and 12% from 2400. A window up to 1920 pixels wide looks as before.

### Fixed

- A pull request could show one number of open AI findings in a list and another on its own page, when some had been dismissed. Both now count the findings that are neither resolved nor dismissed.
- A review summary could point at an earlier finding by a number that appears nowhere in PRism. Claude is now told to name it by its title.
- Times such as "5 minutes ago" stood still between refreshes, so the sidebar and the page could disagree. They now move on together, and catch up as soon as the window is shown again.

## [0.33.0] - 2026-12-15

### Added

- PRism asks when to install a new version once it has downloaded: **Restart now**, or **Later**, and it is installed when you quit. It asks once per version, and the sidebar and Settings → About keep offering the restart after that.
- **Download and install new versions automatically** in Settings → About. It is on, as before. Turn it off and PRism only tells you a new version is out: you start the download yourself with **Download and install**, and PRism asks when to restart once it is ready.
- **Download and install** in Settings → About, for a new version PRism has found but not downloaded yet. The page says while the version is downloading.

### Fixed

- **Check for updates** in Settings → About found a new version but did not start downloading it, so **Restart and install** only appeared after the next six-hourly check or the next time PRism started. It now starts the download straight away.

## [0.32.1] - 2026-12-15

### Fixed

- Clicking a desktop notification now marks it as read under the bell, so you no longer have to clear it yourself once you are in the pull request. It also opens on the tab the notification is about, such as Conversation for a mention or Questions for Claude's answer, the same as opening it from the bell.

## [0.32.0] - 2026-12-15

### Added

- **Restart and install** in Settings → About. Once PRism has downloaded a new version, the page says it is ready to install, and the button closes PRism, installs the version and opens it again, so you no longer have to quit and reopen it yourself. The sidebar shows **Restart to update** while a version is waiting. Quitting still installs it too.

## [0.31.1] - 2026-12-15

### Fixed

- On Windows, PRism 0.30.0 and 0.31.0 could not install new versions by themselves: they downloaded each update and then refused it. Install this version yourself (**Download** in Settings → About), and PRism installs the ones after it. On a Mac, updates were not affected.

## [0.31.0] - 2026-12-15

### Changed

- The install steps in the README now ask you to have your AI review PRism's code before you approve the installer on macOS or Windows. It's never safe to install code that nobody you trust has checked, and that includes PRism.

## [0.30.0] - 2026-12-15

### Added

- PRism installs new versions by itself, on Windows and on a Mac. It downloads an update in the background, when it starts or when it finds one while it's open, and installs it when you quit, so you have the new version the next time you open PRism. Install this version yourself; it takes over from there. On a Mac, macOS still asks you to confirm the first launch of a version you install yourself (see "Install" in the README), but not of the ones PRism installs.

## [0.29.0] - 2026-12-09

### Added

- Review several pull requests with AI at once. Click **Select** above the list on My pull requests or a repository's page, tick the pull requests you want (or a whole repository from its heading when the list is grouped), then click **Review with AI**. PRism shows them in the order Claude will review them, one at a time, and leaves out any that Claude is already reviewing.

## [0.28.1] - 2026-12-07

### Fixed

- PRism 0.28.0 could not be opened on a Mac with Apple Silicon after you downloaded it: macOS said "PRism is damaged and can't be opened". The app is signed again, so macOS asks you to confirm the first launch as it did before 0.28.0 (see "Install" in the README). If you have 0.28.0, download this version instead, or open the copy you have by running `xattr -dr com.apple.quarantine /Applications/PRism.app` in Terminal. Intel Macs and Windows were not affected.

## [0.28.0] - 2026-12-07

### Changed

- PRism now runs on newer versions of everything it is built on, with their security and bug fixes: PHP 8.5, Laravel 13, Inertia 3 and Electron 45, built with Vite 8 and Tailwind CSS 4. It looks and works as it did.
- Two small things look different. Letter pairs such as "fi" are no longer joined into one shape in buttons, tabs and text fields, and "->" stays two characters there, as in the rest of the app. A checkbox you reach with the keyboard shows one focus ring instead of two.

## [0.27.1] - 2026-12-04

### Security

- The app lock now locks after the time you chose when **My pull requests** or a repository's page is left open. Those two pages refreshed themselves in a way that counted as you using the app, so it stayed unlocked for as long as one of them was showing.

## [0.27.0] - 2026-12-04

### Added

- Pull requests awaiting your review say for how long, e.g. **Awaiting your review for 3 days**, counted from when your review was last asked for. Hover it for the date. A pull request's own page says it beside the requested reviewers. It's left out when the pull request is back with you for another reason (GitHub dismissed your review, or you started one and haven't submitted it), since nothing says when that wait began.
- **Sort: Waiting longest** lists the reviews that have waited longest first.

### Changed

- The rows in the pull request lists are calmer and quicker to scan. One coloured badge says where a pull request stands, and the reasons follow as plain text: requested from you, via a team, your review was dismissed, new commits since your review, snoozed. The AI findings and their severities stay together when the line wraps. Passing and running checks are plain text too, so **Checks failing** and **Conflicts** are the badges that stand out. The time, the size of the change and the checks each line up with the line beside them.
- On a narrow window, Settings lists its sections in a row at the top instead of a tall column, so each page's own settings start near the top.
- **My pull requests** and a repository's page fit the search box and both filters on one row at the smallest window size.
- The **Questions** tab shows each thread's lines and more of the question, instead of repeating the file's path that is already above it.
- Dates in tooltips and under the review history chart show the time to the minute, e.g. "2 Dec 2026, 14:03".

### Fixed

- Syncing a repository no longer stops with an internal error when GitHub answers a request with nothing in it, as it can while it is limiting how many requests you make. PRism now reports what GitHub said instead.
- **My pull requests**, a repository's page and the sidebar no longer read every pull request's saved diff, conversation and description just to list it, so they stay quick when you follow many pull requests or large ones.
- Background jobs that failed, such as a sync that ran while you were offline, are now cleared after a week. They used to pile up in PRism's database for good.
- Alerts older than 30 days are now cleared as intended. The clean-up ran once a day at midnight UTC, and only if PRism was open at that moment, so for most people it never ran. It now runs every hour.
- Text and controls that were too faint to read comfortably. In light mode the grey secondary text is a little darker, a switch that is off is now clearly visible in both modes, red buttons and badges have readable text, the sidebar's section labels are darker, and the count on a selected filter is no longer dimmed. The app's standard text colours now meet the WCAG AA contrast level in light and dark mode with every accent.
- `->` in pull request titles and in Claude's answers is shown as typed. The font used to join it into an arrow, which misquoted code.

### Security

- PRism's local server no longer has a route to the folder where it keeps its own private files. Nothing used it, and it needed a signature only PRism could make, but there is no reason for it to exist.
- PRism no longer fetches its font from a font host every time it opens. The font now ships with the app, so it looks the same offline, and the app's pages can no longer load styles or fonts from anywhere but the app itself.


## [0.26.0] - 2026-12-02

### Added

- **Reviews at once**, under Settings → PR review: how many reviews Claude works on at the same time, from 1 to 4. It's 2 unless you change it, so one long review no longer holds up the rest. Questions, reply drafts and Fix with Claude share these runners. More take work straight away; fewer finish what they're doing first.
- A **Stats** page in the sidebar, for the last 7, 30 or 90 days. It shows the pull requests you were asked to review, the reviews you submitted (approved, changes requested, commented) and how long you usually take, with a chart of each per day. For Claude it shows how many reviews it ran, how long it worked, how long a review usually takes, what it cost and how many findings you marked as not useful, per day and per repository. Every chart can be read with the arrow keys or shown as a table.
- **Recently added** in the sidebar, above Recently viewed: the open pull requests you were asked to review, or that were opened, in the last week, newest first, with how long ago.
- Settings → Appearance has a switch for each of the sidebar's lists, **Recently added** and **Recently viewed**, to hide the ones you don't use.
- The sidebar shows what Claude is doing: how many reviews, questions, reply drafts and code changes are running and how many are waiting. Its menu lists what each runner is working on, the free runners and the queue in the order it will start, and opens the pull request on the right tab.
- A queued review says where it is in line (**next in line**, **2nd in line**…), how many runners are busy and how long reviews of that repository usually take. A running review shows how far it is through that time, and says when it's taking longer than usual.
- The **Review history** tab charts how the findings changed from one AI review to the next: the ones still open after each review, new ones on top, and the ones it saw resolved.
- Pull requests in the lists show how many open AI findings they have of each severity, e.g. **1 Critical**, **2 High**.
- My pull requests says when Claude is reviewing: **AI review running** (or queued) above the list, and on each repository when the list is grouped, so you can tell with the group collapsed.
- Settings → PR review shows what the runners are doing right now, under the setting for how many there are.

### Changed

- A queued review says it's waiting for a free review runner.
- **Inbox** and **Settings** moved from the sidebar to icons in the header, next to the notifications bell. The Inbox icon counts what is unread. This leaves the sidebar to your pull requests.
- The lists move smoothly. In the sidebar, a pull request you open glides to the top of Recently viewed instead of jumping there. In My pull requests and on a repository, pull requests fade in when they arrive, fade out when they leave and slide into place when the order changes. Nothing moves if your system asks for reduced motion.
- My pull requests refreshes every ten seconds while Claude is reviewing one of them, so findings show up soon after it finishes.
- What used to say "AI reviews running" in the sidebar now also counts the questions, reply drafts and code changes that share the runners.

### Fixed

- Pull requests in My pull requests and on a repository's page show **AI reviewing…**, **AI review queued** or **AI review failed** again. These badges never appeared.

## [0.25.0] - 2026-11-18

### Added

- Pull requests that are only assigned to you get their own **Assigned to you** state, colour and filter.
- Pull requests you commented on or were @mentioned in now appear in My pull requests, as **You commented** or **Mentioned you**, with a filter for mentions. They don't count as awaiting your review.
- A review you started but haven't submitted, whether comments drafted in PRism or a pending review on GitHub, shows **Review not submitted** and counts as awaiting your review until you submit it.
- Your own pull request's page shows whether reviewers approved it or asked for changes, as the list does.

### Fixed

- With "keep awaiting until I approve or request changes" on, a pull request whose approval was dismissed stays awaiting your review after you comment on it.
- A review requested from a parent team now counts as one for you when you're in one of its child teams.

## [0.24.0] - 2026-11-18

### Added

- Your own pull requests now show in the list when reviewers have approved them or asked for changes. Where the repository doesn't require reviews, PRism goes by each reviewer's latest approval or change request.

## [0.23.1] - 2026-11-18

### Fixed

- A pull request whose approval GitHub dismissed, for example after new commits were pushed, now counts as awaiting your review and says your review was dismissed. It used to drop out of your queue and show as not involving you.

## [0.23.0] - 2026-11-13

### Added

- **Meme reactions**, a switch under Settings → Appearance. Turn it on and approving, requesting changes, commenting or starting Fix with Claude shows a small meme and a coding joke in the corner, such as Brent Rambo's thumbs up, Michael Scott biting his lip or Gandalf's "You shall not pass". It fades away after a few seconds, and clicks go straight through it. It's off by default, and the GIFs load from Giphy.

## [0.22.0] - 2026-11-11

### Added

- **Keep pull requests on My pull requests after a teammate reviews for my team**, a setting under Settings → PR review. When one of your teams is asked to review, GitHub drops the request as soon as any member reviews, and the pull request used to leave the list. With the setting on it stays, marked with the team, and doesn't count as awaiting your review.

## [0.21.0] - 2026-11-10

### Changed

- **Fix with Claude** on a pull request from a fork pushes to the fork, and only when its author lets maintainers edit it. Otherwise pushing and opening a new pull request are turned off, and the dialog says why.
- Changes whose diff is too large to show in full can't be pushed.
- Loosening the app lock now asks for your current PIN: turning it off, changing the PIN, turning on Touch ID, a longer auto-lock, or not locking on launch.
- Developer tools are turned off in the released app.

### Security

- A pull request can no longer run commands on your computer through its own Claude Code settings (`.claude/settings.json`) or its git hooks when you review it, ask about it or fix it with Claude.
- While reviewing, Claude can no longer read or change files outside the pull request's code, fetch from elsewhere, or use `gh` on other repositories or hosts.
- Websites open in your browser can no longer reach PRism's local server and act through it.
- Fixes for a pull request from a fork are no longer pushed to the base repository.
- PRism pushes exactly the changes you approved, and checks it's working on the commit GitHub reports.
- The lock screen no longer shows pull request titles or your GitHub account, and going back after locking no longer shows earlier pages.
- Each run of wrong PINs locks PIN entry for longer, in Settings → Security too, and PIN recovery checks your GitHub account by its id rather than its login.
- Links in pull requests can no longer open inside PRism's window. A middle click opens them in your browser.
- Pages only run scripts that come with PRism.
- Markdown written to be slow to show can no longer freeze the window.
- Tokens no longer appear in error logs, and the programs PRism runs no longer receive its internal secrets.

### Fixed

- A finding can no longer be posted to GitHub twice, for example from two windows.
- A review waiting behind others no longer counts as stuck, so a second review of the same pull request isn't started.
- A push that worked is no longer reported as failed when opening the pull request afterwards fails, and an existing pull request for the branch is reused.
- Worktrees and branches left behind by interrupted fixes are cleaned up every hour.
- Draft replies no longer run Claude in your own checkout.
- A damaged encryption key no longer breaks every page: PRism makes a new one and asks you to reconnect.
- Invalid folder paths, including relative ones, get an error message instead of a server error.

## [0.20.0] - 2026-11-09

### Added

- **Cancel review** on a pull request's AI findings tab stops Claude while it's reviewing or still waiting to start.

### Changed

- **Recently viewed** shows each pull request's number before its repository, so it's never cut off.

### Fixed

- Quitting PRism while Claude was reviewing no longer leaves the pull request showing "Claude is reviewing…" for half an hour. The review is marked as stopped within a few minutes, so you can run it again.
- A pull request whose AI reviews all failed or were cancelled no longer says "Claude found nothing to flag".

## [0.19.0] - 2026-11-09

### Added

- A new setting, **Keep pull requests awaiting my review until I approve or request changes** (Settings → PR review), keeps a pull request in **Awaiting your review** after you only comment on it. Without it, a comment counts as your review, as it does on GitHub.

## [0.18.0] - 2026-11-05

### Added

- When an AI review finds something new, a violet dot marks the pull request in My pull requests, on its repository's page and in **Recently viewed** until you open it.

### Changed

- **Recently viewed** always shows in the sidebar, with a hint while it's empty.

## [0.17.0] - 2026-11-05

### Added

- **Recently viewed** in the sidebar lists the last five pull requests you opened, so you can get back to ones you started reviewing without searching for them again. Clear the list with the × beside it.

## [0.16.0] - 2026-10-28

### Added

- Syntax highlighting in Files changed and in Claude's changes, for over 40 languages in light and dark mode, together with the words that changed within a line.
- See a diff side by side: switch between unified and side by side in the Files changed toolbar. PRism remembers your choice.
- Show the unchanged lines hidden between and after the changes in a file, to read the code around them.
- Add comments to your review instead of posting each one straight away: **Add to review** keeps a comment on lines in PRism, shows it under its lines (where you can edit or remove it) and posts it with your review when you approve, request changes or comment. A banner shows how many are waiting.
- **Suggest a change** in a comment on lines: PRism inserts the selected code as a GitHub suggestion for you to edit, which the author can apply on GitHub.
- Keyboard shortcuts in Files changed: `j`/`k` move between files, `v` marks a file viewed, and `↑`/`↓` select lines in a focused diff (`Shift` to extend), so you can comment or ask Claude without the mouse.
- Merged pull requests show a purple **Merged** badge instead of "Closed", in pull request lists and on the pull request page.
- Give a repository its own AI review prompt: open the repository and choose **Review prompt**. Reviews of its pull requests use it instead of the app-wide prompt, the review dialog shows which prompt will be used, and Settings → PR review lists the repositories that have their own.
- **Forgot your PIN?** on the lock screen: paste a GitHub personal access token for the connected account to remove the PIN and turn the app lock off, then set a new PIN in Settings → Security. The token is only used to check who you are and is never saved.
- Press ⌘K (Ctrl+K on Windows), or click **Search** in the sidebar, to jump to any page, repository or pull request by typing a few words.
- Move through pull request lists with `j` and `k` (or the arrow keys once a row has focus) and press Enter to open one.
- When the sidebar is collapsed to icons, a dot shows when pull requests are awaiting your review or the inbox has unread notifications.
- Settings asks before you leave a page with changes you haven't saved.
- AI findings now show in Files changed under the lines they're about, so you can read them next to the code and mark them read, not useful or not a blocker there. The file list and each file's header show how many findings it has.
- Files changed highlights the words that changed within an edited line, as GitHub does.

### Changed

- The Save button in Settings → Claude stays disabled until you change something, like on the other settings pages.
- Reconnecting GitHub from Settings takes you back to Settings when you're done, instead of through setup again.
- Connecting a different GitHub account clears the previous account's notifications, review requests and comments waiting in a review, so the two accounts' data don't mix.
- Accent colours are easier to read. In light mode, Green, Rose and Orange buttons now have enough contrast for their text; in dark mode, Violet, Rose and Orange do, and their focus rings stand out from the page. The loading bar, links in descriptions and comments, selected lines in a diff, active filters and the selected option in dialogs now take your accent colour too.
- Critical findings have a solid red badge, so they stand out from High ones.
- Claude's review summaries and finding explanations show formatting such as code and bold text, instead of raw Markdown.
- Buttons, links and other controls show a focus ring in your accent colour when you move around with the keyboard.

### Fixed

- The Repositories page keeps its counts and "Synced … ago" times up to date while it's open.
- In a narrow window, pages no longer run off the right-hand edge. The pull request header, file headers and comment threads wrap instead, and the pull request tabs fade at the edge when there are more to scroll to.
- Settings stays highlighted in the sidebar on every settings page, not just GitHub, and the selected settings section is visible in dark mode.
- When all your pull requests had been closed recently, My pull requests and repository pages said "No pull requests match your filters", with a Clear filters button that did nothing. They now say nothing needs you, and offer to show the recently closed ones.
- Switches that are off or unavailable were hard to see in dark mode.
- Dark mode no longer flashes white while a page loads.
- Settings → About no longer says "You're up to date" before PRism has checked for updates.
- Screen readers now announce unread notifications, form errors and failed actions.

### Security

- Tokens, API keys and PINs typed into a form that fails validation are no longer kept in the app's session storage.

## [0.15.0] - 2026-10-23

### Added

- Comment on lines of code in Files changed, not just ask Claude about them. Select a line or a range and press `c` (or click **Comment**) to post a review comment to GitHub on those lines. Review threads from GitHub now also show under the lines they're on, where you can reply to and resolve them. Commenting needs "Allow commenting and replying" turned on in Settings → PR review (it was called "Allow replying to comments").

## [0.14.1] - 2026-10-20

### Fixed

- Repository names on the Repositories page were cut off when the owner's name was long. Each card now shows the repository name in full on its own line, with the owner underneath.

## [0.14.0] - 2026-10-16

### Changed

- PRism now syncs with GitHub as soon as it opens and whenever you switch back to its window, so a pull request you just approved, commented on or opened on github.com shows up within seconds instead of at the next sync, up to five minutes later. The sidebar shows Syncing… while it catches up.

## [0.13.2] - 2026-10-16

### Fixed

- PRism no longer writes an error to its log every minute while everything is working. Since v0.13.0, the once-a-minute check that PRism's server is still running was wrongly logged as a failure.

## [0.13.1] - 2026-10-16

### Fixed

- Files you tick as Viewed on github.com now show as viewed in PRism too, the next time you open a pull request's Files changed tab. Before, PRism only picked them up after new commits were pushed.

## [0.13.0] - 2026-10-16

### Added

- If PRism's background server stops responding, PRism now says so and offers a Restart PRism button, instead of showing a raw error such as "Method Not Allowed". If even the restart can't get through, PRism restarts by itself within a minute, and it notes the restart in its log.

## [0.12.1] - 2026-10-16

### Fixed

- The app lock no longer locks you out while you're using the app. Clicking, typing, scrolling and moving the mouse now count as activity, so reading a long diff or writing a question for Claude doesn't trigger the auto-lock; it only locks once you've been away for the time you chose in Settings → Security.

## [0.12.0] - 2026-10-16

### Changed

- On macOS, desktop notifications now play the Glass sound unless you pick another in Settings → Notifications. Windows keeps its own notification sound.

## [0.11.1] - 2026-10-16

### Fixed

- Entering your PIN on a lock screen that had been open for more than two hours, for example overnight, showed "419 Page expired" and you couldn't get back into the app. The desktop app now keeps you signed in, and if a page ever does expire, PRism reloads it with a message so you can try again.

## [0.11.0] - 2026-10-16

### Changed

- Pull request lists now show which filters are hiding pull requests: each active filter appears next to "Showing … pull requests" (for example "Repository: acme/api"), with a × to remove just that one, and the repository and review request drop-downs are highlighted while they filter the list.

### Fixed

- Your own pull requests no longer count as awaiting your review when your team is asked to review them, so the sidebar badge, the Dock badge and the repository cards match the "Awaiting your review" count on My pull requests.

## [0.10.0] - 2026-10-15

### Added

- A notifications bell at the top of every page lists everything PRism alerted you about in the last 30 days, such as review requests, new pull requests, mentions and finished AI reviews, with a count of the ones you haven't read and Mark all as read. Clicking an alert takes you to where it happened: a finished review opens the pull request's AI findings, a comment or mention opens its conversation, and an answer or Claude's changes open the Questions or Changes tab.

### Changed

- The switches in Settings → Notifications now choose what you get alerts about, and "Show desktop notifications" only controls the pop-ups. With pop-ups off, the alerts you switched on are still listed under the bell.

## [0.9.0] - 2026-10-15

### Changed

- Pull requests that are merged or closed on GitHub now leave your lists within a minute or two, without pressing Sync with GitHub. New activity on any pull request you're involved in, such as comments, new commits or a merge, also shows up as soon as GitHub notifies you, instead of at the next full sync every five minutes.

## [0.8.0] - 2026-10-15

### Added

- Snooze a pull request for a day, three days or a week, from its row in a pull request list or from its page. A snoozed pull request leaves your lists and the "awaiting your review" counts, including the sidebar and Dock badges, until the snooze ends or new commits are pushed to it. Turn on the Snoozed filter to see snoozed pull requests or end a snooze early.

## [0.7.1] - 2026-10-15

### Fixed

- Files changed no longer gets stuck on "Loading the changed files from GitHub…" after you open a file on GitHub or sync with GitHub while looking at a pull request.

## [0.7.0] - 2026-10-15

### Added

- In Files changed, the files-viewed progress (for example "13 of 55 files viewed") stays at the top while you scroll through a large pull request.
- Ticking Viewed on a file now scrolls straight to the next file you haven't viewed, so you can review a pull request file by file without scrolling.

## [0.6.1] - 2026-10-15

### Fixed

- Screen readers now announce what each drop-down is for, such as the repository, review request and sort filters on the pull request list, and clicking a drop-down's label (for example "Sound" in Settings → Notifications) now selects it.

## [0.6.0] - 2026-10-15

### Added

- Choose the sound desktop notifications play in Settings → Notifications, or turn sounds off. On macOS you can pick any of the built-in system sounds; on Windows you can keep the default sound or have none. Send test notification plays your pick before you save it.
- Pick an accent colour (Neutral, Blue, Green, Violet, Rose or Orange) in Settings → Appearance. It colours buttons, switches, focus rings and the selected item in the sidebar, in both light and dark mode.

## [0.5.2] - 2026-10-15

### Fixed

- A pull request you had just approved, or otherwise reviewed, went back to "Awaiting your review" in the pull request list for a few minutes when your review had been requested through a team.

## [0.5.1] - 2026-10-14

### Fixed

- Marking a notification as read in the Inbox failed with "GitHub returned 500".

## [0.5.0] - 2026-10-14

### Changed

- Clicking a review request or other pull request notification, on the desktop or in the Inbox, opens the pull request in PRism instead of the browser, even if it hasn't synced yet or is in a repository you don't track.

## [0.4.0] - 2026-10-14

### Added

- "Recently closed" filter on pull request lists, so you can get back to AI reviews of pull requests closed or merged in the last two weeks.
- Choose which desktop alerts you get in Settings → Notifications: review requests, mentions, activity on your own pull requests, replies where you commented, CI results, new pull requests in your repositories, and finished AI work.
## [0.3.0] - 2026-10-14

### Changed

- Clicking "AI review running" in the sidebar opens the pull request being reviewed, or lists them when several reviews are running.
- Review requests and mentions now alert once per pull request instead of on every later comment or commit. Turn on "Later activity on those pull requests" to get those too.
- A more thorough default AI review prompt: it reads the changed files in full and checks correctness, security, performance, tests and maintainability, with clear severity levels. A prompt you've customised is kept.

### Fixed

- Closed or merged pull requests no longer count as awaiting your review.

- Messages such as "AI review started" no longer pop up again and again while a review is running.

## [0.2.0] - 2026-10-14

### Changed

- Pages load much faster in the desktop app: PHP's code cache (OPcache) is now switched on, and pull request conversations and diffs are saved, so they open instantly until something changes on GitHub. Use "Refresh from GitHub" on the Conversation tab to fetch the latest straight away.
- The app's identifier is now `io.github.rbaskam.prism`. macOS may ask you to allow PRism's notifications again after updating.

### Fixed

- The Apple Silicon (arm64) Mac app opens instead of quitting straight away.
- Desktop notifications for review requests and mentions stopped after the first check.

## [0.1.1] - 2026-10-13

### Fixed

- Updating the app keeps your saved GitHub and Claude connections. Each installation now has its own encryption key that survives updates. If you're coming from 0.1.0, you'll be asked to reconnect GitHub once.

## [0.1.0] - 2026-10-13

### Added

- Desktop app for macOS and Windows built with NativePHP.
- Onboarding: connect GitHub (GitHub CLI login, personal access token or "Sign in with GitHub"), choose repositories, and optionally connect Claude Code.
- "My pull requests" dashboard across every tracked repository, coloured by where each pull request stands for you: red when it awaits your review, green once you approved it.
- Review requests sent to your GitHub teams (for example tech leads) are recognised and labelled "via @org/team".
- Filters, sorting and grouping for pull request lists, plus a page per repository.
- AI reviews with Claude Code using a customisable prompt. Findings are saved, can be marked read, not useful or not a blocker, and re-runs re-check earlier findings instead of repeating them.
- Approve, request changes or comment on pull requests, optionally attaching findings as inline comments.
- Read and reply to review threads and conversation comments, resolve threads, and let Claude draft replies.
- Files changed view with "Viewed" checkboxes kept in sync with github.com.
- Highlight lines in a diff and ask Claude about them, with follow-up questions; answers are saved.
- Settings controlling what the app may write to GitHub (posting findings, replying to comments).
- Inbox of GitHub notifications and desktop alerts for review requests and mentions.
- Organisation repositories are listed even when GitHub leaves them out of your own repository list, with a warning and a direct link when an organisation needs single sign-on authorisation. Warnings can be hidden.
- Point PRism at the folder where you keep your clones to link local checkouts. Reviews and questions then read the code at the pull request's exact commit.
- "Fix with Claude": Claude makes fixes in a separate worktree, you review the diff, then push to the branch or open a new pull request.
- App lock with a PIN, Touch ID on Macs, auto-lock after inactivity and locking on launch.
- Update check against GitHub releases, an About page with the changelog, and a "What's new" note after updating.
- New PRism name and logo.
