# 03: Review-queue Eru paths

Two parts. The **skills part** goes to a builder. The **vault part** is board row `03-vault`, which the coordinator does through the `eru` MCP, because a worktree builder must not write the vault.

## Skills part

### `.claude/skills/jat-review-queue/SKILL.md`
- Add a **Paths** block next to Prerequisites. It is the only place the skill names Eru note paths:
  - Applications log: `04-Archive/Areas/Career/Job-Applications.md`
  - Screening answers: `04-Archive/Areas/Career/Screening-QA-Bank.md`
  - Resume templates: `02-Areas/Career/Resumes/Resume-{variant}.md`. These are always read resolved, with `php artisan eru:resolve 02-Areas/Career/Resumes/Resume-{variant}.md`, never raw.
- Steps 2, 4, 5 and 8 refer to those paths by their Paths-block name. Eru reads and writes use `eru` MCP tools with vault-relative paths. No `{ERU_VAULT_PATH}/...` filesystem path remains anywhere in the skill.
- Step 2 changes its base-variant diff: it compares the tailored Markdown against the resolved template's Experience, Projects and Skills, and notes that the tailored resume deliberately omits Header and Education. If `eru:resolve` exits 1, Step 2 reports the error, shows the raw template instead and flags it as unresolved.
- The description frontmatter now says the applications log is in Eru's archive.
- Nothing else changes: autonomy boundaries, pacing, API calls.

### `.claude/skills/jat-auto-apply/SKILL.md`
Preflight gains one check, in the style of the existing checks:
- `php artisan eru:resolve 02-Areas/Career/Resumes/Resume-SD.md`, and the same for PE and PE2, each exits 0;
- `eru` `read_note` succeeds on both archive paths.

A failure stops the preflight and names the failing path.

### `.env.example`
A comment saying `ERU_VAULT_PATH` is the vault root on the current machine (for example `D:/GitHub/Eru` or `/Users/<you>/GitHub/Eru`).

## Vault part (`03-vault`, coordinator)
This part is limited to facts the review queue would auto-fill to a real employer. In the archived `Screening-QA-Bank.md`:
- **Years of experience / seniority framing:** the answer says "fresh graduate", which has been stale since 2026-11-30 (employed at Tuncarp). Mark the entry `**Stale since 2026-11-30 (employed at Tuncarp): no confident match, ask live.**` and keep the old text as history.
- **Availability / graduation timing:** replace "expected graduation October 2026" with the confirmed fact "graduated BS CS-ST, De La Salle University, 2026-12-02" (from `Profile.md`). Mark the start-availability part stale (ask live), since employment now changes the answer.
- **"Do you have experience with…" answer body**, which names `Project-Portfolio.md`: repoint it to `[[02-Areas/Career/Profile-Projects|Profile-Projects]]`.
- **The "Sourced from" lines** naming `CV-Master` or `Project-Portfolio`: repoint them to `[[02-Areas/Career/Profile|Profile]]`.
- **Related links** to `02-Areas/Career/Job-Applications` and `02-Areas/Career/Project-Portfolio`: repoint them to the archive path and to Profile-Projects.
- **"Notice period / current employment status"** stays empty: it fills only on a live question.

In the archived `Job-Applications.md`, the Related links to `Project-Portfolio`, `02-Areas/Career/README` and `Screening-QA-Bank` are repointed to Profile-Projects, Career and the archive path.

## Non-goals
No change to the API, the cap, the autonomy rules or Indeed handling. No un-archiving. No new QA answers.

## May touch (builder)
`.claude/skills/jat-review-queue/SKILL.md`, `.claude/skills/jat-auto-apply/SKILL.md`, `.env.example`.

## Must not touch
`app/**`, `tests/**`, `specs/**`, the Eru vault.

## Depends on
01 (the `eru:resolve` command name and its exit codes).
