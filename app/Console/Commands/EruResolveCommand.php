<?php

namespace App\Console\Commands;

use App\Exceptions\EruEmbedException;
use App\Services\Eru\EruNoteResolver;
use Illuminate\Console\Command;

/**
 * Prints an Eru note with its embeds expanded: the same view of a resume
 * template that ResumeTailoringService works from. jat-review-queue uses it
 * for the base-variant diff, and jat-auto-apply's preflight uses it to check
 * the templates still resolve.
 */
class EruResolveCommand extends Command
{
    protected $signature = 'eru:resolve
        {path : Vault-relative note path, e.g. 02-Areas/Career/Resumes/Resume-PE2.md}
        {--section= : Print only this heading\'s body}';

    protected $description = 'Print an Eru vault note with its ![[note#Heading]] embeds expanded';

    public function handle(): int
    {
        $vaultPath = config('services.eru.vault_path');

        if (! $vaultPath) {
            $this->error('ERU_VAULT_PATH is not configured.');

            return self::FAILURE;
        }

        $resolver = new EruNoteResolver($vaultPath);

        try {
            $section = $this->option('section');
            $output = $section !== null
                ? $resolver->section($this->argument('path'), $section)
                : $resolver->resolve($this->argument('path'));
        } catch (EruEmbedException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line($output);

        return self::SUCCESS;
    }
}
