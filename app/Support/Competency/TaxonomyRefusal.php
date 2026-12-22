<?php

namespace App\Support\Competency;

/**
 * A request the Competency Taxonomy refuses, with the HTTP status and the sentence the person sees (FO2, 5 Dec 2026).
 *
 * Thrown by App\Services\Competency\CompetencyTaxonomy and turned into a JSON answer by its controller. Being an exception, it also rolls back the transaction
 * the controller has open, so a refused request never leaves half of itself behind.
 */
final class TaxonomyRefusal extends \RuntimeException
{
    public function __construct(string $message, private readonly int $httpStatus)
    {
        parent::__construct($message, $httpStatus);
    }

    public function status(): int
    {
        return $this->httpStatus;
    }
}
