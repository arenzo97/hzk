---
name: gh
description: HZK GitHub tickets. `/gh <number>` (or "gh #88", "what's #88") summarises a ticket; "pick up #88" summarises it, moves it to In progress and starts planning. `/gh <idea>` creates a ticket as a Gherkin feature with files, tips, tests and a done-when checklist, tagged by area ([Portal], [Admin], [Frontend], …), in Backlog. Use when the user types /gh, names a ticket number, or asks to create, write up, backlog, read or pick up a ticket, issue, feature request or bug.
---

# /gh: HZK tickets

Three modes, picked from what follows `/gh`:

| The user says | Mode |
|---|---|
| a ticket number: `/gh 88`, `/gh #88`, "what's #88" | **Summarise** (read only) |
| "pick up" / "start" / "work on" + a number: `/gh pick up 88` | **Pick up** |
| anything else: an idea, a feature, a bug | **Create** |

Permission: `/gh`, or asking for a ticket, covers only these `gh` writes:
- creating the issue and setting its project status and Estimate, in Create mode;
- moving the ticket to **In progress**, in Pick up mode.

Don't do any other GitHub writes (no PRs, comments, labels, closing or editing tickets) unless asked.

## Fixed details

| What | Value |
|---|---|
| Repo | `arenzo97/hzk` (the old name `arenzo97/jlwc_v2` redirects) |
| Project | "Hezekiah (HZK)", number `3`, owner `arenzo97`, id `PVT_kwHOAb31Cs4A9Wij` |
| Status option ids | Backlog `f75ad846`, Ready `08afe404`, In progress `47fc9ee4`, In review `4cc61d42`, Done `98236657` |

## Summarise a ticket (`/gh 88`)

1. **Fetch it** (bare commands, replace `N`):

   ```
   gh issue view N --repo arenzo97/hzk --json number,title,state,url,body,labels,assignees,comments
   gh project item-list 3 --owner arenzo97 --format json --limit 200 --jq '.items[] | select(.content.number==N) | {status, estimate, size, priority}'
   gh api repos/arenzo97/hzk/issues/N --jq '{parent: .parent_issue_url, subs: .sub_issues_summary}'
   ```

   If it has sub-issues, list them with `gh api repos/arenzo97/hzk/issues/N/sub_issues --jq '.[] | "\(.number) \(.state) \(.title)"'`. If it has a parent, give the parent's number and title.

2. **Summarise it in your own words**, short:
   - the title and link, plus status, story points (Estimate), Size and Priority where set;
   - what it's for: the "As a / I want / So that", in one or two lines;
   - the scenarios, one short line each;
   - where to look and tips, only the ones that matter (older tickets call it `## Files`);
   - parent and sub-issues, and what the comments add (decisions, open questions);
   - **related work in the repo:** a quick `git log --oneline --all --grep="#N"` and `git branch -a --list "*N*"`, plus plans in `docs/plans/` that mention it, so the user knows if it's already started.

3. **Point out gaps** in one or two lines, if any: no Done when, a scenario with no clear Then, or a size that looks wrong. Don't edit the ticket.

## Pick up a ticket (`/gh pick up 88`)

1. **Summarise it**, as above.
2. **Move it to In progress** (status option id `47fc9ee4`) with the `item-edit` command from Create step 4, unless it's already there. Check that the output shows `"name":"In progress"`.
3. **Branch:** suggest `hzk-N-<short-slug>` from the title, e.g. `hzk-88-share-agenda`. Create it from an up-to-date `main` only if the user asked for a branch; otherwise give the command:

   ```
   git switch main
   git pull --ff-only
   git switch -c hzk-N-<slug>
   ```

4. **Story points:** if it has none, suggest a number from the scale below with a one-line reason. If it has some, say whether the ticket still looks that size. Don't set the Estimate unless the user agrees.
5. **Start planning:** go into brainstorming with the ticket as the spec (the Gherkin is the starting point; confirm it, don't re-ask what it answers).

## Create a ticket (`/gh <idea>`)

Write the user's idea up as a ticket in the house style, create it on GitHub, and put it in the **Hezekiah (HZK)** project with status **Backlog**.

## Title

`[Area] Short description, in sentence case`, e.g. `[Portal] Share the agenda for chosen dates`.

The area is where the change lands:

| Tag | Where |
|---|---|
| `[Portal]` | the members' portal panel (`backend/app/Filament/Portal`, `Livewire/Portal`, `app/Portal`) |
| `[Admin]` | the Filament admin panel (`backend/app/Filament/Resources`, admin pages, Shield roles) |
| `[Frontend]` | the Astro website (`frontend/`) |
| `[API]` | the public API the website reads (`backend/routes/api.php`, API controllers and resources) |
| `[Queue]` | jobs, mail, notifications and the scheduler |
| `[Maintenance]` | upgrades, infra, Docker, CI, docs, refactors, security clean-up |

- If it really touches two areas, use both, main one first: `[Portal] [Admin] Calendar delete scopes`. Never more than two. If it's three or more, it probably wants splitting into sub-issues.
- Bugs get the area tag too, with a title describing what goes wrong: `[Admin] Renaming the super_admin role removes super admin access`.

## Story points (optional)

Story points say how much work is expected, so whoever picks the ticket up (a developer or an agent) builds to that size and doesn't overcomplicate it. They're **optional**:
- Add them only when the user gives a number, or asks you to suggest one (then suggest one with a one-line reason and let them confirm).
- Otherwise leave them out; they're discussed when the ticket is picked up.

Scale (Fibonacci):

| Points | Means |
|---|---|
| 1 | A tweak: one file, copy or config, a test or two. |
| 2 | Small: one area, a few files, follows an existing pattern closely. |
| 3 | A typical slice: a few files and tests, maybe one new component or method. |
| 5 | A feature across layers (migration, service and UI), with a short plan. |
| 8 | Big: several tasks and a written plan. Look for a split first. |
| 13 | Too big for one ticket: split it into sub-issues instead. |

When set, the points go in two places:
- the **Estimate** field on the project (step 5), so the board can sort and sum them;
- a line at the top of the body, so anyone reading the issue sees it: `**Story points:** 3: <one line on what keeps it that size, e.g. "reuses PublicShares; no new UI patterns">`.

## Body

Plain markdown. The Gherkin goes inside a fenced `gherkin` block (2-space indents inside it).

````
**Story points:** <n>: <what keeps it that size>   (only when points were given; otherwise leave this line out)

## Description
```gherkin
Feature: <short feature name>
  As a <role, e.g. Portal Admin, section member, admin, visitor>
  I want <capability>
  So that <benefit>

  Background:
    Given <shared setup, if several scenarios need it>

  Scenario: <happy path>
    Given <concrete state, using example teams like "Music" and "Media" and real-looking dates>
    When <action, naming the actual buttons or menus, e.g. the calendar's "⋯" menu>
    Then <visible outcome>
    And <more outcome>

  Scenario: <permissions: who can and can't>
  Scenario: <privacy: what is never shown or sent>
  Scenario: <edge case or undo, e.g. revoke or delete>
```

## Where to look
- <area>: <what lives there and why it matters to this ticket, e.g. "the public share pages: how links are resolved and rendered (`app/Portal/Shares`, `ShareController`)">
- <a similar feature already built that's worth learning from, and what to learn from it>

## Tips
- <the existing class, method or Filament/Laravel feature that does most of the work>
- <a gotcha or limit, e.g. rate limits, "don't change the backend in this issue">

## Tests (TDD: write the test first)
<where the tests go, one test per scenario>
Run them with: `docker compose exec -T backend php artisan test --filter=<Name>`

## Done when
- [ ] Every scenario has a passing Pest test
- [ ] Full test suite passes in Docker
- [ ] <anything specific, e.g. `npm run build` and `npx astro check` pass for [Frontend]>
````

Rules:
- Use concrete examples rather than placeholders.
- Keep to the portal rules: account-less people are never notified; only published rota data is shown; modules are private unless shared.
- `## Where to look` points at **areas**, not a change list. Name the parts of the system involved (a folder, a service, a feature that works the same way) and why each matters, so the reader explores the whole picture and makes their own design. Don't say which files to edit or what to change in them; that's for the plan when the ticket is picked up. Paths and class names are fine as signposts, and they must be real: check them first.
- Keep `## Tips` to constraints and gotchas (security rules, limits, what's out of scope), not implementation steps.
- For `[Frontend]`, the tests line is `npm run build` and `npx astro check` (plus a manual check) instead of Pest.
- **Bugs:** the `gherkin` block holds `Feature: <area> bug`, with a "Steps to reproduce" scenario (Given/When) and an "Expected" Then. Put the cause and fix ideas under `## Tips`.
- **A quick feasibility ticket** (nothing built): say so in `## Tips` ("feasibility check, <date>, nothing built"), and list the options there in order of effort.
- Related tickets go at the end of `## Tips`: `Related: #81 (how it differs)`.

## Steps

1. **Understand the ask.** Look around the code it touches so `## Where to look` and `## Tips` point at the right areas. Don't build anything or design the solution.
2. **Write the body** to a file in the job tmp dir (or the scratchpad), in the format above.
3. **Create the issue** (bare commands, no `#` comments):

   ```
   gh issue create --repo arenzo97/hzk --title "<title>" --body-file <file> --project "Hezekiah (HZK)"
   ```

4. **Set the status to Backlog.** `--project` leaves the status empty, so set it afterwards (replace `N` with the new issue number):

   ```
   ITEM=$(gh project item-list 3 --owner arenzo97 --format json --limit 200 --jq '.items[] | select(.content.number==N) | .id')
   FIELD=$(gh project field-list 3 --owner arenzo97 --format json --jq '.fields[] | select(.name=="Status") | .id')
   gh project item-edit --project-id PVT_kwHOAb31Cs4A9Wij --id "$ITEM" --field-id "$FIELD" --single-select-option-id f75ad846
   gh issue view N --repo arenzo97/hzk --json projectItems
   ```

   Check that the output shows `"name":"Backlog"`.

5. **Set the story points** (only if the ticket has them), using the same `ITEM`:

   ```
   EST=$(gh project field-list 3 --owner arenzo97 --format json --jq '.fields[] | select(.name=="Estimate") | .id')
   gh project item-edit --project-id PVT_kwHOAb31Cs4A9Wij --id "$ITEM" --field-id "$EST" --number <points>
   ```

6. **Report:** give the issue number and link, list the scenarios in one short line each, and confirm the status is Backlog (and the points, if set).

Examples of good tickets: #76 (`[Admin]`, Pest tests) and #74 (`[Frontend]`, build checks).
