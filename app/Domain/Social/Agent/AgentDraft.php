<?php

namespace App\Domain\Social\Agent;

/**
 * What the agent wrote for one post. Plain data: the writer fills it (and validates it strictly), the picture and video makers read it, the run stores it as JSON.
 * Everything here is TEXT FROM A MODEL: never run it, never trust its length, never put it in HTML.
 */
final class AgentDraft
{
    /** Icons the card knows. */
    public const ICONS = ['school', 'book', 'chart', 'chat', 'calendar', 'trophy', 'rocket', 'shield', 'users', 'bulb', 'check', 'megaphone'];

    /** Flat cartoon motifs the card knows. */
    public const MOTIFS = ['books', 'megaphone', 'laptop', 'bubbles', 'bars', 'calendar'];

    /** Card colour themes (palette from config/poster.php). */
    public const THEMES = ['navy', 'blue', 'green', 'sand'];

    /**
     * @param  list<string>  $hashtags  3 to 8, each like "#ScholarClone" (letters and digits only)
     */
    public function __construct(
        /** The card headline: 3 to 9 words, no full stop at the end. */
        public string $headline,
        /** The post text WITHOUT hashtags, at most 1500 characters. */
        public string $caption,
        public array $hashtags,
        /** Short call to action ("Book a demo"), at most 40 characters. */
        public string $cta,
        /** English description of the scene for the picture model; asks for no text, no logo, no watermark inside the picture. */
        public string $imagePrompt,
        /** Small label above the headline, at most 32 characters. */
        public string $kicker = '',
        public string $icon = 'school',
        public string $motif = 'books',
        public string $theme = 'navy',
        /** Product name shown in the card footer. */
        public string $product = '',
        /** ISO 8601 with offset when the user's words named a time, otherwise null. */
        public ?string $scheduleWhen = null,
        /** The user's words asked to publish without review. Only a request: the rights decide. */
        public bool $publishWithoutReview = false,
    ) {
    }

    /** The text a post carries: caption, a blank line, then the hashtags. */
    public function message(): string
    {
        $tags = trim(implode(' ', $this->hashtags));

        return $tags === '' ? $this->caption : rtrim($this->caption)."\n\n".$tags;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'headline' => $this->headline,
            'caption' => $this->caption,
            'hashtags' => array_values($this->hashtags),
            'cta' => $this->cta,
            'image_prompt' => $this->imagePrompt,
            'kicker' => $this->kicker,
            'icon' => $this->icon,
            'motif' => $this->motif,
            'theme' => $this->theme,
            'product' => $this->product,
            'schedule_when' => $this->scheduleWhen,
            'publish_without_review' => $this->publishWithoutReview,
        ];
    }

    /** @param  array<string, mixed>  $a */
    public static function fromArray(array $a): self
    {
        return new self(
            headline: (string) ($a['headline'] ?? ''),
            caption: (string) ($a['caption'] ?? ''),
            hashtags: array_values(array_map('strval', (array) ($a['hashtags'] ?? []))),
            cta: (string) ($a['cta'] ?? ''),
            imagePrompt: (string) ($a['image_prompt'] ?? ''),
            kicker: (string) ($a['kicker'] ?? ''),
            icon: in_array($a['icon'] ?? null, self::ICONS, true) ? $a['icon'] : 'school',
            motif: in_array($a['motif'] ?? null, self::MOTIFS, true) ? $a['motif'] : 'books',
            theme: in_array($a['theme'] ?? null, self::THEMES, true) ? $a['theme'] : 'navy',
            product: (string) ($a['product'] ?? ''),
            scheduleWhen: isset($a['schedule_when']) && $a['schedule_when'] !== '' ? (string) $a['schedule_when'] : null,
            publishWithoutReview: (bool) ($a['publish_without_review'] ?? false),
        );
    }
}
