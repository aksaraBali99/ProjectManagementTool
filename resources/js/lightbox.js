// Reusable click-to-enlarge overlay — not coupled to rich-text images.
// Anything the app wants to open full-size just calls
// openLightbox({type, src, alt}); app.js is what currently decides WHEN to
// call it (delegated clicks on images/video thumbnails inside rendered
// rich text — see initLightboxDelegation there).
//
// type: 'image' (default, backward compatible with every existing caller
// that never passed one) or 'video' (task #4, video resize + lightbox) —
// extended in place rather than duplicated into a second overlay
// implementation, per that task's explicit instruction: the close button,
// backdrop click, Escape handling and focus management below are already
// completely generic (never touched an <img> specifically), so only the
// content element itself needed a branch.
//
// Zoom (SOL-0034), images only — the video viewer is unchanged. The image
// opens at "fit" (the .lightbox-image CSS cap, shown as 100%) and is zoomed
// with a CSS transform: translate(x, y) scale(s) around its centre, from fit
// up to 500% (or the image's natural pixel size, when that's bigger). Ways
// in: the toolbar (zoom out, the zoom %, zoom in, Fit), the wheel or a
// trackpad pinch (wheel + ctrlKey; Safari's own gesture events on a Mac),
// +/=, - and 0, a double-click or touch double-tap (fit <-> 200% at that
// point), and a two-finger pinch. When zoomed, dragging pans; the pan is
// clamped so the image can't leave a gap at an edge it overflows. Drags and
// pinches are tracked on the whole overlay (not just the image), so a
// pinch that starts on the backdrop zooms the image, never the page.
const ZOOM_STEP = 1.25;
const MAX_ZOOM = 5;
const DOUBLE_ZOOM = 2;
const DOUBLE_TAP_MS = 300;
const DOUBLE_TAP_PX = 30;
const DRAG_THRESHOLD_PX = 4;
const ANNOUNCE_DELAY_MS = 500;

let active = null;

export function closeLightbox() {
    if (active) active.close();
}

export function openLightbox({ type, src, alt }) {
    closeLightbox();

    const isImage = type !== 'video';

    const overlay = document.createElement('div');
    overlay.className = 'lightbox-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', alt || (isImage ? 'Image preview' : 'Video preview'));

    // Always a fresh, full-size <video controls> — regardless of how small
    // the inline thumbnail that was clicked had been resized to (task #4:
    // the resized dimensions only ever apply to the inline preview, never
    // to this expanded view, which is always sized by .lightbox-video's
    // own CSS cap). autoplay is a direct result of the click that opened
    // this, not unsolicited, so it's exempt from the general
    // don't-autoplay-media caution elsewhere in this app.
    const content = isImage
        ? Object.assign(document.createElement('img'), {
            className: 'lightbox-image',
            src: src,
            alt: alt || '',
            draggable: false,
        })
        : Object.assign(document.createElement('video'), {
            className: 'lightbox-video',
            src: src,
            controls: true,
            autoplay: true,
            playsInline: true,
        });

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'lightbox-close';
    closeBtn.setAttribute('aria-label', 'Close');
    closeBtn.innerHTML = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><line x1="3" y1="3" x2="13" y2="13"/><line x1="13" y1="3" x2="3" y2="13"/></svg>';

    // ----- Zoom state (images only) -----------------------------------
    let scale = 1;          // 1 = fit
    let tx = 0;             // pan, in screen px, from the fitted position
    let ty = 0;
    const pointers = new Map(); // pointerId -> { x, y }
    let gesture = null;     // the pan or pinch in progress: its start state
    let moved = false;      // this press panned/pinched (so it isn't a tap)
    let lastTap = null;     // { time, x, y } of the last touch tap
    let ignoreDblclickUntil = 0;
    let safariGesture = null;
    let pressedOnBackdrop = false;
    let announceTimer = null;

    let toolbar = null;
    let zoomOutBtn = null;
    let zoomInBtn = null;
    let fitBtn = null;
    let zoomLevel = null;
    let announcer = null;

    if (isImage) {
        overlay.classList.add('lightbox-overlay-image');
        toolbar = document.createElement('div');
        toolbar.className = 'lightbox-toolbar';
        toolbar.setAttribute('role', 'toolbar');
        toolbar.setAttribute('aria-label', 'Zoom');

        zoomOutBtn = toolButton('Zoom out', '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><line x1="3" y1="8" x2="13" y2="8"/></svg>');
        zoomLevel = document.createElement('span');
        zoomLevel.className = 'lightbox-zoom-level';
        // Screen readers hear the zoom from `announcer` below, once the
        // zoom has settled, not this label, which changes on every wheel
        // tick and pinch frame.
        zoomLevel.setAttribute('aria-hidden', 'true');
        announcer = document.createElement('span');
        announcer.className = 'sr-only';
        announcer.setAttribute('role', 'status');
        announcer.setAttribute('aria-live', 'polite');
        zoomInBtn = toolButton('Zoom in', '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><line x1="3" y1="8" x2="13" y2="8"/><line x1="8" y1="3" x2="8" y2="13"/></svg>');
        fitBtn = toolButton('Fit to screen', 'Fit');
        fitBtn.classList.add('lightbox-tool-text');

        toolbar.append(zoomOutBtn, zoomLevel, zoomInBtn, fitBtn, announcer);
        overlay.append(content, toolbar, closeBtn);
    } else {
        overlay.append(content, closeBtn);
    }

    document.body.appendChild(overlay);
    document.body.classList.add('lightbox-open');

    const previouslyFocused = document.activeElement;
    closeBtn.focus();

    function toolButton(label, html) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'lightbox-tool';
        button.setAttribute('aria-label', label);
        button.innerHTML = html;
        return button;
    }

    // The fitted image's centre on screen, and its fitted size — layout
    // values (offset*), which a transform never changes.
    function fitBox() {
        const rect = overlay.getBoundingClientRect();
        return {
            cx: rect.left + content.offsetLeft + content.offsetWidth / 2,
            cy: rect.top + content.offsetTop + content.offsetHeight / 2,
            width: content.offsetWidth,
            height: content.offsetHeight,
        };
    }

    function maxScale() {
        const width = content.offsetWidth;
        if (! width || ! content.naturalWidth) return MAX_ZOOM;
        return Math.max(MAX_ZOOM, content.naturalWidth / width);
    }

    // Where the image is allowed to sit: an axis it overflows can't show a
    // gap at either edge; an axis it fits stays centred.
    function clampPan(box) {
        const viewWidth = overlay.clientWidth;
        const viewHeight = overlay.clientHeight;
        const rect = overlay.getBoundingClientRect();
        const width = box.width * scale;
        const height = box.height * scale;
        const centreX = box.cx - rect.left;
        const centreY = box.cy - rect.top;

        if (width <= viewWidth) tx = viewWidth / 2 - centreX;
        else tx = Math.min(width / 2 - centreX, Math.max(viewWidth - centreX - width / 2, tx));

        if (height <= viewHeight) ty = viewHeight / 2 - centreY;
        else ty = Math.min(height / 2 - centreY, Math.max(viewHeight - centreY - height / 2, ty));

        if (scale === 1) {
            tx = 0;
            ty = 0;
        }
    }

    function render(animate) {
        content.classList.toggle('is-animating', animate === true);
        content.classList.toggle('is-zoomed', scale > 1);
        content.style.transform = scale === 1 && tx === 0 && ty === 0
            ? ''
            : 'translate(' + tx + 'px, ' + ty + 'px) scale(' + scale + ')';

        const label = Math.round(scale * 100) + '%';
        zoomLevel.textContent = label;
        clearTimeout(announceTimer);
        announceTimer = setTimeout(function () {
            announcer.textContent = 'Zoom ' + label;
        }, ANNOUNCE_DELAY_MS);

        const atFit = scale <= 1;
        const atMax = scale >= maxScale();
        // A button that's about to be disabled would drop keyboard focus to
        // the page behind the dialog: hand it to the one going the other way.
        const focused = document.activeElement;
        if (atFit && (focused === zoomOutBtn || focused === fitBtn)) zoomInBtn.focus();
        if (atMax && focused === zoomInBtn) zoomOutBtn.focus();
        zoomOutBtn.disabled = atFit;
        fitBtn.disabled = atFit;
        zoomInBtn.disabled = atMax;
    }

    // The image point (in fitted px, from the image's centre) under the
    // screen point (x, y), for a given scale and pan.
    function imagePointAt(x, y, box, state) {
        return {
            x: (x - box.cx - state.tx) / state.scale,
            y: (y - box.cy - state.ty) / state.scale,
        };
    }

    // Zooms to newScale and puts the image point `point` at the screen
    // point (x, y).
    function zoomAround(newScale, point, x, y, animate, box) {
        let next = Math.min(maxScale(), Math.max(1, newScale));
        if (Math.abs(next - 1) < 0.01) next = 1;

        scale = next;
        tx = x - box.cx - scale * point.x;
        ty = y - box.cy - scale * point.y;
        clampPan(box);
        render(animate);
    }

    // Zooms to newScale keeping the image point under (x, y) where it is.
    // `from` is the state that point is read from: a Safari gesture keeps
    // its start state; everything else uses the current one.
    function zoomTo(newScale, x, y, animate, from) {
        const box = fitBox();
        if (! box.width) return;
        const point = imagePointAt(x, y, box, from || { scale: scale, tx: tx, ty: ty });
        zoomAround(newScale, point, x, y, animate, box);
    }

    // A button or key step, around the middle of the screen (what the
    // user is looking at), not the image's own centre. A step that lands
    // within half a step of fit or the maximum goes all the way, so zooming
    // out from 500% never stops at an odd 105%.
    function zoomStep(factor) {
        const rect = overlay.getBoundingClientRect();
        const halfStep = Math.sqrt(ZOOM_STEP);
        const max = maxScale();
        let next = scale * factor;
        if (factor < 1 && next < halfStep) next = 1;
        if (factor > 1 && next > max / halfStep) next = max;
        zoomTo(next, rect.left + overlay.clientWidth / 2, rect.top + overlay.clientHeight / 2, true);
    }

    function fit(animate) {
        scale = 1;
        tx = 0;
        ty = 0;
        render(animate);
    }

    function toggleZoomAt(x, y) {
        if (scale > 1) fit(true);
        else zoomTo(DOUBLE_ZOOM, x, y, true);
    }

    // ----- Handlers ---------------------------------------------------
    function onKeydown(event) {
        if (event.key === 'Escape') {
            close();
            return;
        }
        if (! isImage || event.ctrlKey || event.metaKey || event.altKey) return;

        if (event.key === '+' || event.key === '=') {
            event.preventDefault();
            zoomStep(ZOOM_STEP);
        } else if (event.key === '-' || event.key === '_') {
            event.preventDefault();
            zoomStep(1 / ZOOM_STEP);
        } else if (event.key === '0') {
            event.preventDefault();
            fit(true);
        }
    }

    // Non-passive (see the addEventListener below), so preventDefault()
    // stops ctrl+wheel / a trackpad pinch from zooming the whole page.
    function onWheel(event) {
        event.preventDefault();
        if (safariGesture) return; // Safari's own gesture events have it

        const lines = event.deltaMode === 1 ? 16 : (event.deltaMode === 2 ? 400 : 1);
        const delta = event.deltaY * lines;
        const speed = event.ctrlKey ? 0.01 : 0.0015;
        zoomTo(scale * Math.exp(-delta * speed), event.clientX, event.clientY, false);
    }

    function startGesture() {
        const points = Array.from(pointers.values());
        if (points.length >= 2) {
            const a = points[0];
            const b = points[1];
            gesture = {
                kind: 'pinch',
                distance: Math.hypot(b.x - a.x, b.y - a.y) || 1,
                x: (a.x + b.x) / 2,
                y: (a.y + b.y) / 2,
                scale: scale,
                tx: tx,
                ty: ty,
            };
        } else if (points.length === 1) {
            gesture = { kind: 'pan', x: points[0].x, y: points[0].y, tx: tx, ty: ty };
        } else {
            gesture = null;
        }
    }

    // On the whole overlay: the toolbar and close button are left to their
    // own clicks; anything else (the image or the backdrop) can start a
    // pan or a pinch. For a press that starts on the backdrop, the click
    // that follows still closes the viewer, unless it panned or pinched.
    function onPointerDown(event) {
        if (event.target.closest('.lightbox-toolbar, .lightbox-close')) {
            pressedOnBackdrop = false;
            return;
        }
        if (pointers.size === 0) {
            pressedOnBackdrop = event.target === overlay;
            moved = false;
        }
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        event.preventDefault();

        // Captured, so a pan keeps following the pointer once it leaves
        // the image, and its pointerup still lands here.
        overlay.setPointerCapture(event.pointerId);
        pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        startGesture();
    }

    function onPointerMove(event) {
        const point = pointers.get(event.pointerId);
        if (! point || ! gesture) return;
        point.x = event.clientX;
        point.y = event.clientY;

        if (gesture.kind === 'pinch' && pointers.size >= 2) {
            const points = Array.from(pointers.values());
            const a = points[0];
            const b = points[1];
            const distance = Math.hypot(b.x - a.x, b.y - a.y) || 1;
            moved = true;
            lastTap = null;
            // The image point under the fingers' starting midpoint follows
            // the midpoint as it moves.
            const box = fitBox();
            if (! box.width) return;
            const point = imagePointAt(gesture.x, gesture.y, box, gesture);
            zoomAround(gesture.scale * distance / gesture.distance, point, (a.x + b.x) / 2, (a.y + b.y) / 2, false, box);
            return;
        }

        if (gesture.kind !== 'pan') return;
        const dx = point.x - gesture.x;
        const dy = point.y - gesture.y;
        if (! moved && Math.hypot(dx, dy) < DRAG_THRESHOLD_PX) return;
        moved = true;
        lastTap = null;
        if (scale <= 1) return;

        content.classList.add('is-panning');
        tx = gesture.tx + dx;
        ty = gesture.ty + dy;
        clampPan(fitBox());
        render(false);
    }

    // Also runs for pointercancel and lostpointercapture (for example, a
    // ctrl-click's context menu takes the pointerup), so a pointer that's
    // never released can't keep panning.
    function onPointerUp(event) {
        if (! pointers.has(event.pointerId)) return;
        if (overlay.hasPointerCapture(event.pointerId)) overlay.releasePointerCapture(event.pointerId);
        pointers.delete(event.pointerId);

        if (pointers.size > 0) {
            // One finger lifted from a pinch: the other carries on panning
            // from where it is now.
            startGesture();
            return;
        }

        gesture = null;
        content.classList.remove('is-panning');

        // A touch double-tap does what a double-click does. A tap that
        // panned or pinched never counts.
        if (event.type !== 'pointerup' || event.pointerType !== 'touch' || moved) return;
        const now = Date.now();
        if (lastTap
            && now - lastTap.time <= DOUBLE_TAP_MS
            && Math.hypot(event.clientX - lastTap.x, event.clientY - lastTap.y) <= DOUBLE_TAP_PX) {
            lastTap = null;
            // Some touch browsers also send a dblclick for the same two
            // taps: let it pass without acting a second time.
            ignoreDblclickUntil = now + 500;
            toggleZoomAt(event.clientX, event.clientY);
        } else {
            lastTap = { time: now, x: event.clientX, y: event.clientY };
        }
    }

    function onDblclick(event) {
        // Two quick clicks on a toolbar button are two steps, not this.
        if (event.target.closest('.lightbox-toolbar, .lightbox-close')) return;
        event.preventDefault();
        if (Date.now() < ignoreDblclickUntil) return;
        toggleZoomAt(event.clientX, event.clientY);
    }

    // Safari on a Mac may send its own gesture events, not ctrl+wheel, for
    // a trackpad pinch. event.scale is relative to gesturestart. A touch
    // pinch on iOS (which also sends these) is already handled by the
    // pointer handlers, so it's left to them.
    function onGestureStart(event) {
        event.preventDefault();
        if (pointers.size > 0) return;
        safariGesture = { scale: scale, tx: tx, ty: ty, x: event.clientX, y: event.clientY };
    }

    function onGestureChange(event) {
        event.preventDefault();
        if (! safariGesture) return;
        zoomTo(safariGesture.scale * event.scale, safariGesture.x, safariGesture.y, false, safariGesture);
    }

    function onGestureEnd(event) {
        event.preventDefault();
        safariGesture = null;
    }

    function onImageLoad() {
        render(false);
    }

    // The fitted size, and so the maximum zoom, change with the window.
    function onResize() {
        scale = Math.min(scale, maxScale());
        clampPan(fitBox());
        render(false);
    }

    function onZoomInClick() {
        zoomStep(ZOOM_STEP);
    }

    function onZoomOutClick() {
        zoomStep(1 / ZOOM_STEP);
    }

    function onFitClick() {
        fit(true);
    }

    // Only a press that starts on the backdrop and doesn't pan or pinch
    // closes: a pan from the image let go over the backdrop sends its click
    // to the overlay, and must not close the viewer. For a video (no
    // pointer handlers) every press is a plain click.
    function onOverlayPointerDown(event) {
        if (! isImage) pressedOnBackdrop = event.target === overlay;
    }

    function onOverlayClick(event) {
        if (event.target === overlay && pressedOnBackdrop && ! moved) close();
        pressedOnBackdrop = false;
    }

    const supportsSafariGestures = isImage && typeof window.GestureEvent !== 'undefined';

    // Every listener added here is removed again here, so nothing leaks
    // from one open to the next.
    function cleanup() {
        document.removeEventListener('keydown', onKeydown);
        window.removeEventListener('resize', onResize);
        overlay.removeEventListener('pointerdown', onOverlayPointerDown);
        overlay.removeEventListener('click', onOverlayClick);
        overlay.removeEventListener('wheel', onWheel);
        closeBtn.removeEventListener('click', close);

        if (isImage) {
            clearTimeout(announceTimer);
            overlay.removeEventListener('pointerdown', onPointerDown);
            overlay.removeEventListener('pointermove', onPointerMove);
            overlay.removeEventListener('pointerup', onPointerUp);
            overlay.removeEventListener('pointercancel', onPointerUp);
            overlay.removeEventListener('lostpointercapture', onPointerUp);
            overlay.removeEventListener('dblclick', onDblclick);
            content.removeEventListener('load', onImageLoad);
            zoomInBtn.removeEventListener('click', onZoomInClick);
            zoomOutBtn.removeEventListener('click', onZoomOutClick);
            fitBtn.removeEventListener('click', onFitClick);
            pointers.forEach(function (point, pointerId) {
                if (overlay.hasPointerCapture(pointerId)) overlay.releasePointerCapture(pointerId);
            });
            pointers.clear();
        }

        if (supportsSafariGestures) {
            overlay.removeEventListener('gesturestart', onGestureStart);
            overlay.removeEventListener('gesturechange', onGestureChange);
            overlay.removeEventListener('gestureend', onGestureEnd);
        }
    }

    function close() {
        cleanup();
        // A <video> kept playing detached from the document would keep
        // decoding/emitting audio in some browsers until GC'd — an <img>
        // has no such lifecycle, so this is a no-op for the image case.
        if (typeof content.pause === 'function') content.pause();
        overlay.remove();
        document.body.classList.remove('lightbox-open');
        if (previouslyFocused && typeof previouslyFocused.focus === 'function') previouslyFocused.focus();
        if (active === api) active = null;
    }

    document.addEventListener('keydown', onKeydown);
    overlay.addEventListener('pointerdown', onOverlayPointerDown);
    overlay.addEventListener('click', onOverlayClick);
    closeBtn.addEventListener('click', close);

    if (isImage) {
        window.addEventListener('resize', onResize);
        overlay.addEventListener('wheel', onWheel, { passive: false });
        overlay.addEventListener('pointerdown', onPointerDown);
        overlay.addEventListener('pointermove', onPointerMove);
        overlay.addEventListener('pointerup', onPointerUp);
        overlay.addEventListener('pointercancel', onPointerUp);
        overlay.addEventListener('lostpointercapture', onPointerUp);
        overlay.addEventListener('dblclick', onDblclick);
        zoomInBtn.addEventListener('click', onZoomInClick);
        zoomOutBtn.addEventListener('click', onZoomOutClick);
        fitBtn.addEventListener('click', onFitClick);
        // The % and the button states, again once the image's size is known.
        render(false);
        if (! content.complete) content.addEventListener('load', onImageLoad);
    }

    if (supportsSafariGestures) {
        overlay.addEventListener('gesturestart', onGestureStart);
        overlay.addEventListener('gesturechange', onGestureChange);
        overlay.addEventListener('gestureend', onGestureEnd);
    }

    const api = { close: close };
    active = api;

    return api;
}
