---
name: pr
description: Fill in the repo's PR template from the current branch's changes and open (or update) a GitHub pull request. Use when the user types /pr or asks to write up / open a PR.
---

# /pr — write up the current branch as a pull request

Fill in `pull_request_template.md` (repo root) based on what actually changed on this branch, then open the PR with `gh`.

## Steps

1. **Gather the changes** (run each as a separate bare command, no `#` comments):
   - `git branch --show-current`
   - `git fetch origin main`
   - `git log --oneline origin/main..HEAD`
   - `git diff --stat origin/main...HEAD`
   - `git diff origin/main...HEAD`
   - `git status --short` — if there are uncommitted changes, tell the user they won't be in the PR. Do **not** commit them; the user handles all commits.
   - `gh pr view --json number,url,title,body` — check whether a PR already exists for this branch.

2. **Read the template** at `pull_request_template.md` (repo root) and keep its sections in order: Description, Type of change, Testing, Checklist.

3. **Fill each section from the diff**:
   - **Description** — 2–5 sentences or short bullets: what changed and why, grouped by area (backend / frontend / infra / docs). Mention new routes, migrations, models, pages or config. Reference the ticket ID if the branch name has one (e.g. `HZK-5-collection-page-type` → `HZK-5`).
   - **Type of change** — tick (`[x]`) every box that applies: Bug fix, New feature, Refactor. Infer from commit prefixes (`fix:`, `feat:`, `refactor:`) and the diff.
   - **Testing** — list only what was actually run or can be verified, plus suggested manual checks for the changed areas. If nothing was run, say so and give the commands to run. Write `N/A` if truly not applicable (e.g. docs only).
   - **Checklist** — tick only items you verified (e.g. you ran the tests and they passed, or you checked the diff for secrets). Leave the rest unticked; don't delete any. Items that clearly don't apply may be struck through with `~~ ~~` plus a short "N/A".

4. **Title** — `<TICKET>: <concise summary>` if there's a ticket ID, otherwise a conventional summary like `feat: add collection pages`.

5. **Write the filled body to `pr.md` in the repo root** (overwrite it; it is gitignored), show the user the title and body, and ask for confirmation before creating anything on GitHub. The user may edit `pr.md` directly before confirming.

6. **Create or update the PR** from `pr.md` (re-read it first in case the user edited it):
   - No PR yet: if the branch isn't pushed, ask before running `git push -u origin HEAD`; then `gh pr create --base main --title "<title>" --body-file pr.md`. Add `--draft` if the user asks.
   - PR exists: `gh pr edit <number> --title "<title>" --body-file pr.md`.
   - End the PR body with:
     `🤖 Generated with [Claude Code](https://claude.com/claude-code)`

7. Report the PR URL.

## Rules

- Never commit, amend, force-push, or merge.
- Never push to `main`.
- Don't invent testing that didn't happen.
- Keep the body concise — a reviewer should grasp it in under a minute.
