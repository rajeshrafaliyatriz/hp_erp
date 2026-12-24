<?php

namespace App\Domain\AI\Templates;

use App\Domain\AI\Support\AiModelClient;

/**
 * Applies a plain-language instruction to a design template (a serialized Craft.js
 * document) and returns the changed document.
 *
 * The model is asked for the whole document back; this class then refuses anything the
 * designer could not open — unknown block types, dangling node references, a missing page.
 * A bad answer therefore costs the user a retry, never a corrupt template.
 */
class DesignTemplateAiEditor
{
    /** Blocks the model may create. Others already in the document are kept as they are. */
    private const CREATABLE = ['TextBlock', 'ShapeBlock', 'LineBlock', 'ImageBlock'];

    /** Every block the designer can open. */
    private const KNOWN = [
        'DocumentContainer', 'A4PageBlock', 'TextBlock', 'ShapeBlock', 'LineBlock', 'ImageBlock',
        'ContainerBlock', 'ButtonBlock', 'DividerBlock', 'GridBlock', 'TableBlock', 'DrawingBlock',
    ];

    public function edit(AiModelClient $models, string $instruction, string $content, int|string $institute, ?int $userId): array
    {
        $before = json_decode($content, true);
        if (! is_array($before) || ! isset($before['ROOT'])) {
            throw new \RuntimeException('This template could not be read, so it cannot be edited with AI.');
        }

        $completion = $models->complete(
            'conversational_ai',
            [
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => "INSTRUCTION:\n" . $instruction . "\n\nCURRENT DOCUMENT (JSON):\n" . $content],
            ],
            array_filter([
                'json' => true,
                'temperature' => 0.3,
                'max_tokens' => 16000,
                'thinking_budget' => 512,
                'model' => (string) config('ai.field_edit_model', 'gemini-3.1-flash-lite'),
                'timeout' => 90,
                'user_id' => $userId,
            ], fn ($v) => $v !== null),
            $institute
        );

        if ($completion->wasTruncated()) {
            throw new \RuntimeException('That change was too large for the AI to answer in one go. Try a smaller, more specific change.');
        }

        $answer = $this->decode((string) $completion->text);
        $ops = $answer['ops'] ?? null;
        if (! is_array($ops)) {
            throw new \RuntimeException('The AI did not return a usable change. Try rephrasing the request.');
        }

        $document = $this->applyOps($before, array_slice($ops, 0, 60));
        $this->assertOpenable($document);

        return [
            'content' => json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'summary' => trim((string) ($answer['summary'] ?? '')) ?: 'Design updated.',
        ];
    }

    /**
     * The model answers with a short list of operations rather than the whole document:
     * a full certificate is several thousand tokens, which is past what the configured
     * model will write in one answer, and a patch is also far harder to get subtly wrong.
     *
     * set    {id, props}                  merge props into an existing block
     * add    {type, props}                new block at the end of the first page
     * remove {id}                         delete a block
     */
    private function applyOps(array $doc, array $ops): array
    {
        $page = $doc['ROOT']['nodes'][0] ?? null;
        if (! is_string($page) || ! isset($doc[$page])) {
            throw new \RuntimeException('This template has no page to edit.');
        }
        $pages = $doc['ROOT']['nodes'];
        $seq = 0;

        foreach ($ops as $op) {
            if (! is_array($op)) {
                continue;
            }
            $kind = $op['op'] ?? '';
            $id = (string) ($op['id'] ?? '');
            $props = is_array($op['props'] ?? null) ? $op['props'] : [];

            if ($kind === 'set' && isset($doc[$id]) && $id !== 'ROOT') {
                $doc[$id]['props'] = array_replace($doc[$id]['props'] ?? [], $props);
            } elseif ($kind === 'add') {
                $type = (string) ($op['type'] ?? '');
                if (! in_array($type, self::CREATABLE, true)) {
                    continue;
                }
                do {
                    $newId = 'ai_' . (++$seq) . '_' . substr(md5((string) microtime(true) . $seq), 0, 4);
                } while (isset($doc[$newId]));
                $doc[$newId] = [
                    'type' => ['resolvedName' => $type],
                    'isCanvas' => false,
                    'props' => array_replace(['isOverlay' => true, 'x' => 60, 'y' => 60, 'zIndex' => 20], $props),
                    'displayName' => str_replace('Block', '', $type),
                    'custom' => new \stdClass(),
                    'hidden' => false,
                    'nodes' => [],
                    'linkedNodes' => new \stdClass(),
                    'parent' => $page,
                ];
                $doc[$page]['nodes'][] = $newId;
            } elseif ($kind === 'remove' && isset($doc[$id]) && $id !== 'ROOT' && ! in_array($id, $pages, true)) {
                $parent = $doc[$id]['parent'] ?? $page;
                if (isset($doc[$parent]['nodes'])) {
                    $doc[$parent]['nodes'] = array_values(array_diff($doc[$parent]['nodes'], [$id]));
                }
                unset($doc[$id]);
            }
        }

        return $doc;
    }

    private function decode(string $text): array
    {
        $text = trim($text);
        // Models sometimes wrap JSON in a code fence even when asked not to.
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text) ?? $text;
        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function assertOpenable(array $doc): void
    {
        $fail = fn (string $why) => throw new \RuntimeException(
            "The AI's design could not be applied ({$why}). Your template was not changed — try again or rephrase."
        );

        if (! isset($doc['ROOT']['nodes']) || ! is_array($doc['ROOT']['nodes']) || $doc['ROOT']['nodes'] === []) {
            $fail('no page');
        }

        foreach ($doc as $id => $node) {
            if (! is_array($node)) {
                $fail("node {$id} is invalid");
            }
            $type = $node['type']['resolvedName'] ?? null;
            if (! in_array($type, self::KNOWN, true)) {
                $fail('unknown block ' . (is_string($type) ? $type : '?'));
            }
            foreach (['nodes'] as $key) {
                foreach (($node[$key] ?? []) as $child) {
                    if (! isset($doc[$child])) {
                        $fail("missing node {$child}");
                    }
                }
            }
            if (isset($node['parent']) && $node['parent'] !== null && ! isset($doc[$node['parent']])) {
                $fail("missing parent {$node['parent']}");
            }
        }
    }

    private function systemPrompt(): string
    {
        $creatable = implode(', ', self::CREATABLE);

        return <<<PROMPT
You edit printable document designs for an organisation. A design is a serialized Craft.js document: a JSON object of nodes keyed by id. "ROOT" lists the page ids; each page (A4PageBlock, 794 x 1123 px, portrait) lists its blocks in "nodes".

Blocks are absolutely positioned overlays with props x, y (px from the page's top-left), width and height ("123px" strings for text/shape/frame blocks, numbers for lines) and zIndex.
- TextBlock props: html ("<p>text</p>"), color, fontSize, bold, italic, alignment (left|center|right), backgroundColor.
- ShapeBlock props: shapeType (square, rounded-square, circle, triangle, diamond, star, hexagon, ribbon, ...), fill, stroke, strokeWidth.
- LineBlock props: stroke, strokeWidth, width.
- ImageBlock props: src, objectFit, width, height.

Describe the change as a short list of operations on the CURRENT DOCUMENT, using the block ids it contains:
  {"op":"set","id":"<block id>","props":{...only the props that change...}}
  {"op":"add","type":"{$creatable}","props":{...}}
  {"op":"remove","id":"<block id>"}

Rules:
- Make exactly the change asked for. Touch nothing else; never change ids.
- Keep every block inside the 794 x 1123 page, keep text readable (good contrast) and avoid overlaps.
- Keep merge placeholders such as {{recipient_name}} exactly as written unless asked to change them.
- Do not invent images or URLs.
- Use as few operations as the request needs.

Reply with ONLY a JSON object, no markdown: {"summary":"<one short sentence saying what you changed>","ops":[...]}
PROMPT;
    }
}
