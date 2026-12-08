<?php

namespace Tests\Unit;

use App\Exceptions\EruEmbedException;
use App\Services\Eru\EruNoteResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spec: specs/v3/tickets/01-embed-resolver/prd.md. Each test builds a
 * throwaway vault in a temp dir, so the cases stay readable next to their
 * assertions.
 */
class EruNoteResolverTest extends TestCase
{
    private string $vault;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vault = sys_get_temp_dir().'/eru-resolver-'.bin2hex(random_bytes(6));
        mkdir($this->vault);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->vault, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->vault);
        parent::tearDown();
    }

    private function note(string $path, string $content): void
    {
        $full = $this->vault.'/'.$path;
        @mkdir(dirname($full), 0777, true);
        file_put_contents($full, $content);
    }

    private function resolver(): EruNoteResolver
    {
        return new EruNoteResolver($this->vault);
    }

    private function profile(): void
    {
        $this->note('Career/Profile.md', <<<'MD'
            # Profile

            ### Experience

            #### Anito
            **Research Assistant**, *Lab* (2025)
            - Built a benchmark.
            - Implemented loading.

            #### GGCN
            **Web Dev**, two sites
            - Contributed full-stack.
            - Built attendance.

            GGCN: team detail paragraph.

            ### Skills
            - Python
            MD);
    }

    private function projects(): void
    {
        $this->note('Career/Projects.md', <<<'MD'
            # Projects

            ### Erudition
            *MCP server.* Python.
            - One.
            - Two, which wraps
              onto a continuation line.
            - Three.
            - Four.

            Framing: infrastructure.

            ### WiQAS
            *Thesis.*
            - Alpha.
            MD);
    }

    public function test_full_section_embed_relevels_under_template_heading_with_blank_lines_around(): void
    {
        $this->profile();
        $this->note('Tpl.md', "### Experience\n![[Career/Profile#Anito]]\n**Intern**, *Lab*, VoyagAR\n- Developed AR.\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertSame(
            "### Experience\n\n#### Anito\n**Research Assistant**, *Lab* (2025)\n- Built a benchmark.\n- Implemented loading.\n\n**Intern**, *Lab*, VoyagAR\n- Developed AR.\n",
            $out,
        );
    }

    public function test_section_body_stops_at_next_same_level_heading(): void
    {
        $this->profile();
        $this->note('Tpl.md', "### Experience\n![[Career/Profile#Anito]]\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertStringNotContainsString('GGCN', $out);
        $this->assertStringNotContainsString('Python', $out);
    }

    public static function truncations(): array
    {
        return [
            'word two' => ['the first two bullets of', ['One.', 'Two, which wraps'], ['Three.']],
            'digit 3' => ['the first 3 bullets of', ['One.', 'Two, which wraps', 'Three.'], ['Four.']],
            'singular one' => ['the first one bullet of', ['One.'], ['Two, which wraps']],
        ];
    }

    #[DataProvider('truncations')]
    public function test_truncated_embed_keeps_exactly_n_bullets(string $phrase, array $kept, array $gone): void
    {
        $this->projects();
        $this->note('Tpl.md', "### Projects\nErudition: {$phrase} ![[Career/Projects#Erudition]]\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertStringContainsString("#### Erudition\n*MCP server.* Python.", $out);
        $this->assertStringNotContainsString('Erudition: the first', $out);
        $this->assertSame(count($kept), preg_match_all('/^- /m', $out));
        foreach ($kept as $k) {
            $this->assertStringContainsString($k, $out);
        }
        foreach ($gone as $g) {
            $this->assertStringNotContainsString($g, $out);
        }
        $this->assertStringNotContainsString('Framing', $out);
    }

    public function test_truncation_keeps_the_last_bullets_continuation_line(): void
    {
        $this->projects();
        $this->note('Tpl.md', "### Projects\nErudition: the first two bullets of ![[Career/Projects#Erudition]]\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertStringContainsString("- Two, which wraps\n  onto a continuation line.\n", $out);
    }

    public function test_truncation_larger_than_bullet_count_returns_whole_section(): void
    {
        $this->projects();
        $this->note('Tpl.md', "### Projects\nWiQAS: the first 5 bullets of ![[Career/Projects#WiQAS]]\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertStringContainsString("#### WiQAS\n*Thesis.*\n- Alpha.", $out);
    }

    public function test_relevels_child_headings_by_the_same_delta(): void
    {
        $this->note('Src.md', "# Src\n\n### Parent\nintro\n\n#### Child\nchild body\n\n### Next\nnope\n");
        $this->note('Tpl.md', "## Top\n![[Src#Parent]]\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertStringContainsString("### Parent\nintro\n\n#### Child\nchild body", $out);
        $this->assertStringNotContainsString('nope', $out);
    }

    public function test_sibling_embeds_get_the_same_level(): void
    {
        $this->projects();
        $this->note('Tpl.md', "### Projects\n![[Career/Projects#WiQAS]]\n![[Career/Projects#Erudition]]\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertStringContainsString("#### WiQAS\n", $out);
        $this->assertStringContainsString("#### Erudition\n", $out);
        $this->assertStringNotContainsString('#####', $out);
    }

    public function test_three_levels_of_nesting_resolve_with_nested_levels(): void
    {
        $this->note('C.md', "### Leaf\nleaf text\n");
        $this->note('B.md', "### Mid\nmid text\n![[C#Leaf]]\n");
        $this->note('A.md', "### Top\ntop text\n![[B#Mid]]\n");
        $this->note('Tpl.md', "### Root\n![[A#Top]]\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertStringContainsString("#### Top\ntop text\n\n##### Mid\nmid text\n\n###### Leaf\nleaf text", $out);
    }

    public function test_heading_match_is_case_insensitive_first_in_document_order_and_skips_fences(): void
    {
        $this->note('Src.md', "```\n### Target\nfenced\n```\n\n### TARGET\nfirst\n\n### target\nsecond\n");
        $this->note('Tpl.md', "## X\n![[Src#target]]\n");

        $out = $this->resolver()->resolve('Tpl.md');

        $this->assertStringContainsString("### TARGET\nfirst", $out);
        $this->assertStringNotContainsString('second', $out);
        $this->assertStringNotContainsString('fenced', $out);
    }

    public function test_alias_is_ignored(): void
    {
        $this->profile();
        $this->note('Tpl.md', "### Experience\n![[Career/Profile#Anito|the lab job]]\n");

        $this->assertStringContainsString('#### Anito', $this->resolver()->resolve('Tpl.md'));
    }

    public function test_missing_file_throws_naming_the_target(): void
    {
        $this->note('Tpl.md', "## X\n![[Nope/Missing#Head]]\n");

        $this->expectException(EruEmbedException::class);
        $this->expectExceptionMessage('Nope/Missing');
        $this->resolver()->resolve('Tpl.md');
    }

    public function test_missing_heading_throws_naming_the_target(): void
    {
        $this->profile();
        $this->note('Tpl.md', "## X\n![[Career/Profile#Nonexistent]]\n");

        $this->expectException(EruEmbedException::class);
        $this->expectExceptionMessage('Nonexistent');
        $this->resolver()->resolve('Tpl.md');
    }

    public static function unsupportedEmbeds(): array
    {
        return [
            'whole note' => ['![[Career/Profile]]'],
            'block ref' => ['![[Career/Profile#^abc123]]'],
            'mid sentence' => ['see ![[Career/Profile#Anito]] here'],
            'image' => ['![[diagram.png]]'],
        ];
    }

    #[DataProvider('unsupportedEmbeds')]
    public function test_unsupported_embed_throws_with_line_number(string $line): void
    {
        $this->profile();
        $this->note('Tpl.md', "# T\n\n{$line}\n");

        try {
            $this->resolver()->resolve('Tpl.md');
            $this->fail('Expected EruEmbedException');
        } catch (EruEmbedException $e) {
            $this->assertStringContainsString('Tpl.md', $e->getMessage());
            $this->assertStringContainsString('line 3', $e->getMessage());
        }
    }

    public function test_embeds_inside_code_pass_through_unchanged(): void
    {
        $content = "# T\n\nTemplates embed entries (`![[Profile#Entry]]`) here.\n\n```\n![[Career/Profile#Anito]]\n```\n";
        $this->note('Tpl.md', $content);

        $this->assertSame($content, $this->resolver()->resolve('Tpl.md'));
    }

    public function test_cycle_throws(): void
    {
        $this->note('A.md', "### S\n![[B#T]]\n");
        $this->note('B.md', "### T\n![[A#S]]\n");
        $this->note('Tpl.md', "## X\n![[A#S]]\n");

        $this->expectException(EruEmbedException::class);
        $this->expectExceptionMessageMatches('/cycle/i');
        $this->resolver()->resolve('Tpl.md');
    }

    public function test_frontmatter_and_plain_links_pass_through(): void
    {
        $content = "---\ntype: resource\nsource: \"[[02-Areas/Career/Profile|Profile]]\"\n# not a heading\n---\n\n# Title\nSee [[Resume-PE]] and [[Career|the area]].\n";
        $this->note('Tpl.md', $content);

        $this->assertSame($content, $this->resolver()->resolve('Tpl.md'));
    }

    public function test_crlf_is_normalised(): void
    {
        $this->profile();
        $this->note('Tpl.md', "### Experience\r\n![[Career/Profile#Anito]]\r\n");

        $this->assertStringNotContainsString("\r", $this->resolver()->resolve('Tpl.md'));
    }

    public function test_section_returns_body_without_heading_and_expands_its_own_embeds(): void
    {
        $this->profile();
        $this->note('Hub.md', "# Hub\n\nIntro with `![[x#y]]` in code.\n\n### Exp\n![[Career/Profile#Anito]]\n\n### Other\nno\n");

        $out = $this->resolver()->section('Hub.md', 'Exp');

        $this->assertSame("#### Anito\n**Research Assistant**, *Lab* (2025)\n- Built a benchmark.\n- Implemented loading.", $out);
    }
}
