<?php

namespace App\Services\Lms\Content;

use App\Domain\AI\Core\Contracts\ContentSource;
use App\Domain\AI\Core\Contracts\ContentWriter;
use App\Domain\AI\Core\Contracts\ProductPack;

/**
 * G2G's plug into the shared engine: its content source (competencies no course develops) and its writer (a draft
 * course). Key `people_competency` is the product key the G2G agents already carry in the orchestration registry.
 */
final class G2gProductPack implements ProductPack
{
    public function key(): string
    {
        return 'people_competency';
    }

    public function label(): string
    {
        return 'G2G (People & Competency)';
    }

    public function contentSource(): ?ContentSource
    {
        return new G2gPendingCompetencySource();
    }

    public function contentWriter(): ?ContentWriter
    {
        return app(G2gContentWriter::class);
    }
}
