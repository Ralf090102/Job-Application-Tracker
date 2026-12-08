---
version: v3
status: building
build: orchestrated
---

# v3: repoint JAT to Eru's new Career layout

## Goal
Make resume tailoring and the review queue work again against Eru's Career notes as they were restructured on 2026-12-05. `Profile.md` is now the single source of facts, `Profile-Projects.md` holds the project write-ups, `Resume-*.md` are templates built from `![[note#Heading]]` embeds, and the job-hunt notes moved to `04-Archive/Areas/Career/`.

## Context (what broke)
- `ResumeTailoringService` reads `02-Areas/Career/Project-Portfolio.md`. That note no longer exists, so every tailoring run throws and the candidate stays at `matched`.
- Resume notes are now templates. Read raw, they hand the LLM `![[...]]` lines instead of resume content. Their summary section is `## Summary` (it used to be `## Goal`), and Skills sits at `###`, which the old `##`-only regexes miss.
- `jat-review-queue` reads and writes `02-Areas/Career/Job-Applications.md` and `02-Areas/Career/Screening-QA-Bank.md`, which are now under `04-Archive/Areas/Career/`. Its Step 2 "base variant" diff reads the raw template.

## In scope
1. **Embed resolver** (`01`): a deterministic Obsidian embed expander for vault notes, plus `php artisan eru:resolve <path>`.
2. **Tailoring from templates** (`02`): `ResumeTailoringService` resolves the variant template, takes Contact from `Profile.md`, and uses `Profile-Projects.md` as the portfolio (SOURCE 2).
3. **Review-queue Eru paths** (`03`): the two skills point at the archived notes and at `eru:resolve` for the base variant. The stale facts in the archived QA bank that the review queue would send to employers get fixed.
4. **Smoke run** (`04`): the resolver and tailoring run against the real vault.

## Non-goals
- No new resume sections in the tailored output (Education stays out, as in v2). Backlogged.
- No change to the LLM prompts beyond what the new source shape forces.
- No moving the job-hunt notes out of the archive. The Career area archived them on purpose (employed at Tuncarp). JAT reads and writes them where they now live.
- No general Obsidian renderer: whole-note embeds, block embeds (`#^id`), image embeds and bare-name link resolution are out. The resolver fails loudly on them.

## Decisions
- 2026-12-08: An unsupported or broken embed raises an exception. The tailoring run then fails and the candidate stays at `matched`, with a log line. Why: a half-resolved template reaching the LLM is how fabricated resumes happened before. Beat: leaving the `![[...]]` line in place.
- 2026-12-08: An embedded section keeps its heading, re-levelled one deeper than the template heading it sits under. Why: entries stay delimited by `####` headings, which `dedupeExperienceAgainstProjects` and the prompt rely on. Beat: emitting the body only.
- 2026-12-08: Prose that trails an entry's bullet list is resume-policy material, handled in `02` rather than in the resolver. Examples: Profile-Projects' "Paper-grade numbers" paragraph, "Framing:" lines, and GGCN's team detail. SOURCE 1 drops all trailing prose. SOURCE 2 keeps only `Framing:` paragraphs. Why: the Career rule says not to mix WiQAS's paper-grade numbers into a resume. Beat: passing whole sections.
- 2026-12-08: Job-hunt notes are read and written in `04-Archive/Areas/Career/`. Beat: moving them back to `02-Areas/Career/`.
- 2026-12-08: QA-bank answers made stale by the Tuncarp job (years of experience, start availability) are marked "ask live" instead of rewritten. Why: a new answer to an employer is the user's to give (non-fabrication). Beat: writing new answers.
- 2026-12-08: Signed off in one pass at the user's request ("attempt to oneshot"), without grilling rounds; the scope came from Eru's JAT/Career objectives and a spec critic (16 findings, all applied).

## Waves
- Wave 1: `01`
- Wave 2: `02`, `03` (disjoint files; both consume `01`'s interface, which is fixed once wave 1 merges)
- Wave 3: `04`

## Environment
On the Mac, PHP is `php@8.4` from Homebrew (`/opt/homebrew/opt/php@8.4/bin`). The plain `php` formula is 8.6, which the lock file rejects. Baseline before v3: 68/69 passing; the one failure is the known unmocked-Ollama flake.
The Mac has PHP 8.4 + Composer (installed 2026-12-08 for this build). It has no Ollama, Proteus or Docker, so the live LLM tailoring and PDF render in `04` are User-checks on the Windows machine.

## Amendments
- 2026-12-08: JAT is Windows-only from now on (user's decision after a council review). The Mac used for this build is the Tuncarp work laptop: its PHP/Composer were uninstalled and its clone is being deleted. The remaining 04 User-checks, the merge, `/bug-sweep` and the close all happen on Windows.
- 2026-12-08 (01): re-levelling counts only the including text's own headings, not headings from earlier expansions. The spec's "output so far" wording would have nested sibling embeds.
