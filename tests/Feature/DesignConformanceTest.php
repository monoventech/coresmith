<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * @return array<string, string>
 */
function svelteSources(): array
{
    $files = [];

    foreach (Finder::create()->files()->in(base_path('resources/js'))->name('*.svelte')->notPath('components/ui') as $file) {
        $files[str_replace(base_path() . '/', '', $file->getPathname())] = (string) file_get_contents($file->getPathname());
    }

    return $files;
}

/**
 * @return array<string, string>
 */
function fullBleedPages(): array
{
    $app = (string) file_get_contents(base_path('resources/js/app.ts'));

    preg_match('/layout: \(name\) => \{(.*?)\n    \},/s', $app, $matches);
    preg_match_all("/case name === '([^']+)':/", $matches[1] ?? '', $cases, PREG_OFFSET_CAPTURE);

    $returnNull = strpos($matches[1] ?? '', 'return null');
    $pages = [];

    foreach ($cases[1] as $case) {
        if ($returnNull !== false && $case[1] < $returnNull) {
            $pages[] = $case[0];
        }
    }

    $sources = [];

    foreach ($pages as $page) {
        $path = 'resources/js/pages/' . $page . '.svelte';
        $sources[$path] = (string) file_get_contents(base_path($path));
    }

    return $sources;
}

test('no page reaches for a raw control that the design system already provides', function () {
    $offenders = [];

    foreach (svelteSources() as $path => $source) {
        if (preg_match('/type="(checkbox|radio)"/', $source) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe(
        [],
        'A native checkbox draws the browser focus outline, not the Monoven focus ring, and ignores the radius family. '
            . 'Use components/ui/checkbox, ui/switch or ui/radio-group. Offenders: ' . implode(', ', $offenders),
    );
});

test('no heading carries the hand-drawn marker underline', function () {
    $offenders = [];

    foreach (svelteSources() as $path => $source) {
        if (str_contains($source, 'MarkerUnderline')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([], 'Headings in Coresmith carry no hand-drawn underline. Offenders: ' . implode(', ', $offenders));
});

test('every full bleed page carries the Coresmith logo', function () {
    $missing = [];

    foreach (fullBleedPages() as $path => $source) {
        if (!str_contains($source, 'CoresmithLogo')) {
            $missing[] = $path;
        }
    }

    expect($missing)->toBe(
        [],
        'A page with no layout inherits no branding, so it has to carry its own. ' . json_encode($missing),
    );
});

test('no page or layout says Made by Monoven', function () {
    $offenders = [];

    foreach (svelteSources() as $path => $source) {
        if (str_contains($source, 'Made by Monoven') || str_contains($source, 'MonovenMark')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([], "Coresmith's footers carry no Made by Monoven mark. Offenders: " . implode(', ', $offenders));
});

test('the interface avoids the patterns that make a page look generic', function (string $pattern, string $why) {
    $offenders = [];

    foreach (svelteSources() as $path => $source) {
        // A file may opt out of one rule by naming the reason, so exceptions stay visible.
        if (preg_match($pattern, $source) === 1 && !str_contains($source, 'monoven-allow')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([], "{$why}. Offenders: " . implode(', ', $offenders));
})->with([
    ['/\bbg-(gradient-to|linear|radial|conic)\b|\bfrom-\[#|^(?!.*\bmask).*(linear|radial|conic)-gradient\(/m', 'MONOVEN_DESIGN §12: no gradient meshes as the personality'],
    ['/\bbackdrop-blur/', 'MONOVEN_DESIGN §12: no glassmorphism as decoration'],
    ['/\bshadow-2xl|\bdrop-shadow-2xl/', 'MONOVEN_DESIGN §12: no heavy drop shadows, no cards floating for no reason'],
    ['/\b(bg|text|border)-(black|white)\b/', 'MONOVEN_DESIGN §12: colours come from the tokens, never hardcoded black or white'],
    ['/\bborder-[ls]-(?:[2-9]|[1-9]\d|\[|\()|border-(?:left|inline-start)(?:-width)?:\s*(?:[2-9]|[1-9]\d)/', 'no thick coloured bar down the side of a card, quote or alert'],
    ['/\buppercase\b/', 'no uppercase labels over headings; labels and headings stay in sentence case'],
    ['/>\s*0[1-9](?![\d:])\s*<|<h[1-6][^>]*>\s*0[1-9](?![\d:])/', 'no 01, 02, 03 for decoration; the layout gives the order'],
    ['/\btransition-all\b|transition:\s*all\b/', 'transition the properties that change, never all of them'],
    ['/\banimate-bounce\b/', 'no bouncing motion'],
    ['/[\x{1F300}-\x{1FAFF}\x{2728}\x{26A1}]/u', 'no emoji as icons or decoration; icons come from Lucide'],
]);

test('a dialog moves with opacity and scale only', function () {
    $offenders = [];

    foreach (['dialog-content', 'dialog-overlay'] as $part) {
        $source = (string) file_get_contents(base_path("resources/js/components/ui/dialog/{$part}.svelte"));

        if (preg_match('/\banimate-(in|out)\b/', $source) === 1) {
            $offenders[] = $part;
        }
    }

    $css = (string) file_get_contents(base_path('resources/css/app.css'));

    expect($offenders)->toBe(
        [],
        'The tw-animate-css enter and exit keyframes animate filter and 3D transforms, and Playwright\'s Linux WebKit crashes its web process while a dialog runs them. '
            . 'Use animate-dialog-in, animate-dialog-out, animate-scrim-in and animate-scrim-out, which `shadcn:update` must not overwrite. Offenders: ' . implode(', ', $offenders),
    )
        ->and($css)->toContain('@keyframes dialog-in')
        ->and($css)->toContain('@keyframes dialog-out')
        ->and($css)->toContain('@keyframes scrim-in')
        ->and($css)->toContain('@keyframes scrim-out');
});

test('icons come from one set only', function () {
    $offenders = [];

    foreach (svelteSources() as $path => $source) {
        preg_match_all('~from \'(@?[a-z0-9@/.-]*icons?[a-z0-9@/.-]*)\'~i', $source, $matches);

        foreach ($matches[1] as $import) {
            if (!str_starts_with($import, '@/') && !str_contains($import, 'lucide')) {
                $offenders[] = $path . ' → ' . $import;
            }
        }
    }

    expect($offenders)->toBe(
        [],
        'MONOVEN_DESIGN §7: Lucide only. Mixing icon sets breaks the line signature. Offenders: ' . implode(', ', $offenders),
    );
});

test('the design language is a standing instruction, not a document nobody opens', function () {
    if (!is_file(base_path('MONOVEN_DESIGN.md')) || !is_file(base_path('brand.md'))) {
        $this->markTestSkipped('The private Monoven design documents are not in this checkout.');
    }

    $agreements = (string) file_get_contents(base_path('CONTRIBUTING.md'));

    expect($agreements)->toContain('MONOVEN_DESIGN.md')
        ->and($agreements)->toContain('brand.md');
});
