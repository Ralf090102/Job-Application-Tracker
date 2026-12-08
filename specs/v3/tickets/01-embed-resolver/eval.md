# 01 eval

All checks are **Claude-runs**.

1. `php artisan test --filter=EruNoteResolver` passes, with a test for each of the following:
   - A full section embed of a `####` entry under a `###` template heading comes out as `####` plus the body, ending before the next `####`. The expansion has one blank line before and after it, and the next template line is not glued to the embed's last bullet.
   - "the first two bullets of", "the first 3 bullets of" and "the first one bullet of" keep exactly 2, 3 and 1 bullets. The intro line before the bullets is kept, an indented continuation line of the last kept bullet is kept, and everything after it is gone.
   - N larger than the bullet count returns the whole section.
   - Re-levelling: an embed under `##` turns a source `###` with a `####` child into `###` and `####`. Two sibling embeds under one `###` both come out `####`. A nested embed under an embedded `####` comes out `#####`.
   - A heading match is case-insensitive and takes the first match in document order. A heading inside a code fence is never matched.
   - `![[path#Heading|alias]]` resolves the same as without the alias.
   - A missing heading or file throws `EruEmbedException` naming the target.
   - `![[Note]]`, `![[Note#^abc]]` and `see ![[Note#X]] here` each throw, and the message contains the line number.
   - A line with `![[...]]` only inside backticks, and one inside a fenced block, pass through unchanged.
   - A cycle throws. Three levels of nesting resolve.
   - Frontmatter and plain `[[links]]` pass through unchanged.
2. `php artisan test --filter=EruResolveCommand`: exit 0 and resolved text on a good note; `--section=` prints only that body; exit 1 with the message on a broken embed and on an unset vault path.
3. Against the live vault, with `ERU_VAULT_PATH=/Users/ralfhernandez/GitHub/Eru` set for each command:
   - `php artisan eru:resolve` on each of `Resume-SD.md`, `Resume-PE.md`, `Resume-PE2.md`, `02-Areas/Career/Profile.md` and `02-Areas/Career/Profile-Projects.md` (all under `02-Areas/Career/`) exits 0. Apart from the two notes' backticked line 9, the output has no `![[`.
   - PE2's output has `#### WiQAS` and exactly 3 top-level bullets under `#### Erudition`. SD's `#### JAT` has exactly 2.
4. A deliberately broken variant (the truncation count forced to N+1) makes check 1's truncation test fail. Shown once, then reverted.

**Done when** checks 1–3 pass on the merged tree and check 4 has been shown.
