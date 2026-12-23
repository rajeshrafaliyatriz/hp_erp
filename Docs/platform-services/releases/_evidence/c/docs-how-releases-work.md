Release notes for the product, one numbered version at a time. Each release lists what changed, one line per change, and can carry documentation pages.

# Who can publish

Only platform owners can write, schedule, publish, withdraw or delete a release. Everyone who is signed in can read the published and upcoming ones.

# The four states

| State | What it means | Who sees it |
|---|---|---|
| Draft | Being written, never shown to readers | Platform owners |
| Upcoming | Planned, with a release date | Everyone signed in |
| Published | Released to readers | Everyone signed in |
| Withdrawn | Taken back with a reason, hidden until restored | Platform owners |

- A draft can become Upcoming or Published. An upcoming release can go back to Draft or on to Published.
- A published release can be withdrawn, and a withdrawn one can be published again.
- Only a draft can be deleted.

# How versions are numbered

A version has three numbers, `MAJOR.MINOR.PATCH`, for example `1.4.2`. Digits only, no leading zeros, no suffix such as `-rc.1`.

Versions are compared as numbers, not as text, so `1.10.0` is newer than `1.9.0`. The current version is the highest published one. An upcoming or withdrawn release is never current.

# Reading a release

1. Press the nine-grid button in the top bar, then choose Platform services, Setup and configuration, Releases.
2. Pick a version in the list. Upcoming releases come first, then published ones, newest first.
3. Release notes shows the changes grouped as New feature, Improvement, Fix, Security, Deprecated and Removed.
4. Version docs shows the documentation pages of that release.

Filter the notes by module and by type. The search button (or Ctrl+K, or `/`) finds lines and pages.

> You only see lines and pages for modules you can open. A change that belongs to no module is shown to everyone.

# Action for administrators

A line can carry an Action for administrators: something an administrator has to do after the change, such as granting a right in Roles and permissions. It appears under the line, starting with "Administrators:", and the release shows how many there are.

# Writing a release

Platform owners see a New release button. A new release starts as a draft, and the version box suggests the next patch, minor or major number.

- **Details** hold the version, title, summary and date.
- **Changes** hold one row per change: type of change, module, title, detail, action for administrators and pull request numbers. Only platform owners see the pull request numbers.
- **Docs** hold the pages, written in simple markdown. When you create a release, Copy docs from copies the pages of an earlier one.

Schedule needs a release date and Withdraw needs a reason. Each status change asks you to confirm first. If someone else saved first, you see "Someone else changed this release. Reload it and try again".
