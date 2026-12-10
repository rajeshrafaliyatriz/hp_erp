<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The small grey labels of the credential PDF are readable (UI-1, 7 Dec 2026; audit UX5).
 *
 * The footer labels ("Issued", "Valid until", the organisation line under the signature) were #94a3b8 at 6.5 pt on white: 2.56 to 1. The WCAG target for text this small is 4.5 to 1, so they are
 * #64748b (4.76 to 1). The check reads the view's own style rules and computes the ratio, so a lighter grey put back fails here. It does not render the PDF; CredentialCertificateTest does.
 */
class CredentialCertificateFooterContrastTest extends TestCase
{
    private const SMALL_TEXT_RULES = ['.meta-label', '.sig-org'];

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channels = array_map(static function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    private function ratio(string $foreground, string $background): float
    {
        $a = $this->luminance($foreground);
        $b = $this->luminance($background);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    public function test_the_small_labels_of_the_pdf_reach_four_and_a_half_to_one_on_the_white_page(): void
    {
        $css = file_get_contents(resource_path('views/competency/credential_certificate.blade.php'));
        $this->assertNotFalse($css);

        foreach (self::SMALL_TEXT_RULES as $selector) {
            $found = preg_match('/' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $rule);
            $this->assertSame(1, $found, "the view has a $selector rule");

            $this->assertSame(1, preg_match('/(?<![-a-z])color:\s*(#[0-9a-fA-F]{6})/', $rule[1], $colour), "$selector sets a colour");
            $this->assertGreaterThanOrEqual(4.5, $this->ratio($colour[1], '#ffffff'), "$selector is {$colour[1]}");
        }
    }
}
