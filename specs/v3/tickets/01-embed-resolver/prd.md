# 01: Eru embed resolver

## Behaviour
A new class, `App\Services\Eru\EruNoteResolver`, constructed with a vault root path: `new EruNoteResolver(string $vaultPath)`. It has no container binding. Callers construct it with the path they already hold, so a runtime `config()` change in tests is always honoured.

```php
public function resolve(string $notePath): string                    // whole note, embeds expanded
public function section(string $notePath, string $heading): string   // one section's body (heading line excluded), only that section's own lines scanned and expanded
```

`$notePath` is vault-relative and uses `/` separators. `.md` is appended if missing.

### Code is never scanned
Embed detection and heading search both skip text inside fenced code blocks (lines between ```` ``` ```` or `~~~` fences) and inside inline backtick spans. A line whose only `![[` sits inside backticks is passed through unchanged. Live example: line 9 of `Profile.md` and of `Profile-Projects.md`.

### Embed forms (one per line, the line trimmed, outside code)
The target is `<path>#<Heading>`, optionally followed by `|<alias>`. The alias is ignored.

1. **Full section embed.** The whole line is `![[<target>]]`. It is replaced by the target section: the source heading line, re-levelled, then the section body.
2. **Truncated embed.** The line matches `<Label>: the first <N> bullet(s) of ![[<target>]]`. N is a digit 1–20 or a word `one`…`ten`, case-insensitive, and `bullet` or `bullets` are both accepted. Output is the same as form 1, but the body is cut right after its Nth top-level bullet and that bullet's continuation lines. `<Label>` is dropped. If the section has fewer than N bullets, the whole section is used.
   - A **top-level bullet** is a line starting `- ` at column 0. No other marker counts.
   - Its **continuation lines** are the lines that follow it, up to the first blank line or the first line not indented by 2 or more spaces. Indented sub-bullets count as continuation lines.
3. **Any other line containing `![[` outside code** throws `App\Exceptions\EruEmbedException`. That covers a whole-note embed with no `#`, a `#^block` embed, a mid-sentence embed in some other phrasing, and an image embed. The message names the note path, the 1-based line number and the line text.

Every expanded embed has exactly one blank line before it and one after it in the output, so Markdown never merges an embed's last bullet with the next template line.

### Section extraction
- The section is the **first heading in document order** (any level, `#`–`######`, outside code) whose text equals `<Heading>`, trimmed and case-insensitive.
- Its body runs until the next heading (outside code) of the same or a higher level, or end of file. Leading and trailing blank lines are trimmed from the body.
- A missing file or a missing heading throws `EruEmbedException` naming the target.

### Re-levelling
- An embedded section's heading becomes level L+1. L is the level of the nearest heading above the embed line among the **including text's own lines**, or 0 if there is none. For a nested embed, the including text is the already re-levelled embedded body. Headings produced by an earlier expansion never count, so two sibling embeds under `### Projects` both become `####`. The level is capped at 6.
- Subheadings inside the embedded body shift by the same delta, also capped at 6.
- For nested embeds, the same rule applies inside the expanded body. For example, an embed under an embedded `####` heading becomes `#####`.
- Lines in leading YAML frontmatter are never treated as headings or embeds.

### Nesting
- Embeds inside embedded content are resolved recursively.
- A cycle (A embeds B embeds A) or depth > 5 throws `EruEmbedException`.

### Everything else
Plain wikilinks `[[...]]`, frontmatter and all other lines pass through unchanged. Line endings are normalised to `\n`.

## Command
`php artisan eru:resolve {path} {--section=}` prints the resolved note, or with `--section=` one section's body, to stdout and exits 0. On `EruEmbedException`, or when `ERU_VAULT_PATH` is unset, it prints the message to stderr and exits 1. The vault path comes from `config('services.eru.vault_path')`.

## Non-goals
- Bare-name link resolution (`![[Profile#X]]` without a path).
- Block refs, image and whole-note embeds.
- Rendering Markdown.

## Data / state / UI
No persistence and no UI. Reads only.

## May touch
- `app/Services/Eru/EruNoteResolver.php` (new)
- `app/Exceptions/EruEmbedException.php` (new)
- `app/Console/Commands/EruResolveCommand.php` (new)
- `tests/Unit/EruNoteResolverTest.php`, `tests/Feature/EruResolveCommandTest.php` (new)
- `tests/Fixtures/eru-resolver/**` (new fixture vault)

## Must not touch
`ResumeTailoringService.php`, `OllamaResumeTailor.php`, `.claude/skills/**`, `tests/Fixtures/eru-vault/**`, service providers.

## Depends on
None.
