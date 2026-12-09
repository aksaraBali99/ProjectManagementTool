// A saved image/video width or height as a plain positive number of pixels,
// or null for anything else ("50%", "auto", empty). The resize handles only
// ever save whole pixel counts, and the save sanitizer
// (MediaDimensionAttributeSanitizer) drops everything else — but pasted HTML
// can carry other values in the editor until it's saved (SOL-0033).
// Its own tiny module so the read-only video-thumbnail.js chunk can use it
// without pulling in TipTap.
export function pixelSize(value) {
    if (value == null || value === '') return null;
    const number = Number(value);
    return Number.isFinite(number) && number > 0 ? number : null;
}
