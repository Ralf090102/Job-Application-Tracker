# 03 eval

1. **Claude-runs:** `grep -rnE "02-Areas/Career/(Job-Applications|Screening-QA-Bank|Project-Portfolio)|\{ERU_VAULT_PATH\}/0[0-9]-" .claude/` prints nothing (exit 1).
2. **Claude-runs:** `grep -c "php artisan eru:resolve 02-Areas/Career/Resumes/Resume-" .claude/skills/jat-review-queue/SKILL.md .claude/skills/jat-auto-apply/SKILL.md` reports at least 1 for each file.
3. **Claude-runs:** every vault path named in the two skills exists in the live vault.
   - A script extracts each `0\d-[^` ]+\.md` path from both skills, expanding `{variant}` to SD, PE and PE2, and runs `test -f /Users/ralfhernandez/GitHub/Eru/<path>` on each. Every path prints OK.
   - Shown failing once on a deliberately misspelled path.
4. **Claude-runs (03-vault):** `read_note` on the archived QA bank shows:
   - no "October 2026";
   - no `Project-Portfolio`;
   - no `CV-Master` in a "Sourced from" line;
   - the Years-of-experience entry marked stale, so it asks live.
   
   `read_note` on the archived `Job-Applications.md` shows no `Project-Portfolio` and no `02-Areas/Career/README` link.
5. **Claude-runs:** run the new preflight check's commands on the Mac: the three `eru:resolve` calls exit 0, and `read_note` succeeds on both archive paths.
6. **User-checks:** the next real `/jat-auto-apply` run on Windows passes preflight. On a real submit, the row lands in the archived `Job-Applications.md`.

**Done when** 1–5 pass; 6 goes on the user checklist.
