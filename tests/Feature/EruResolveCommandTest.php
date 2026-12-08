<?php

namespace Tests\Feature;

use Tests\TestCase;

class EruResolveCommandTest extends TestCase
{
    private string $vault;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vault = sys_get_temp_dir().'/eru-cmd-'.bin2hex(random_bytes(6));
        mkdir($this->vault);
        file_put_contents($this->vault.'/Src.md', "### Entry\n- fact\n\n### Contact\nname line\n");
        file_put_contents($this->vault.'/Tpl.md', "## Body\n![[Src#Entry]]\n");
        file_put_contents($this->vault.'/Broken.md', "## Body\n![[Src#Missing]]\n");
        config(['services.eru.vault_path' => $this->vault]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->vault.'/*'));
        rmdir($this->vault);
        parent::tearDown();
    }

    public function test_prints_the_resolved_note(): void
    {
        $this->artisan('eru:resolve', ['path' => 'Tpl.md'])
            ->expectsOutputToContain("### Entry\n- fact")
            ->assertExitCode(0);
    }

    public function test_section_option_prints_only_that_body(): void
    {
        $this->artisan('eru:resolve', ['path' => 'Src', '--section' => 'Contact'])
            ->expectsOutput('name line')
            ->doesntExpectOutputToContain('fact')
            ->assertExitCode(0);
    }

    public function test_broken_embed_exits_1_with_the_message(): void
    {
        $this->artisan('eru:resolve', ['path' => 'Broken.md'])
            ->expectsOutputToContain('Missing')
            ->assertExitCode(1);
    }

    public function test_unset_vault_path_exits_1(): void
    {
        config(['services.eru.vault_path' => null]);

        $this->artisan('eru:resolve', ['path' => 'Tpl.md'])
            ->expectsOutputToContain('ERU_VAULT_PATH')
            ->assertExitCode(1);
    }
}
