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
        // The current zoom % is shown.
        ->and($js)->toContain("Math.round(scale * 100) + '%'");

    // The toolbar is built only in the image branch; the video viewer is
    // unchanged (content and close button only).
    expect($js)->toMatch("/if \\(isImage\\) \\{\\s*overlay\\.classList\\.add\\('lightbox-overlay-image'\\);\\s*toolbar = document\\.createElement\\('div'\\);/")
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
    expect($down)->toContain('overlay.setPointerCapture(event.pointerId);')
        ->and($down)->toContain('pointers.set(event.pointerId,');

    $up = lightboxFunctionBody($js, 'onPointerUp');
    expect($up)->toContain('overlay.releasePointerCapture(event.pointerId);')
        ->and($up)->toContain('pointers.delete(event.pointerId);');

    expect($js)->toContain("overlay.addEventListener('pointerup', onPointerUp);")
        ->and($js)->toContain("overlay.addEventListener('pointercancel', onPointerUp);")
        // A pointer whose release goes elsewhere (a context menu) is dropped too.
        ->and($js)->toContain("overlay.addEventListener('lostpointercapture', onPointerUp);")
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
        "overlay.removeEventListener('pointerdown', onPointerDown);",
        "overlay.removeEventListener('pointermove', onPointerMove);",
        "overlay.removeEventListener('pointerup', onPointerUp);",
        "overlay.removeEventListener('pointercancel', onPointerUp);",
        "overlay.removeEventListener('lostpointercapture', onPointerUp);",
        'clearTimeout(announceTimer);',
        "overlay.removeEventListener('gesturestart', onGestureStart);",
        "overlay.removeEventListener('gesturechange', onGestureChange);",
        "overlay.removeEventListener('gestureend', onGestureEnd);",
    ] as $removal) {
        expect($cleanup)->toContain($removal);
    }
});

test('a click or drag that ends on the zoomed image never closes the viewer', function () {
    $js = lightboxJs();

    // Only a press that started on the backdrop, and didn't pan or pinch.
    expect(lightboxFunctionBody($js, 'onPointerDown'))->toContain('pressedOnBackdrop = event.target === overlay;')
        ->and(lightboxFunctionBody($js, 'onOverlayPointerDown'))->toContain('if (! isImage) pressedOnBackdrop = event.target === overlay;')
        ->and(lightboxFunctionBody($js, 'onOverlayClick'))->toContain('if (event.target === overlay && pressedOnBackdrop && ! moved) close();');
});

test('drags and pinches are tracked on the whole overlay, so a pinch on the backdrop never zooms the page', function () {
    $js = lightboxJs();

    expect($js)->toContain("overlay.addEventListener('pointerdown', onPointerDown);")
        ->and($js)->toContain("overlay.addEventListener('pointermove', onPointerMove);")
        ->and($js)->toContain("overlay.classList.add('lightbox-overlay-image');")
        // The toolbar and close button keep their own clicks, and two quick
        // clicks on a toolbar button are two steps, not a double-click zoom.
        ->and(lightboxFunctionBody($js, 'onPointerDown'))->toContain("event.target.closest('.lightbox-toolbar, .lightbox-close')")
        ->and(lightboxFunctionBody($js, 'onDblclick'))->toContain("event.target.closest('.lightbox-toolbar, .lightbox-close')");

    expect(lightboxCssRule(lightboxCss(), '.lightbox-overlay-image'))->toContain('touch-action: none;');
});

test('a button or key step zooms around the middle of the screen and snaps to fit or the maximum', function () {
    $step = lightboxFunctionBody(lightboxJs(), 'zoomStep');

    expect($step)->toContain('rect.left + overlay.clientWidth / 2, rect.top + overlay.clientHeight / 2')
        // Not the image's own centre, which drifted off what was in view.
        ->and($step)->not->toContain('box.cx + tx')
        ->and($step)->toContain('const halfStep = Math.sqrt(ZOOM_STEP);')
        ->and($step)->toContain('if (factor < 1 && next < halfStep) next = 1;')
        ->and($step)->toContain('if (factor > 1 && next > max / halfStep) next = max;');
});

test('keyboard focus never drops out of the viewer when a toolbar button disables itself', function () {
    $render = lightboxFunctionBody(lightboxJs(), 'render');

    expect($render)->toContain('if (atFit && (focused === zoomOutBtn || focused === fitBtn)) zoomInBtn.focus();')
        ->and($render)->toContain('if (atMax && focused === zoomInBtn) zoomOutBtn.focus();')
        // Focus moves first, then the button is disabled.
        ->and(strpos($render, 'zoomInBtn.focus();'))->toBeLessThan(strpos($render, 'zoomOutBtn.disabled = atFit;'));
});

test('after a window resize the zoom is capped at the new maximum', function () {
    expect(lightboxFunctionBody(lightboxJs(), 'onResize'))->toContain('scale = Math.min(scale, maxScale());');
});

test('screen readers hear the zoom once it settles, not on every wheel tick', function () {
    $js = lightboxJs();

    expect($js)->toContain("zoomLevel.setAttribute('aria-hidden', 'true');")
        ->and($js)->not->toContain("zoomLevel.setAttribute('aria-live'")
        ->and($js)->toContain("announcer.setAttribute('aria-live', 'polite');")
        ->and($js)->toContain('const ANNOUNCE_DELAY_MS = 500;')
        ->and(lightboxFunctionBody($js, 'render'))->toContain('clearTimeout(announceTimer);')
        ->and(lightboxFunctionBody($js, 'render'))->toContain("announcer.textContent = 'Zoom ' + label;");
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
