<?php

namespace App\Services\Contracts;

/**
 * Contract wording as HTML for the PDF, read exactly as the screen reads it
 * (see parseWording in the frontend): "# " title, "## " heading, "1. "
 * numbered clause, "- " bullet, blank line between paragraphs, **bold**.
 * Headings are numbered as sections and the clauses under them 1.1, 1.2.
 * Every piece of text is escaped, so wording is never treated as HTML.
 */
class WordingHtml
{
    public function render(string $text): string
    {
        $html = [];
        /** @var array{type: string, items?: list<string>, lines?: list<string>, start?: int}|null $open */
        $open = null;
        // Numbering carries on through bullets and paragraphs until the next heading.
        $counted = 0;
        $section = 0;

        $flush = function () use (&$open, &$html) {
            if ($open === null) {
                return;
            }

            $html[] = match ($open['type']) {
                'numbered' => '<table class="clauses">'.implode('', array_map(
                    fn ($i, $n) => '<tr><td class="number">'.$this->number($open['section'], $open['start'] + $n)
                        ."</td><td>{$i}</td></tr>",
                    $open['items'], array_keys($open['items']))).'</table>',
                'bullets' => '<ul>'.implode('', array_map(fn ($i) => "<li>{$i}</li>", $open['items'])).'</ul>',
                default => '<p>'.implode('<br>', $open['lines']).'</p>',
            };
            $open = null;
        };

        foreach (preg_split('/\R/', $text) as $raw) {
            $line = trim($raw);

            if ($line === '') {
                $flush();
            } elseif (preg_match('/^(#{1,2})\s+(.*)$/', $line, $m)) {
                $flush();
                $counted = 0;
                $html[] = strlen($m[1]) === 1
                    ? '<h1 class="title">'.$this->spans($m[2]).'</h1>'
                    : '<h2><span class="number">'.(++$section).'.</span>'.$this->spans($m[2]).'</h2>';
            } elseif (preg_match('/^\d{1,3}[.)]\s+(.*)$/', $line, $m)) {
                if (($open['type'] ?? null) !== 'numbered') {
                    $flush();
                    $open = ['type' => 'numbered', 'items' => [], 'start' => $counted + 1, 'section' => $section];
                }
                $open['items'][] = $this->spans($m[1]);
                $counted++;
            } elseif (preg_match('/^[-*]\s+(.*)$/', $line, $m)) {
                if (($open['type'] ?? null) !== 'bullets') {
                    $flush();
                    $open = ['type' => 'bullets', 'items' => []];
                }
                $open['items'][] = $this->spans($m[1]);
            } elseif (($open['type'] ?? null) === 'paragraph') {
                $open['lines'][] = $this->spans($line);
            } else {
                $flush();
                $open = ['type' => 'paragraph', 'lines' => [$this->spans($line)]];
            }
        }

        $flush();

        return implode("\n", $html);
    }

    private function number(int $section, int $n): string
    {
        return $section > 0 ? "{$section}.{$n}" : "{$n}.";
    }

    /** Escaped text with bold, unfilled fields and missing values marked. */
    private function spans(string $line): string
    {
        $pieces = preg_split('/(\*\*[^*]+\*\*|\{\{\s*[a-z_]+\s*\}\}|\[Missing: [^\]]+\])/', $line, -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        return implode('', array_map(function (string $piece) {
            if (str_starts_with($piece, '**') && str_ends_with($piece, '**') && strlen($piece) > 4) {
                return '<strong>'.$this->spans(substr($piece, 2, -2)).'</strong>';
            }

            if (str_starts_with($piece, '{{')) {
                return '<span class="field">'.e($piece).'</span>';
            }

            if (str_starts_with($piece, '[Missing: ')) {
                return '<span class="missing">'.e($piece).'</span>';
            }

            return e($piece);
        }, $pieces));
    }
}
