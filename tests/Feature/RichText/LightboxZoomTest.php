<?php

/**
 * SOL-0034: zoom in and out in the image viewer (resources/js/lightbox.js).
 * Pest has no JS runner, so — like ResizeHandleStylingTest — these pin down
 * the JS/CSS source; the real zoom/pan/close checks are done in a browser
 * (see the PR description).
 */
function lightboxJs(): string
{
    return file_get_contents(resource_path('js/lightbox.js'));
}

function lightboxCss(): string
{
    return file_get_contents(resource_path('css/app.css'));
}

// The body of a named JS function, from its declaration to the next
// top-level-indented closing brace (functions in lightbox.js are nested
// four spaces deep).
function lightboxFunctionBody(string $js, string $name): ?string
{
    return preg_match('/\n    function '.$name.'\([^)]*\) \{\n(.*?)\n    \}\n/s', $js, $match) ? $match[1] : null;
}

function lightboxCssRule(string $css, string $selector): ?string
{
    return preg_match('/^'.preg_quote($selector, '/').'\s*\{([^}]*)\}/m', $css, $match) ? $match[1] : null;
}

test('the image viewer builds zoom out, zoom in and fit buttons with aria-labels, for images only', function () {
    $js = lightboxJs();

    expect($js)->toContain("toolButton('Zoom out',")
        ->and($js)->toContain("toolButton('Zoom in',")
        ->and($js)->toContain("toolButton('Fit to screen', 'Fit')")
        ->and($js)->toContain("button.setAttribute('aria-label', label);")
        // Real buttons, so they're keyboard focusable.
        ->and($js)->toContain("const button = document.createElement('button');")
        ->and($js)->toContain("button.type = 'button';")
        // The current zoom % is announced.
        ->and($js)->toContain("zoomLevel.setAttribute('aria-live', 'polite');")
        ->and($js)->toContain("Math.round(scale * 100) + '%'");

    // The toolbar is built only in the image branch; the video viewer is
    // unchanged (content and close button only).
    expect($js)->toMatch("/if \\(isImage\\) \\{\\s*toolbar = document\\.createElement\\('div'\\);/")
        ->and($js)->toContain('overlay.append(content, toolbar, closeBtn);')
        ->and($js)->toMatch('/\} else \{\s*overlay\.append\(content, closeBtn\);\s*\}/');
});

test('zoom runs from fit to 500%, or the natural size when bigger, in steps of 25%', function () {
    $js = lightboxJs();

    expect($js)->toContain('const ZOOM_STEP = 1.25;')
        ->and($js)->toContain('const MAX_ZOOM = 5;')
        ->and($js)->toContain('Math.max(MAX_ZOOM, content.naturalWidth / width)')
        ->and($js)->toContain('Math.min(maxScale(), Math.max(1, newScale))')
        ->and($js)->toContain("'translate(' + tx + 'px, ' + ty + 'px) scale(' + scale + ')'");
});

test('the viewer handles the wheel, trackpad pinch and the +, -, 0 keys, leaving Escape to close', function () {
    $js = lightboxJs();

    // Non-passive, so it can stop ctrl+wheel zooming the whole page.
    expect($js)->toContain("overlay.addEventListener('wheel', onWheel, { passive: false });")
        ->and(lightboxFunctionBody($js, 'onWheel'))->toContain('event.preventDefault();')
        ->and(lightboxFunctionBody($js, 'onWheel'))->toContain('event.ctrlKey')
        ->and(lightboxFunctionBody($js, 'onWheel'))->toContain('event.clientX, event.clientY');

    $keys = lightboxFunctionBody($js, 'onKeydown');
    expect($keys)->toContain("event.key === 'Escape'")
        ->and($keys)->toContain("event.key === '+' || event.key === '='")
        ->and($keys)->toContain("event.key === '-'")
        ->and($keys)->toContain("event.key === '0'")
        // Browser zoom (ctrl/cmd +/-) is left alone.
        ->and($keys)->toContain('event.ctrlKey || event.metaKey');
});

test('a drag pans with pointer capture, pointers are tracked by id, and two fingers pinch', function () {
    $js = lightboxJs();

    expect($js)->toContain('draggable: false,')
        ->and($js)->toContain('const pointers = new Map();');

    $down = lightboxFunctionBody($js, 'onPointerDown');
    expect($down)->toContain('content.setPointerCapture(event.pointerId);')
        ->and($down)->toContain('pointers.set(event.pointerId,');

    $up = lightboxFunctionBody($js, 'onPointerUp');
    expect($up)->toContain('content.releasePointerCapture(event.pointerId);')
        ->and($up)->toContain('pointers.delete(event.pointerId);');

    expect($js)->toContain("content.addEventListener('pointerup', onPointerUp);")
        ->and($js)->toContain("content.addEventListener('pointercancel', onPointerUp);")
        ->and(lightboxFunctionBody($js, 'startGesture'))->toContain("kind: 'pinch'")
        ->and(lightboxFunctionBody($js, 'onPointerMove'))->toContain("gesture.kind === 'pinch' && pointers.size >= 2");
});

test('double-click and a touch double-tap toggle fit and 200% at that point, without acting twice', function () {
    $js = lightboxJs();

    expect($js)->toContain('const DOUBLE_ZOOM = 2;')
        ->and($js)->toContain('const DOUBLE_TAP_MS = 300;')
        ->and($js)->toContain('const DOUBLE_TAP_PX = 30;')
        ->and(lightboxFunctionBody($js, 'toggleZoomAt'))->toContain('zoomTo(DOUBLE_ZOOM, x, y, true);');

    $up = lightboxFunctionBody($js, 'onPointerUp');
    expect($up)->toContain("event.pointerType !== 'touch' || moved")
        ->and($up)->toContain('now - lastTap.time <= DOUBLE_TAP_MS')
        ->and($up)->toContain('<= DOUBLE_TAP_PX')
        ->and($up)->toContain('ignoreDblclickUntil = now + 500;');

    expect(lightboxFunctionBody($js, 'onDblclick'))->toContain('if (Date.now() < ignoreDblclickUntil) return;');
});

test('Safari trackpad pinch is handled through its gesture events, behind feature detection', function () {
    $js = lightboxJs();

    expect($js)->toContain("typeof window.GestureEvent !== 'undefined'")
        ->and($js)->toContain("overlay.addEventListener('gesturestart', onGestureStart);")
        ->and($js)->toContain("overlay.addEventListener('gesturechange', onGestureChange);")
        ->and($js)->toContain("overlay.addEventListener('gestureend', onGestureEnd);")
        ->and(lightboxFunctionBody($js, 'onGestureChange'))->toContain('event.preventDefault();')
        ->and(lightboxFunctionBody($js, 'onGestureChange'))->toContain('safariGesture.scale * event.scale');
});

test('close() runs cleanup(), which removes the document, window, wheel, pointer and gesture listeners', function () {
    $js = lightboxJs();

    expect(lightboxFunctionBody($js, 'close'))->toContain('cleanup();');

    $cleanup = lightboxFunctionBody($js, 'cleanup');
    expect($cleanup)->not->toBeNull();
    foreach ([
        "document.removeEventListener('keydown', onKeydown);",
        "window.removeEventListener('resize', onResize);",
        "overlay.removeEventListener('wheel', onWheel);",
        "content.removeEventListener('pointerdown', onPointerDown);",
        "content.removeEventListener('pointermove', onPointerMove);",
        "content.removeEventListener('pointerup', onPointerUp);",
        "content.removeEventListener('pointercancel', onPointerUp);",
        "overlay.removeEventListener('gesturestart', onGestureStart);",
        "overlay.removeEventListener('gesturechange', onGestureChange);",
        "overlay.removeEventListener('gestureend', onGestureEnd);",
    ] as $removal) {
        expect($cleanup)->toContain($removal);
    }
});

test('a click or drag that ends on the zoomed image never closes the viewer', function () {
    $js = lightboxJs();

    expect(lightboxFunctionBody($js, 'onOverlayPointerDown'))->toContain('pressedOnBackdrop = event.target === overlay;')
        ->and(lightboxFunctionBody($js, 'onOverlayClick'))->toContain('if (event.target === overlay && pressedOnBackdrop) close();');
});

test('the CSS has the zoom toolbar, zoom cursors and a reduced-motion-safe animation', function () {
    $css = lightboxCss();

    // The backdrop closes on click; it no longer suggests zoom-out.
    expect(lightboxCssRule($css, '.lightbox-overlay'))->not->toContain('cursor: zoom-out')
        ->and(lightboxCssRule($css, '.lightbox-image'))->toContain('cursor: zoom-in;')
        ->and(lightboxCssRule($css, '.lightbox-image'))->toContain('touch-action: none;')
        ->and(lightboxCssRule($css, '.lightbox-image.is-zoomed'))->toContain('cursor: grab;')
        ->and(lightboxCssRule($css, '.lightbox-image.is-zoomed.is-panning'))->toContain('cursor: grabbing;')
        ->and(lightboxCssRule($css, '.lightbox-toolbar'))->toContain('position: fixed;')
        ->and(lightboxCssRule($css, '.lightbox-tool'))->toContain('cursor: pointer;');

    // The only transform transition is inside the no-preference query.
    expect($css)->toMatch('/@media \(prefers-reduced-motion: no-preference\) \{\s*\.lightbox-image\.is-animating \{\s*transition: transform/');
});
