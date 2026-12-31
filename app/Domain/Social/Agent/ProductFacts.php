<?php

namespace App\Domain\Social\Agent;

/** What the agent may say about one product: a plain facts block for the prompt, and the captions it already wrote for that product (so it does not repeat itself). */
final class ProductFacts
{
    /**
     * @param  list<string>  $recentCaptions  the captions already written for this product, newest first
     * @param  list<string>  $liveParts  names of the parts whose readiness is Live
     * @param  list<string>  $notLiveParts  names of the parts that are NOT Live (never to be called live, in use, deployed or proven)
     * @param  list<string>  $recentThemes  the card themes of the posts already written for this product, newest first (the writer rotates them in code)
     */
    public function __construct(
        public string $key,
        public string $label,
        /** At least one part of the product has readiness "Live" (used for the product list only). The per-part truth is in $liveParts / $notLiveParts. */
        public bool $live,
        /** The facts block (plain text, no prices, no internal notes). */
        public string $text,
        public array $recentCaptions = [],
        public array $liveParts = [],
        public array $notLiveParts = [],
        public array $recentThemes = [],
    ) {
    }
}
