<?php

/**
 * SOL-0033: a resized image (or video) keeps its shape and can be made
 * taller. Before, the 320px max-height default for an unresized image also
 * matched every image in the live editor (whose <img> never carries width/
 * height attributes), so a resized image couldn't pass 320px tall and was
 * saved stretched; and a fixed px height stayed put whenever max-width:
 * 100% capped the width at the column's edge. Pest has no JS runner, so —
 * like ResizeHandleStylingTest — these pin down the CSS/JS source; the real
 * drag-and-measure check is in the PR description.
 */
function sol33CssRule(string $css, string $selectorPattern): ?string
{
    // A rule whose selector starts a line, exactly (not a longer selector).
    return preg_match('/^'.$selectorPattern.'\s*\{([^}]*)\}/m', $css, $match) ? $match[1] : null;
}

test('the 320px default is for an unresized image only, never one the node view has sized', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    // The old selector, which also matched every image in the editor, is gone.
    expect(sol33CssRule($css, preg_quote('.rich-text img:not([width])', '/')))->toBeNull();

    $default = sol33CssRule($css, preg_quote('.rich-text img:not([width]):not([data-resized])', '/'));
    expect($default)->not->toBeNull()
        ->and($default)->toContain('max-height: 320px;');

    $resized = sol33CssRule($css, preg_quote('.rich-text img[data-resized]', '/'));
    expect($resized)->not->toBeNull()
        ->and($resized)->toContain('max-height: none;');
});

test('a saved resized image in a read-only view keeps its shape when the column shrinks it', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    $rule = sol33CssRule($css, preg_quote('.rich-text img[width]', '/'));
    expect($rule)->not->toBeNull()
        ->and($rule)->toContain('height: auto;');
});

test('the resize wrapper can shrink to the column, so a resized video stops there like an image', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    $rule = sol33CssRule($css, preg_quote('[data-resize-container] > [data-resize-wrapper]', '/'));
    expect($rule)->not->toBeNull()
        ->and($rule)->toContain('min-width: 0;')
        ->and($rule)->toContain('max-width: 100%;');
});

test('the image node view sizes by width, with the height following, on resize, load and update', function () {
    $js = file_get_contents(resource_path('js/resizable-image.js'));

    // One helper does it: width in px, height auto, marked as sized.
    expect($js)->toContain('function applySize(rawWidth)')
        ->and($js)->toContain("el.style.height = 'auto';")
        ->and($js)->toContain("el.setAttribute('data-resized', '');")
        // ...never a px height from the drag.
        ->and($js)->not->toContain("el.style.height = height + 'px'");

    // Used for every drag frame, after the node view is built (a reload),
    // and on update (a commit, undo/redo).
    expect(substr_count($js, 'applySize('))->toBeGreaterThanOrEqual(4)
        ->and($js)->toMatch('/onResize:\s*function\s*\(width\)\s*\{\s*applySize\(width\);/')
        ->and($js)->toContain('applySize(node.attrs.width);')
        ->and($js)->toContain('applySize(updatedNode.attrs.width);');

    // Still exactly one Image registration (the "resize lost on reload"
    // failure comes from two).
    expect(substr_count($js, 'Image.extend('))->toBe(1);
});

test('video thumbnails size by width and aspect ratio, never a fixed px height, in the editor and read-only', function () {
    foreach (['js/resizable-video.js', 'js/video-thumbnail.js'] as $file) {
        $js = file_get_contents(resource_path($file));

        expect($js)->toContain("thumb.style.aspectRatio = width + ' / ' + height;")
            ->and($js)->not->toContain("thumb.style.height = height + 'px'");
    }

    // The editor re-applies it after ResizableNodeView's own initial px size.
    expect(substr_count(file_get_contents(resource_path('js/resizable-video.js')), 'syncSize();'))->toBeGreaterThanOrEqual(3);
});

test('only a plain positive pixel count counts as a saved size, so a pasted "50%" image keeps the 320px default', function () {
    $helper = file_get_contents(resource_path('js/media-size.js'));
    expect($helper)->toContain('export function pixelSize(value)')
        ->and($helper)->toContain('Number.isFinite(number) && number > 0');

    $image = file_get_contents(resource_path('js/resizable-image.js'));
    expect($image)->toContain("import { pixelSize } from './media-size.js';")
        ->and($image)->toContain('const width = pixelSize(rawWidth);');

    // Both video paths use it too; the read-only chunk imports only the
    // small helper, never the TipTap node view.
    foreach (['js/resizable-video.js', 'js/video-thumbnail.js'] as $file) {
        expect(file_get_contents(resource_path($file)))->toContain("import { pixelSize } from './media-size.js';");
    }
    expect(file_get_contents(resource_path('js/video-thumbnail.js')))->not->toMatch('/import[^;]*resizable-video/');
});

test('a video with a width but no height keeps that width, in the default shape', function () {
    $editor = file_get_contents(resource_path('js/resizable-video.js'));
    expect($editor)->toMatch("/\} else if \(width\) \{\s*thumb\.removeAttribute\('data-has-size'\);\s*thumb\.style\.width = width \+ 'px';/");

    $readOnly = file_get_contents(resource_path('js/video-thumbnail.js'));
    expect($readOnly)->toMatch("/\} else if \(width\) \{[^}]*thumb\.style\.width = width \+ 'px';/");
});

test('the video inside a thumbnail is not held to the bare video 480px cap, so a tall thumbnail has no black band', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    $rule = sol33CssRule($css, preg_quote('.video-thumb video', '/'));
    expect($rule)->not->toBeNull()
        ->and($rule)->toContain('max-height: none;');
});
