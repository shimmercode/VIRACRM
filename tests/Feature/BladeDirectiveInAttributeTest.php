<?php

namespace Tests\Feature;

use Tests\ViraTestCase;

/**
 * A Blade directive written inside a quoted attribute value is never compiled.
 *
 * THE DEFECT THIS EXISTS TO CATCH
 * -------------------------------
 * `customers/show.blade.php` contained:
 *
 *     <x-empty-state
 *         title="وب‌سایتی ثبت نشده"
 *         description="برای این مشتری هنوز دامنه‌ای ثبت نشده است.@if($canEdit) از دکمهٔ ویرایش می‌توانید اضافه کنید.@endif"
 *         icon="globe"
 *     />
 *
 * Blade compiles directives in markup text. It does not look inside a quoted
 * attribute value, and it has no reason to: an attribute is data, not template.
 * So the two directives were emitted into the HTML verbatim and the browser
 * rendered the literal string
 *
 *     … ثبت نشده است.@if($canEdit) از دکمهٔ ویرایش … @endif
 *
 * to the end user. Found by loading the real page in a real browser, not by any
 * assertion — the suite was green while the page was wrong.
 *
 * WHY A LEXICAL SCAN
 * ------------------
 * The failure is purely textual: a directive that sits inside `attr="…"`. It
 * needs no database, no HTTP client and no fixtures, and it covers every view
 * including ones no test renders. Compiled output cannot be inspected here
 * (there is no reliable cache to force), and a per-page smoke test only proves
 * the pages someone remembered to list.
 *
 * WHAT IS DELIBERATELY NOT FLAGGED
 * --------------------------------
 *   • Blade comments ({{-- … --}}), which legitimately discuss this bug.
 *   • Directives in markup text, which is where they belong.
 *   • `@` inside attribute values that is not a directive (`@media` in a style
 *     attribute, an email address, `@@` escaping) — the scan requires a known
 *     directive name followed by a word boundary.
 */
final class BladeDirectiveInAttributeTest extends ViraTestCase
{
    /**
     * Directives that must never appear inside an attribute value.
     *
     * Block-and-branch directives are the ones that leak visibly: they stay in
     * the output as literal text. `@csrf` and friends are echoed as hidden
     * inputs when compiled, so a raw one is equally a defect.
     */
    private const DIRECTIVES = [
        'if', 'elseif', 'else', 'endif',
        'unless', 'endunless',
        'foreach', 'endforeach',
        'forelse', 'empty', 'endforelse',
        'for', 'endfor',
        'while', 'endwhile',
        'switch', 'case', 'endswitch',
        'php', 'endphp',
        'csrf', 'method',
        'auth', 'endauth', 'guest', 'endguest',
        'can', 'cannot', 'endcan', 'endcannot',
        'isset', 'endisset', 'empty', 'endempty',
    ];

    public function run(): void
    {
        $root = dirname(__DIR__, 2) . '/resources/views';
        $this->assertTrue(is_dir($root), 'resources/views must exist');

        $offenders = [];
        $scanned = 0;

        foreach ($this->bladeFiles($root) as $file) {
            $scanned++;
            $source = (string) file_get_contents($file);

            // Remove Blade comments so prose about this bug is not a finding.
            $withoutComments = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

            foreach ($this->tags($withoutComments) as [$tag, $offset]) {
                foreach ($this->attributeValues($tag) as $value) {
                    $hit = $this->firstDirective($value);

                    if ($hit !== null) {
                        $offenders[] = sprintf(
                            '%s: directive @%s inside an attribute value',
                            $this->relative($file, $root),
                            $hit,
                        );
                    }
                }
            }
        }

        $this->assertTrue($scanned > 50, "expected to scan the view tree, only saw {$scanned} files");

        $this->assertTrue(
            $offenders === [],
            "Blade directives inside attribute values are emitted verbatim and shown to the user:\n  "
                . implode("\n  ", $offenders),
        );
    }

    /** @return list<string> */
    private function bladeFiles(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $out[] = $file->getPathname();
            }
        }

        sort($out);

        return $out;
    }

    /**
     * Split the source into opening tags, tolerating newlines inside a tag.
     *
     * @return list<array{0:string,1:int}>
     */
    private function tags(string $source): array
    {
        $tags = [];

        if (preg_match_all('/<[a-zA-Z][a-zA-Z0-9:-]*(?:\s[^>]*)?>/s', $source, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        foreach ($matches[0] as [$tag, $offset]) {
            $tags[] = [$tag, (int) $offset];
        }

        return $tags;
    }

    /** @return list<string> */
    private function attributeValues(string $tag): array
    {
        $values = [];

        if (preg_match_all('/=\s*(["\'])(.*?)\1/s', $tag, $matches) === false) {
            return [];
        }

        foreach ($matches[2] as $value) {
            $values[] = (string) $value;
        }

        return $values;
    }

    /** Name of the first leaking directive in a value, or null. */
    private function firstDirective(string $value): ?string
    {
        foreach (self::DIRECTIVES as $name) {
            if (preg_match('/@' . $name . '\b/', $value) === 1) {
                return $name;
            }
        }

        return null;
    }

    private function relative(string $file, string $root): string
    {
        return str_replace($root . '/', '', $file);
    }
}
