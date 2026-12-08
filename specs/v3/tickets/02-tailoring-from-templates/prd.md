# 02: Tailoring from the resume templates

## Behaviour
`ResumeTailoringService::process()` keeps its flow (select variant → tailor → splice Skills → render) and its "never throws" promise. Once the vault path check passes, it builds `new EruNoteResolver($vaultPath)` inside `process()`; there is no container binding. The steps, in order:

1. **Variant summaries.** Each `Resume-{SD,PE,PE2}.md` is read raw. The summary is its `## Summary` section, falling back to `## Goal`, then to `"Resume variant {key}."`.
2. **Core block.** `$resolver->resolve('02-Areas/Career/Resumes/Resume-{variant}.md')`. From the resolved text, take everything from the `### Experience` heading up to (not including) the first `## Related` or `## Open questions` heading, or EOF. Then apply `stripReferenceOnlyBlocks` as before. The existing "expected heading structure not found" warning and fallback stay.
3. **Skills split.** `splitOffSkills` splits at the first line matching `^#{2,3}\s*Skills\b`. Everything from that line to the end of the core block is the spliced block. It is never sent to the LLM and is appended verbatim after the LLM output. For SD that includes `### Certifications and Honors`.
   - Inside the spliced block, a heading line that follows another heading with only blank lines between them is dropped. That removes the redundant `#### Awards` the embed produces under `### Certifications and Honors`.
4. **Trailing-prose trim (SOURCE 1).** This runs on the Experience+Projects part only, **after** the Skills split.
   - An entry is a `####` (or deeper) heading plus every line up to the next heading of level 4 **or higher** (`#`–`####`). So a `### Projects` line always ends the entry before it.
   - Within each entry, every non-blank line after the entry's last top-level bullet (`- ` at column 0) and its continuation lines (indented 2 or more spaces) is dropped.
   - Heading lines are never dropped. Entries with no bullets are left alone. Text before the first `####` in a section is untouched.
   - Example: in PE and PE2, the inline VoyagAR lines (`**Intern**, *DLSU GAME Lab*…` plus one bullet) follow the Anito embed with no heading of their own. They stay inside Anito's entry. Their bullet is the entry's last bullet, so nothing of theirs is dropped. This is accepted for v3: the entry is still truthful, VoyagAR never appears under Projects, so the dedupe is unaffected, and the bold role line tells the LLM it is a separate job.
5. **SOURCE 2 (portfolio context).**
   - **Contact:** `## Contact`, a blank line, then `$resolver->section('02-Areas/Career/Profile.md', 'Contact')`.
   - **Projects:** `02-Areas/Career/Profile-Projects.md` is parsed **raw, never resolved**. A project block is a line `### <Name>` plus every line up to the next line starting `## ` or `### `. A block is kept when `<Name>` appears case-insensitively in the trimmed SOURCE 1 text.
   - Each kept block is re-emitted as `### <Name>`, followed by:
     - every line before its first top-level bullet (the intro);
     - every top-level bullet with its continuation lines;
     - every blank-line-separated paragraph that starts with `Framing:`.
     
     Every other paragraph is dropped, including "Paper-grade numbers".
   - SOURCE 2 is the Contact block, then a blank line, then the kept project blocks in file order, each separated by a blank line. If no project matches, SOURCE 2 is the Contact block only. It never falls back to the whole file.
6. `PORTFOLIO_PATH` becomes `02-Areas/Career/Profile-Projects.md`, and `PROFILE_PATH` `02-Areas/Career/Profile.md` is added.
7. An `EruEmbedException` (or any read failure) lands in the existing `Throwable` catch: logged with the message, and the candidate stays `matched`.

`OllamaResumeTailor`'s prompt is unchanged: it asks for the name and contact line from "SOURCE 2's Contact section".

## Non-goals
Education in the tailored resume, prompt rewording, changes to the variant set, and re-tailoring old candidates.

## Data / state
No schema change. Output paths are unchanged.

## Edge cases
- A template whose resolution throws: the candidate stays `matched`, and a warning with the exception message is logged.
- A short project name that appears inside another entry's text gets included, the same as in v2.
- A resolved template with no `### Experience`: fallback plus warning, as in v2.

## May touch
- `app/Services/ResumeTailoringService.php`
- `tests/Feature/ResumeTailoringServiceTest.php`
- `tests/Feature/ResumeTailoringLiveVaultTest.php` (new): the live harness, `#[Group('live')]`, skipped unless the env var `JAT_LIVE_ERU_VAULT` is set; sqlite in memory via `RefreshDatabase`, `Storage::fake`, `ResumeTailor` and `PdfRenderer` mocked to capture their arguments.
- `tests/Fixtures/eru-vault/**`: rewritten to the new shape. That means `02-Areas/Career/Profile.md`, `Profile-Projects.md` and the template `Resumes/Resume-{SD,PE,PE2}.md` with embeds, plus one fixture template with a broken embed in a separate fixture vault folder if needed. `Project-Portfolio.md` is deleted.

## Must not touch
`app/Services/Eru/**`, `app/Exceptions/EruEmbedException.php`, `app/Console/**`, `OllamaResumeTailor.php`, `.claude/**`, `specs/**`.

## Depends on
01 (`EruNoteResolver` and `EruEmbedException` exist on the base branch).
